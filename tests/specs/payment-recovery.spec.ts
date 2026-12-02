import { test, expect, APIRequestContext } from '@playwright/test';
import { wp, post, paidForm, bookings, mails, keyOf, pageUrl, mockPayPal, mockOrder } from '../lib';

// The customer is sent to their bank to verify a card, and comes back some other way (a search
// engine, another tab): the page that started the payment is gone, so its script never captures it.
// The server must register the payment itself. PayPal is mocked (paypal-mock-mu.php).
test.beforeEach(() => wp('clear'));

async function newBooking(request: APIRequestContext) {
  await post(request, 'paid', paidForm());
  const [b] = bookings('paid');
  return { id: b.id, key: keyOf(b.id), total: b.data.totalPrice as string };
}
async function startOrder(request: APIRequestContext, id: number, key: string) {
  const res = await request.post('/wp-json/moylgrove/v1/create-order', { data: { id, key } });
  expect(res.status()).toBe(200);
  return (await res.json()).id as string;
}
/** Open the booking page the way a returning customer does (link or cookie). */
async function view(request: APIRequestContext, id: number, key: string) {
  return (await request.get(`${pageUrl('paid')}?id=${id}&key=${key}`)).text();
}
const data = () => bookings('paid')[0].data;
const confirmations = () => mails().filter((m) => m.to === 'test@example.com');

test('create-order notes the order on the booking and schedules cron checks', async ({ request }) => {
  const { id, key } = await newBooking(request);
  const order = await startOrder(request, id, key);
  expect(data().pending_orders).toMatch(new RegExp(`^${order}@\\d+$`));
  expect(wp('cronscheduled', id)).toBe(true);
});

test('an approved order is captured and credited when the customer returns to the page', async ({ request }) => {
  const { id, key, total } = await newBooking(request);
  const order = await startOrder(request, id, key);
  mockOrder(order, { status: 'APPROVED' }); // bank verification done, but no one told the page
  expect(data().paid).toBe('0.00');

  await view(request, id, key);
  expect(data().paid).toBe(Number(total).toFixed(2));
  expect(data().pending_orders).toBe('');
  expect(mockPayPal().orders[order].status).toBe('COMPLETED');
  const sent = confirmations();
  expect(sent).toHaveLength(1);
  expect(sent[0].message).toContain(`paid ${Number(total).toFixed(2)}`);
  expect(data().confirm_due).toBeUndefined();
});

test('viewing again does not credit or email twice', async ({ request }) => {
  const { id, key, total } = await newBooking(request);
  mockOrder(await startOrder(request, id, key), { status: 'APPROVED' });
  await view(request, id, key);
  await view(request, id, key);
  await view(request, id, key);
  expect(data().paid).toBe(Number(total).toFixed(2));
  expect(confirmations()).toHaveLength(1);
});

test('an order not yet approved is left alone, then credited once it is', async ({ request }) => {
  const { id, key, total } = await newBooking(request);
  const order = await startOrder(request, id, key);
  await view(request, id, key);
  expect(data().paid).toBe('0.00');
  expect(data().pending_orders).toContain(order);
  expect(confirmations()).toHaveLength(0);

  mockOrder(order, { status: 'APPROVED' });
  await view(request, id, key);
  expect(data().paid).toBe(Number(total).toFixed(2));
});

test('an order already captured at PayPal but never credited is credited, once', async ({ request }) => {
  const { id, key, total } = await newBooking(request);
  const order = await startOrder(request, id, key);
  mockOrder(order, { status: 'COMPLETED' });
  await view(request, id, key);
  await view(request, id, key);
  expect(data().paid).toBe(Number(total).toFixed(2));
  expect(mockPayPal().calls.filter((c) => c.endsWith('/capture'))).toHaveLength(0);
});

test("the original tab's capture-order after the page has settled it succeeds without crediting twice", async ({ request }) => {
  const { id, key, total } = await newBooking(request);
  const order = await startOrder(request, id, key);
  mockOrder(order, { status: 'APPROVED' });
  await view(request, id, key);
  const res = await request.post('/wp-json/moylgrove/v1/capture-order', { data: { id, key, orderID: order } });
  expect(res.status()).toBe(200);
  expect((await res.json()).success).toBe(true);
  expect(data().paid).toBe(Number(total).toFixed(2));
});

test('capture-order credits an approved order and repeating it does not credit again', async ({ request }) => {
  const { id, key, total } = await newBooking(request);
  const order = await startOrder(request, id, key);
  mockOrder(order, { status: 'APPROVED' });
  for (let i = 0; i < 3; i++) {
    const res = await request.post('/wp-json/moylgrove/v1/capture-order', { data: { id, key, orderID: order } });
    expect(res.status()).toBe(200);
  }
  expect(data().paid).toBe(Number(total).toFixed(2));
  expect(data().confirm_due).toBe('1'); // the reload sends the confirmation
});

test('capture-order for an order not approved yet reports failure and credits nothing', async ({ request }) => {
  const { id, key } = await newBooking(request);
  const order = await startOrder(request, id, key);
  const res = await request.post('/wp-json/moylgrove/v1/capture-order', { data: { id, key, orderID: order } });
  expect(res.status()).toBe(500);
  expect(data().paid).toBe('0.00');
});

test("another booking's order is never credited, and is forgotten", async ({ request }) => {
  const { id, key } = await newBooking(request);
  const order = await startOrder(request, id, key);
  mockOrder(order, { status: 'APPROVED', custom_id: String(id + 1000) });
  await view(request, id, key);
  expect(data().paid).toBe('0.00');
  expect(data().pending_orders).toBe('');
  expect(mockPayPal().orders[order].status).toBe('APPROVED'); // never captured
});

test('an order too old to be worth checking is dropped without calling PayPal', async ({ request }) => {
  const { id, key } = await newBooking(request);
  const order = await startOrder(request, id, key);
  mockOrder(order, { status: 'APPROVED' });
  wp('setfield', id, 'pending_orders', `${order}@${Math.floor(Date.now() / 1000) - 5 * 3600}`);
  await view(request, id, key);
  expect(data().paid).toBe('0.00');
  expect(data().pending_orders).toBe('');
});

test('editing the booking keeps its pending orders and paid orders', async ({ request }) => {
  const { id, key } = await newBooking(request);
  const order = await startOrder(request, id, key);
  await post(request, 'paid', paidForm({ first: 'Edited' }), id);
  expect(data().first).toBe('Edited');
  expect(data().pending_orders).toContain(order);

  mockOrder(order, { status: 'APPROVED' });
  await view(request, id, key);
  const paid = data().paid;
  await post(request, 'paid', paidForm({ first: 'Again' }), id);
  expect(data().first).toBe('Again');
  expect(data().paid).toBe(paid);
  expect(data().paid_orders).toContain(order);
});

test("cron finds an approved order when nobody returns, and sends the page's own confirmation email once", async ({ request }) => {
  const { id, key, total } = await newBooking(request);
  const order = await startOrder(request, id, key);
  mockOrder(order, { status: 'APPROVED' });
  wp('cron', id);
  expect(data().paid).toBe(Number(total).toFixed(2));
  expect(data().confirm_due).toBeUndefined();
  const sent = confirmations();
  expect(sent).toHaveLength(1);
  // The email template of the booking's page, filled in for this booking
  expect(sent[0].message).toContain(`Thanks Test, total ${Number(total).toFixed(2)}, paid ${Number(total).toFixed(2)}.`);
  expect(sent[0].subject).not.toContain('Payment received');

  wp('cron', id);
  await view(request, id, key);
  expect(confirmations()).toHaveLength(1);
  expect(data().paid).toBe(Number(total).toFixed(2));
});

test('cron falls back to a plain payment-received note when the page has no form to send from', async ({ request }) => {
  const { id, key, total } = await newBooking(request);
  const order = await startOrder(request, id, key);
  wp('setname', id, 'mg-test-missing-page');
  mockOrder(order, { status: 'APPROVED' });
  wp('cron', id);
  const sent = confirmations();
  expect(sent).toHaveLength(1);
  expect(sent[0].subject).toContain('Payment received');
  expect(sent[0].message).toContain(`£${Number(total).toFixed(2)}`);
  expect(JSON.parse(wp('bookings', 'mg-test-missing-page')[0].raw).confirm_due).toBeUndefined();
});

test('cron leaves an unapproved order for later', async ({ request }) => {
  const { id, key } = await newBooking(request);
  const order = await startOrder(request, id, key);
  wp('cron', id);
  expect(data().paid).toBe('0.00');
  expect(data().pending_orders).toContain(order);
  expect(mails().filter((m) => m.subject.includes('Payment received'))).toHaveLength(0);
});

test('payment bookkeeping is not shown in the page source', async ({ request }) => {
  const { id, key } = await newBooking(request);
  const order = await startOrder(request, id, key);
  mockOrder(order, { status: 'APPROVED' });
  const html = await view(request, id, key);
  expect(html).not.toContain('pending_orders');
  expect(html).not.toContain('paid_orders');
});
