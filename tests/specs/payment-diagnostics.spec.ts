import { test, expect, APIRequestContext } from '@playwright/test';
import { wp, post, paidForm, bookings, keyOf, pageUrl, mockPayPal } from '../lib';

// What the page and server do to make failed card payments visible and less likely:
// the order carries guest-checkout settings, each order notes the browser, the token is
// reused, and the page's script reports PayPal-window failures. PayPal is mocked.
test.beforeEach(() => wp('clear'));

const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.2 Mobile/15E148 Safari/604.1';
const FB_APP = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [FBAN/FBIOS;FBAV/440.0]';

async function newBooking(request: APIRequestContext) {
  await post(request, 'paid', paidForm());
  const [b] = bookings('paid');
  return { id: b.id, key: keyOf(b.id) };
}
const create = (request: APIRequestContext, id: number, key: string, ua: string, attempt: string) =>
  request.post('/wp-json/moylgrove/v1/create-order', { data: { id, key, attempt }, headers: { 'user-agent': ua } });
const data = () => bookings('paid')[0].data;

test('each order records the type of browser that started it', async ({ request }) => {
  const { id, key } = await newBooking(request);
  const a = (await (await create(request, id, key, PHONE, 'a1')).json()).id;
  const b = (await (await create(request, id, key, FB_APP, 'a2')).json()).id;
  expect(data().order_browsers).toBe(`${a}@Safari 17 on iOS 17.2 (mobile)|${b}@Facebook app in unknown browser on iOS 17.2 (mobile)`);
});

test('the order asks PayPal for no shipping address and guest checkout', async ({ request }) => {
  const { id, key } = await newBooking(request);
  await create(request, id, key, PHONE, 'a1');
  const body = JSON.parse(mockPayPal().creates![0]);
  const ctx = body.payment_source.paypal.experience_context;
  expect(ctx.shipping_preference).toBe('NO_SHIPPING');
  expect(ctx.user_action).toBe('PAY_NOW');
  expect(ctx.landing_page).toBe('GUEST_CHECKOUT');
});

test('PayPal\'s access token is asked for once and reused', async ({ request }) => {
  const { id, key } = await newBooking(request);
  await create(request, id, key, PHONE, 'a1');
  await create(request, id, key, PHONE, 'a2');
  expect(mockPayPal().calls.filter((c) => c.endsWith('/v1/oauth2/token'))).toHaveLength(1);
});

test('the browser bookkeeping is not shown in the page source', async ({ request }) => {
  const { id, key } = await newBooking(request);
  await create(request, id, key, PHONE, 'a1');
  const html = await (await request.get(`${pageUrl('paid')}?id=${id}&key=${key}`)).text();
  expect(html).not.toContain('order_browsers');
});

test('the page loads the payment script, with its settings, and asks the SDK for card buttons', async ({ request }) => {
  const { id, key } = await newBooking(request);
  const html = await (await request.get(`${pageUrl('paid')}?id=${id}&key=${key}`)).text();
  expect(html).toContain('assets/payment.js');
  expect(html).toContain('window.moylgrovePay');
  expect(html).toContain('payment-event');
  expect(html).not.toContain('paypal.Buttons');
  const sdk = html.match(/paypal\.com\/sdk\/js\?[^'"]*/)?.[0] ?? '';
  if (sdk) {
    expect(sdk).toContain('components=buttons');
    expect(sdk).toContain('enable-funding=card');
  }
});

test('the page script is served', async ({ request }) => {
  const { id, key } = await newBooking(request);
  const html = await (await request.get(`${pageUrl('paid')}?id=${id}&key=${key}`)).text();
  const src = html.match(/src=["']([^"']*assets\/payment\.js[^"']*)["']/)![1].replace(/&#0?38;|&amp;/g, '&');
  const res = await request.get(src);
  expect(res.status()).toBe(200);
  expect(await res.text()).toContain('paypal.Buttons');
});

test.describe('payment-event', () => {
  test('logs a browser report, needs the booking key, and refuses unknown events', async ({ request }) => {
    const { id, key } = await newBooking(request);
    const url = '/wp-json/moylgrove/v1/payment-event';
    const ok = await request.post(url, { data: { id, key, event: 'cancel', detail: 'closed' } });
    expect(ok.status()).toBe(200);
    expect((await ok.json()).logged).toBe(true);
    expect((await request.post(url, { data: { id, key: '0000000000000000', event: 'cancel' } })).status()).toBe(404);
    expect((await request.post(url, { data: { id, key, event: 'bogus' } })).status()).toBe(400);
  });

  test('stops logging after twenty reports an hour for a booking', async ({ request }) => {
    test.setTimeout(240000);
    const { id, key } = await newBooking(request);
    let last: any;
    for (let i = 0; i < 21; i++) {
      last = await (await request.post('/wp-json/moylgrove/v1/payment-event', { data: { id, key, event: 'error', detail: `n${i}` } })).json();
    }
    expect(last.logged).toBe(false);
  });
});
