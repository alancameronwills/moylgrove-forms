import { test, expect, APIRequestContext } from '@playwright/test';
import { wp, post, paidForm, bookings, mails, keyOf, pageUrl, mockPayPal, mockOrder, webhook, mailFails } from '../lib';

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
  expect(data().confirm_due).toBeUndefined();
  expect(confirmations()).toHaveLength(1);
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
  expect(sent[0].message).not.toContain('We have received your payment'); // not the fallback note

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
  expect(sent[0].subject).toBe('Booking at Moylgrove: payment received');
  expect(sent[0].message).toContain('We have received your payment');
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

test('two clicks on the PayPal button within moments get the same order', async ({ request }) => {
  const { id, key } = await newBooking(request);
  const a = await startOrder(request, id, key);
  const b = await startOrder(request, id, key);
  expect(b).toBe(a);
  expect(Object.keys(mockPayPal().orders)).toHaveLength(1);
});

test('capture-order for a capture PayPal is holding says so, credits nothing, and the webhook credits it later', async ({ request }) => {
  const { id, key, total } = await newBooking(request);
  const order = await startOrder(request, id, key);
  mockOrder(order, { status: 'APPROVED', capture_status: 'PENDING' });
  const res = await request.post('/wp-json/moylgrove/v1/capture-order', { data: { id, key, orderID: order } });
  expect(res.status()).toBe(200);
  expect(await res.json()).toMatchObject({ success: false, held: true });
  expect(data().paid).toBe('0.00');
  expect(data().pending_orders).toContain(order);

  mockOrder(order, { capture_status: 'COMPLETED' }); // PayPal releases it and tells us
  const hook = await webhook(request, { event_type: 'PAYMENT.CAPTURE.COMPLETED', resource: { custom_id: String(id), supplementary_data: { related_ids: { order_id: order } } } });
  expect(hook.status()).toBe(200);
  expect(data().paid).toBe(Number(total).toFixed(2));
  expect(confirmations()).toHaveLength(1);
});

test.describe('PayPal webhook', () => {
  const approved = (order: string, id: number) => ({ event_type: 'CHECKOUT.ORDER.APPROVED', resource: { id: order, purchase_units: [{ custom_id: String(id) }] } });

  test('an approved-order notification captures and credits with nobody on the page, and sends the confirmation', async ({ request }) => {
    const { id, key, total } = await newBooking(request);
    const order = await startOrder(request, id, key);
    mockOrder(order, { status: 'APPROVED' });
    const res = await webhook(request, approved(order, id));
    expect(res.status()).toBe(200);
    expect(data().paid).toBe(Number(total).toFixed(2));
    expect(data().confirm_due).toBeUndefined();
    const sent = confirmations();
    expect(sent).toHaveLength(1);
    expect(sent[0].message).toContain(`Thanks Test, total ${Number(total).toFixed(2)}, paid ${Number(total).toFixed(2)}.`);
  });

  test('PayPal is asked to verify the signature of the raw body', async ({ request }) => {
    const { id, key } = await newBooking(request);
    const order = await startOrder(request, id, key);
    await webhook(request, approved(order, id));
    const sent = mockPayPal().verifies!;
    expect(sent).toHaveLength(1);
    const body = JSON.parse(sent[0]);
    expect(body).toMatchObject({ webhook_id: 'WH-TEST', transmission_id: 'tid-1', auth_algo: 'SHA256withRSA' });
    expect(body.webhook_event.event_type).toBe('CHECKOUT.ORDER.APPROVED');
  });

  test('a notification that fails verification is refused and nothing is captured', async ({ request }) => {
    const { id, key } = await newBooking(request);
    const order = await startOrder(request, id, key);
    mockOrder(order, { status: 'APPROVED' });
    const res = await webhook(request, approved(order, id), 'bad');
    expect(res.status()).toBe(400);
    expect(data().paid).toBe('0.00');
    expect(mockPayPal().orders[order].status).toBe('APPROVED');
  });

  test('a notification without PayPal headers is refused', async ({ request }) => {
    const { id, key } = await newBooking(request);
    const order = await startOrder(request, id, key);
    mockOrder(order, { status: 'APPROVED' });
    const res = await request.post('/wp-json/moylgrove/v1/paypal-webhook', { data: JSON.stringify(approved(order, id)), headers: { 'content-type': 'application/json' } });
    expect(res.status()).toBe(400);
    expect(data().paid).toBe('0.00');
  });

  test('the same notification delivered twice credits and emails once', async ({ request }) => {
    const { id, key, total } = await newBooking(request);
    const order = await startOrder(request, id, key);
    mockOrder(order, { status: 'APPROVED' });
    for (let i = 0; i < 2; i++) expect((await webhook(request, approved(order, id))).status()).toBe(200);
    expect(data().paid).toBe(Number(total).toFixed(2));
    expect(confirmations()).toHaveLength(1);
  });

  test('what the notification claims is not trusted: an order for another booking is not credited', async ({ request }) => {
    const { id, key } = await newBooking(request);
    const order = await startOrder(request, id, key);
    mockOrder(order, { status: 'APPROVED', custom_id: String(id + 1000) });
    const res = await webhook(request, approved(order, id)); // claims it is ours
    expect(res.status()).toBe(200);
    expect(data().paid).toBe('0.00');
    expect(mockPayPal().orders[order].status).toBe('APPROVED');
  });

  test('other event types, and orders not ours, are acknowledged and ignored', async ({ request }) => {
    const { id } = await newBooking(request);
    expect((await webhook(request, { event_type: 'PAYMENT.CAPTURE.DENIED', resource: { custom_id: String(id) } })).status()).toBe(200);
    expect((await webhook(request, approved('NOSUCHORDER', 999999))).status()).toBe(200);
    expect(data().paid).toBe('0.00');
  });

  test('the webhook also settles an order the page never recorded as pending', async ({ request }) => {
    const { id, key, total } = await newBooking(request);
    const order = await startOrder(request, id, key);
    wp('setfield', id, 'pending_orders', '');
    mockOrder(order, { status: 'APPROVED' });
    await webhook(request, approved(order, id));
    expect(data().paid).toBe(Number(total).toFixed(2));
  });
});

test('the page offers cancel and error messages on the PayPal buttons', async ({ request }) => {
  const { id, key } = await newBooking(request);
  const html = await view(request, id, key);
  const src = html.match(/src=["']([^"']*assets\/payment\.js[^"']*)["']/)![1].replace(/&#0?38;|&amp;/g, '&');
  const js = await (await request.get(src)).text();
  expect(js).toContain('onCancel');
  expect(js).toContain('onError');
});

const status = async (request: APIRequestContext, id: number, key: string) =>
  (await (await request.post('/wp-json/moylgrove/v1/payment-status', { data: { id, key } })).json()).state as string;
const capture = (request: APIRequestContext, id: number, key: string, orderID: string) =>
  request.post('/wp-json/moylgrove/v1/capture-order', { data: { id, key, orderID } });

test.describe('declined cards', () => {
  test('capture-order says it was declined, and the order is not captured again by views or cron', async ({ request }) => {
    const { id, key } = await newBooking(request);
    const order = await startOrder(request, id, key);
    mockOrder(order, { status: 'APPROVED', decline: true });
    expect(await (await capture(request, id, key, order)).json()).toMatchObject({ success: false, declined: true });
    expect(data().paid).toBe('0.00');
    expect(data().pending_orders).toBe('');
    expect(data().declined_orders).toContain(order);

    const html = await view(request, id, key);
    expect(html).toContain('"state":"declined"');
    wp('cron', id);
    await webhook(request, { event_type: 'CHECKOUT.ORDER.APPROVED', resource: { id: order, purchase_units: [{ custom_id: String(id) }] } });
    expect(mockPayPal().captureIds).toHaveLength(1);
  });

  test('an approved order declined on a page view is reported on that view', async ({ request }) => {
    const { id, key } = await newBooking(request);
    const order = await startOrder(request, id, key);
    mockOrder(order, { status: 'APPROVED', decline: true });
    expect(await view(request, id, key)).toContain('"state":"declined"');
  });

  test('a fresh attempt gets a new order, which can succeed', async ({ request }) => {
    const { id, key, total } = await newBooking(request);
    const start = async (attempt: string) => (await (await request.post('/wp-json/moylgrove/v1/create-order', { data: { id, key, attempt } })).json()).id as string;
    const first = await start('aaa');
    expect(await start('aaa')).toBe(first); // double-click
    mockOrder(first, { status: 'APPROVED', decline: true });
    await capture(request, id, key, first);
    const second = await start('bbb');
    expect(second).not.toBe(first);
    mockOrder(second, { status: 'APPROVED' });
    await capture(request, id, key, second);
    expect(data().paid).toBe(Number(total).toFixed(2));
    expect(await status(request, id, key)).toBe('paid');
  });

  test('the same order approved again by the customer is captured with a new request id', async ({ request }) => {
    const { id, key, total } = await newBooking(request);
    const order = await startOrder(request, id, key);
    mockOrder(order, { status: 'APPROVED', decline: true });
    await capture(request, id, key, order);
    mockOrder(order, { decline: false });
    await capture(request, id, key, order);
    expect(data().paid).toBe(Number(total).toFixed(2));
    const ids = mockPayPal().captureIds!;
    expect(ids).toHaveLength(2);
    expect(ids[1]).not.toBe(ids[0]);
  });
});

test.describe('unfinished payments', () => {
  test('a returning customer is asked to finish, and not once the order is old', async ({ request }) => {
    const { id, key } = await newBooking(request);
    const order = await startOrder(request, id, key);
    const html = await view(request, id, key);
    expect(html).toContain('"state":"waiting"');
    const src = html.match(/src=["']([^"']*assets\/payment\.js[^"']*)["']/)![1].replace(/&#0?38;|&amp;/g, '&');
    expect(await (await request.get(src)).text()).toContain('Start payment again');
    expect(await status(request, id, key)).toBe('waiting');

    wp('setfield', id, 'pending_orders', `${order}@${Math.floor(Date.now() / 1000) - 2 * 3600}`);
    expect(await view(request, id, key)).toContain('"state":"none"');
  });

  test('polling the status credits an order once approved and sends the confirmation at once', async ({ request }) => {
    const { id, key, total } = await newBooking(request);
    const order = await startOrder(request, id, key);
    mockOrder(order, { status: 'APPROVED' });
    expect(await status(request, id, key)).toBe('paid');
    expect(data().paid).toBe(Number(total).toFixed(2));
    expect(confirmations()).toHaveLength(1);
    await view(request, id, key);
    expect(confirmations()).toHaveLength(1);
  });

  test('the status needs the booking key', async ({ request }) => {
    const { id } = await newBooking(request);
    const res = await request.post('/wp-json/moylgrove/v1/payment-status', { data: { id, key: '0123456789abcdef' } });
    expect(res.status()).toBe(404);
  });

  test('in the browser, the panel hides the buttons until the customer starts again, and updates when paid', async ({ page, request }) => {
    const { id, key, total } = await newBooking(request);
    const order = await startOrder(request, id, key);
    await page.route(/paypal\.com/, (route) => route.abort()); // the real PayPal script isn't wanted
    await page.goto(`${pageUrl('paid')}?id=${id}&key=${key}`);
    await expect(page.locator('#moylgrove-payment-panel')).toContainText('isn\u2019t finished');
    await expect(page.locator('.moylgrove-paypal-note')).toBeHidden();
    await page.click('#moylgrove-start-again');
    await expect(page.locator('#moylgrove-payment-panel')).toBeHidden();
    await expect(page.locator('.moylgrove-paypal-note')).toBeVisible();

    await page.reload();
    mockOrder(order, { status: 'APPROVED' });
    await expect.poll(() => data().paid, { timeout: 40000 }).toBe(Number(total).toFixed(2));
    await expect(page.locator('#moylgrove-payment-panel')).toHaveCount(0, { timeout: 20000 });
  });
});

test('the reminder email says payment has not arrived', async ({ request }) => {
  const { id } = await newBooking(request);
  wp('delayed', id);
  const sent = confirmations();
  expect(sent).toHaveLength(1);
  expect(sent[0].message).toContain('we have not received your payment');
  expect(sent[0].message).toContain(`id=${id}&key=`);
});

test.describe('changing a booking', () => {
  const none = '"state":"none"';
  const moreSeats = paidForm({ kids: '2', 'main#4': 'veggie' });
  async function paidAfterTwoTries(request: APIRequestContext) {
    const b = await newBooking(request);
    const start = async (attempt: string) => (await (await request.post('/wp-json/moylgrove/v1/create-order', { data: { id: b.id, key: b.key, attempt } })).json()).id as string;
    const abandoned = await start('first');
    const used = await start('second');
    mockOrder(used, { status: 'APPROVED' });
    await capture(request, b.id, b.key, used);
    await view(request, b.id, b.key);
    return { ...b, abandoned };
  }

  test('adding a seat after paying shows the extra due, not an unfinished payment', async ({ request }) => {
    const { id, key, total } = await paidAfterTwoTries(request);
    expect(data().pending_orders).toBe('');
    const { text } = await post(request, 'paid', moreSeats, id);
    expect(Number(data().totalPrice)).toBeGreaterThan(Number(total));
    expect(text).toContain(none);
    expect(await view(request, id, key)).toContain(none);
  });

  test('an order left over from before the payment, as already stored, is ignored', async ({ request }) => {
    const { id, key, abandoned } = await paidAfterTwoTries(request);
    await post(request, 'paid', moreSeats, id);
    wp('setfield', id, 'pending_orders', `${abandoned}@${Math.floor(Date.now() / 1000) - 120}`);
    expect(await view(request, id, key)).toContain(none);
  });

  test('a left-over order is never captured when nothing is owed', async ({ request }) => {
    const { id, key, total, abandoned } = await paidAfterTwoTries(request);
    wp('setfield', id, 'pending_orders', `${abandoned}@${Math.floor(Date.now() / 1000) - 120}`);
    mockOrder(abandoned, { status: 'APPROVED' });
    await view(request, id, key);
    expect(mockPayPal().orders[abandoned].status).toBe('APPROVED');
    expect(data().paid).toBe(Number(total).toFixed(2));
  });

  test('submitting a change to an unpaid booking does not show the unfinished panel on that page', async ({ request }) => {
    const { id, key } = await newBooking(request);
    await startOrder(request, id, key);
    const { text } = await post(request, 'paid', moreSeats, id);
    expect(text).toContain(none);
  });
});

test.describe('the confirmation email', () => {
  async function approvedOrder(request: APIRequestContext) {
    const b = await newBooking(request);
    const order = await startOrder(request, b.id, b.key);
    mockOrder(order, { status: 'APPROVED' });
    return { ...b, order };
  }

  test('is sent by capture-order itself, from the page template, with its own subject', async ({ request }) => {
    const { id, key, total, order } = await approvedOrder(request);
    await capture(request, id, key, order);
    const sent = confirmations(); // no page reload
    expect(sent).toHaveLength(1);
    expect(sent[0].subject).toBe('Booking at Moylgrove: payment received');
    expect(sent[0].message).toContain(`paid ${Number(total).toFixed(2)}.`);
    await view(request, id, key);
    expect(confirmations()).toHaveLength(1);
  });

  test('still goes out after the "payment needed" reminder has been sent', async ({ request }) => {
    const { id, key, order } = await approvedOrder(request);
    wp('delayed', id);
    await capture(request, id, key, order);
    expect(confirmations().map((m) => m.subject)).toEqual(['Booking at Moylgrove: payment needed', 'Booking at Moylgrove: payment received']);
  });

  test('refused by the mail system stays owed, and cron retries it', async ({ request }) => {
    const { id, key, order } = await approvedOrder(request);
    mailFails(true);
    expect((await (await capture(request, id, key, order)).json()).success).toBe(true);
    expect(data().confirm_due).toBe('1');
    expect(data().confirm_tries).toBe('1');
    mailFails(false);
    wp('cron', id);
    expect(confirmations()).toHaveLength(1);
    expect(data().confirm_due).toBeUndefined();
    expect(data().confirm_tries).toBeUndefined();
  });

  test('refused by the mail system is also retried by a view, and given up after five tries', async ({ request }) => {
    const { id, key, order } = await approvedOrder(request);
    mailFails(true);
    await capture(request, id, key, order);
    await view(request, id, key);
    expect(data().confirm_tries).toBe('2');
    wp('setfield', id, 'confirm_tries', '4');
    await view(request, id, key);
    expect(data().confirm_due).toBeUndefined();
    expect(data().confirm_tries).toBe('5');
  });
});

// TEMPORARY, with moylgrove-forms-webhook-log.php
test('what arrives at the webhook is logged, accepted or refused', async ({ request }) => {
  wp('webhooklogclear');
  const { id, key } = await newBooking(request);
  const order = await startOrder(request, id, key);
  mockOrder(order, { status: 'APPROVED' });
  const event = { event_type: 'CHECKOUT.ORDER.APPROVED', resource: { id: order, purchase_units: [{ custom_id: String(id) }] } };
  await webhook(request, event, 'bad');
  await webhook(request, event);
  const log = wp('webhooklog') as { type: string; order: string; booking: string; outcome: string }[];
  expect(log).toHaveLength(2);
  expect(log[0]).toMatchObject({ type: 'CHECKOUT.ORDER.APPROVED', order, booking: String(id), outcome: 'OK: verified, order credited' });
  expect(log[1].outcome).toContain('REFUSED: PayPal did not confirm');
});

test.describe('a declined order that goes through after all', () => {
  async function declined(request: APIRequestContext) {
    const b = await newBooking(request);
    const order = await startOrder(request, b.id, b.key);
    mockOrder(order, { status: 'APPROVED', decline: true });
    await capture(request, b.id, b.key, order);
    return { ...b, order };
  }
  const paid = (total: string) => Number(total).toFixed(2);

  test('is credited when the page is viewed and PayPal shows it captured', async ({ request }) => {
    const { id, key, total, order } = await declined(request);
    mockOrder(order, { status: 'COMPLETED' });
    const html = await view(request, id, key);
    expect(data().paid).toBe(paid(total));
    expect(data().declined_orders).toBe('');
    expect(html).not.toContain('"state":"declined"');
  });

  test('is credited by the capture-completed webhook', async ({ request }) => {
    const { id, total, order } = await declined(request);
    mockOrder(order, { status: 'COMPLETED' });
    await webhook(request, { event_type: 'PAYMENT.CAPTURE.COMPLETED', resource: { custom_id: String(id), supplementary_data: { related_ids: { order_id: order } } } });
    expect(data().paid).toBe(paid(total));
  });

  test('is captured on a later approval, but not on redelivery of the old one', async ({ request }) => {
    const { id, total, order } = await declined(request);
    mockOrder(order, { decline: false });
    const approval = (create_time: Date) => ({ event_type: 'CHECKOUT.ORDER.APPROVED', create_time: create_time.toISOString(), resource: { id: order, purchase_units: [{ custom_id: String(id) }] } });
    await webhook(request, approval(new Date(Date.now() - 3600_000)));
    expect(data().paid).toBe('0.00');
    await webhook(request, approval(new Date(Date.now() + 5_000)));
    expect(data().paid).toBe(paid(total));
  });
});
