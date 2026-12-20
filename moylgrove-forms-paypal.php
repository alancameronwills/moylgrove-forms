<?php
/// PayPal payments: REST endpoints, the PayPal API client, order bookkeeping, settlement,
/// reconciliation, webhook and payment confirmation. Loaded by moylgrove-forms.php.

// ---- PayPal REST API endpoints ----
add_action('rest_api_init', 'moylgrove_register_rest_routes');

function moylgrove_register_rest_routes() {
	register_rest_route('moylgrove/v1', '/create-order', [
		'methods'             => 'POST',
		'callback'            => 'moylgrove_create_paypal_order',
		'permission_callback' => '__return_true',
	]);
	register_rest_route('moylgrove/v1', '/payment-status', [
		'methods'             => 'POST',
		'callback'            => 'moylgrove_payment_status',
		'permission_callback' => '__return_true',
	]);
	// The page's JavaScript reports what went wrong in PayPal's window, which the server can't see
	register_rest_route('moylgrove/v1', '/payment-event', [
		'methods'             => 'POST',
		'callback'            => 'moylgrove_payment_event',
		'permission_callback' => '__return_true',
	]);
	register_rest_route('moylgrove/v1', '/capture-order', [
		'methods'             => 'POST',
		'callback'            => 'moylgrove_capture_paypal_order',
		'permission_callback' => '__return_true',
	]);
	// PayPal's server-to-server notifications: authenticated by PayPal's signature, not by a booking key
	register_rest_route('moylgrove/v1', '/paypal-webhook', [
		'methods'             => 'POST',
		'callback'            => 'moylgrove_paypal_webhook',
		'permission_callback' => '__return_true',
	]);
}

function moylgrove_paypal_base_url() {
	$mode = get_option('moylgrove_paypal_mode', 'sandbox');
	return $mode === 'live'
		? 'https://api-m.paypal.com'
		: 'https://api-m.sandbox.paypal.com';
}

function moylgrove_get_paypal_token() {
	$mode      = get_option('moylgrove_paypal_mode', 'sandbox');
	$client_id = get_option("moylgrove_paypal_client_id_$mode", '');
	$secret    = get_option("moylgrove_paypal_secret_$mode", '');

	if (!$client_id || !$secret) {
		return new WP_Error('no_credentials', 'PayPal credentials not configured', ['status' => 500]);
	}

	// PayPal's tokens last about nine hours: keep one rather than asking on every call
	$cache = 'moylgrove_pp_token_' . md5("$mode|$client_id|$secret");
	$token = get_transient($cache);
	if (is_string($token) && $token !== '') return $token;

	$base_url = moylgrove_paypal_base_url();
	$response = wp_remote_post("$base_url/v1/oauth2/token", [
		'timeout' => MG_PAYPAL_TIMEOUT,
		'headers' => [
			'Authorization' => 'Basic ' . base64_encode("$client_id:$secret"),
			'Content-Type'  => 'application/x-www-form-urlencoded',
		],
		'body' => 'grant_type=client_credentials',
	]);

	if (is_wp_error($response)) return $response;
	$body = json_decode(wp_remote_retrieve_body($response), true);
	if (empty($body['access_token'])) {
		error_log('moylgrove-forms: PayPal token request failed: ' . substr(wp_remote_retrieve_body($response), 0, 500));
		return new WP_Error('token_error', 'Failed to get PayPal access token', ['status' => 500]);
	}
	$lifetime = (int)($body['expires_in'] ?? 0);
	set_transient($cache, $body['access_token'], max(60, min($lifetime - 300, 6 * HOUR_IN_SECONDS)));
	return $body['access_token'];
}

/// How long to wait for PayPal. WordPress's own default is 5 seconds, which is too short for a capture:
/// the money can be taken while we have given up waiting for the answer. Capturing gets longer.
const MG_PAYPAL_TIMEOUT = 15;
const MG_PAYPAL_CAPTURE_TIMEOUT = 30;

/// A token PayPal has refused (revoked or expired early): forget it so the next call asks for a new one.
function moylgrove_paypal_forget_token() {
	$mode = get_option('moylgrove_paypal_mode', 'sandbox');
	$id   = get_option("moylgrove_paypal_client_id_$mode", '');
	$sec  = get_option("moylgrove_paypal_secret_$mode", '');
	delete_transient('moylgrove_pp_token_' . md5("$mode|$id|$sec"));
}

function moylgrove_create_paypal_order(WP_REST_Request $request) {
	global $wpdb;
	$id = intval($request->get_param('id'));
	if (!$id) return new WP_Error('no_id', 'Missing booking id', ['status' => 400]);

	$table = $wpdb->prefix . 'moylgrove_forms';
	$row   = $wpdb->get_row($wpdb->prepare("SELECT text FROM $table WHERE id = %d", $id));
	if (!$row) return new WP_Error('not_found', 'Booking not found', ['status' => 404]);

	$data       = json_decode($row->text, true);
	if (!moylgrove_booking_key_ok($data, moylgrove_clean_key($request->get_param('key')))) {
		return new WP_Error('not_found', 'Booking not found', ['status' => 404]);
	}
	$price      = (float)($data['totalPrice'] ?? 0);
	$paid       = (float)($data['paid']       ?? 0);
	$amount_due = round($price - $paid, 2);

	if ($amount_due <= 0) return new WP_Error('nothing_due', 'Nothing to pay', ['status' => 400]);

	$token = moylgrove_get_paypal_token();
	if (is_wp_error($token)) return $token;

	$base_url = moylgrove_paypal_base_url();
	// A double-click gets the same order back instead of a second one. `attempt` is a random string
	// the page makes afresh for each new try (after a cancel, error or decline, or on reload), so
	// a retry is never handed the old order; without one, ten-minute slots serve. The amount and the
	// number of payments so far are in the key too, so a later payment is always a new order.
	$attempt    = substr(preg_replace('/[^a-z0-9]/', '', (string)$request->get_param('attempt')), 0, 20);
	$request_id = sprintf('moylgrove-create-%d-%s-%d-%s', $id, number_format($amount_due, 2, '.', ''),
		count(moylgrove_order_list($data['paid_orders'] ?? '')), $attempt !== '' ? $attempt : floor(time() / 600));
	$response = wp_remote_post("$base_url/v2/checkout/orders", [
		'timeout' => MG_PAYPAL_TIMEOUT,
		'headers' => [
			'Content-Type'      => 'application/json',
			'Authorization'     => "Bearer $token",
			'PayPal-Request-Id' => $request_id,
		],
		'body' => json_encode([
			'intent'         => 'CAPTURE',
			'purchase_units' => [[
				'amount'      => [
					'currency_code' => 'GBP',
					'value'         => number_format($amount_due, 2, '.', ''),
				],
				'description' => 'Tickets at Moylgrove Old School Hall',
				'custom_id'   => (string)$id,
			]],
			// Tickets aren't posted: don't ask a guest paying by card for a shipping address, and
			// let them pay without a PayPal account
			'payment_source' => ['paypal' => ['experience_context' => [
				'brand_name'          => 'Moylgrove Old School Hall',
				'shipping_preference' => 'NO_SHIPPING',
				'user_action'         => 'PAY_NOW',
				'landing_page'        => 'GUEST_CHECKOUT',
			]]],
		]),
	]);

	if (is_wp_error($response)) {
		moylgrove_payment_log($id, '', 'create-failed', $response->get_error_message());
		return $response;
	}
	$body = json_decode(wp_remote_retrieve_body($response), true);
	if (empty($body['id'])) {
		error_log("moylgrove-forms: PayPal create-order for booking $id failed: " . substr(wp_remote_retrieve_body($response), 0, 1500));
		moylgrove_payment_log($id, '', 'create-failed', moylgrove_paypal_issue($body));
		return new WP_Error('paypal_error', 'Failed to create PayPal order', ['status' => 500]);
	}
	moylgrove_remember_order($id, $body['id'], moylgrove_browser_summary());
	moylgrove_payment_log($id, $body['id'], 'order-created', '£' . number_format($amount_due, 2));
	return rest_ensure_response(['id' => $body['id']]);
}

/// Does this PayPal order (as returned by PayPal) belong to booking $id? create-order stamps
/// the booking id into the order as custom_id; every unit must carry it.
function moylgrove_order_is_for_booking($order, $id) {
	$units = is_array($order) ? ($order['purchase_units'] ?? []) : [];
	if (!is_array($units) || count($units) == 0) return false;
	foreach ($units as $unit) {
		if (!is_array($unit) || (string)($unit['custom_id'] ?? '') !== (string)$id) return false;
	}
	return true;
}

/// Does the order hold a capture for booking $id that PayPal has accepted but not completed (PENDING)?
function moylgrove_has_held_capture($order, $id) {
	foreach ((is_array($order) ? ($order['purchase_units'] ?? []) : []) as $unit) {
		if (!is_array($unit)) continue;
		foreach (($unit['payments']['captures'] ?? []) as $capture) {
			$stamp = $capture['custom_id'] ?? ($unit['custom_id'] ?? '');
			if ((string)$stamp === (string)$id && ($capture['status'] ?? '') === 'PENDING') return true;
		}
	}
	return false;
}

/// Pounds actually captured for booking $id in a captured order: only completed captures,
/// in GBP, stamped with this booking. PayPal's capture reply carries the custom_id on each
/// capture rather than on the purchase unit (the order as fetched has it on the unit), so
/// either place counts.
function moylgrove_captured_amount($order, $id) {
	$amount = 0;
	foreach ((is_array($order) ? ($order['purchase_units'] ?? []) : []) as $unit) {
		if (!is_array($unit)) continue;
		foreach (($unit['payments']['captures'] ?? []) as $capture) {
			$stamp = $capture['custom_id'] ?? ($unit['custom_id'] ?? '');
			if ((string)$stamp !== (string)$id) continue;
			if (($capture['status'] ?? '') === 'COMPLETED' && ($capture['amount']['currency_code'] ?? '') === 'GBP') {
				$amount += (float)($capture['amount']['value'] ?? 0);
			}
		}
	}
	return round($amount, 2);
}

/// The booking's PayPal order lists are stored in its JSON as "ORDERID@unixtime,ORDERID@unixtime"
/// (strings, so the CSV and table treat them like any other field): `pending_orders` are orders
/// created for it and not yet settled; `paid_orders` are those already credited, so an order can
/// never be credited twice.
function moylgrove_order_list($s) {
	$list = [];
	foreach (explode(',', (string)$s) as $part) {
		$bits  = explode('@', $part, 2);
		$order = preg_replace('/[^A-Za-z0-9]/', '', $bits[0]);
		if ($order !== '') $list[$order] = (int)($bits[1] ?? 0);
	}
	return $list;
}
function moylgrove_order_list_string($list) {
	$out = [];
	foreach ($list as $order => $time) $out[] = "$order@$time";
	return implode(',', $out);
}

/// The changes to a booking's order bookkeeping, each taking the booking's data by reference (for
/// moylgrove_update_booking). Everything that moves an order between lists goes through these:
///   pending  -> created, not settled yet           (moylgrove_orders_add_pending)
///   pending  -> forgotten: voided, expired, wrong  (moylgrove_orders_drop_pending)
///   pending  -> declined: the card was refused     (moylgrove_orders_mark_declined)
///   any      -> paid: credited, never again        (moylgrove_orders_mark_paid)
/// `order_browsers` notes the browser that started each order ("ORDERID@Chrome 120 on Android (phone)",
/// "|" between), so a pattern in failures can be seen. All of these are internal and hidden from the table and CSV.
function moylgrove_orders_add_pending(&$d, $order_id, $browser = '') {
	$order_id = preg_replace('/[^A-Za-z0-9]/', '', $order_id);
	$list = moylgrove_order_list($d['pending_orders'] ?? '');
	$list[$order_id] = time();
	$d['pending_orders'] = moylgrove_order_list_string(array_slice($list, -5, 5, true));
	if ($browser !== '') {
		$browsers = array_filter(explode('|', (string)($d['order_browsers'] ?? '')), 'strlen');
		$browsers[] = "$order_id@" . preg_replace('/[^A-Za-z0-9 ._()\/+-]/', '', $browser);
		$d['order_browsers'] = implode('|', array_slice($browsers, -8));
	}
}
function moylgrove_orders_drop_pending(&$d, $order_id) {
	$list = moylgrove_order_list($d['pending_orders'] ?? '');
	unset($list[$order_id]);
	$d['pending_orders'] = moylgrove_order_list_string($list);
}
function moylgrove_orders_mark_declined(&$d, $order_id) {
	moylgrove_orders_drop_pending($d, $order_id);
	$list = moylgrove_order_list($d['declined_orders'] ?? '');
	unset($list[$order_id]);
	$list[$order_id] = time();
	$d['declined_orders'] = moylgrove_order_list_string(array_slice($list, -5, 5, true));
}
function moylgrove_orders_mark_paid(&$d, $order_id) {
	// This payment supersedes any other order started for the booking (an earlier try the
	// customer abandoned): don't ask them to finish those, or capture them later
	$d['pending_orders'] = '';
	$declined = moylgrove_order_list($d['declined_orders'] ?? '');
	unset($declined[$order_id]);
	$d['declined_orders'] = moylgrove_order_list_string($declined);
	$paid = moylgrove_order_list($d['paid_orders'] ?? '');
	$paid[$order_id] = time();
	$d['paid_orders'] = moylgrove_order_list_string($paid);
}

/// For this long after an unfinished order was started, the booking page asks the customer to
/// finish it (or start again) and watches for it; a decline is mentioned for a day.
const MG_UNFINISHED_SHOWN = HOUR_IN_SECONDS;
const MG_DECLINE_SHOWN    = DAY_IN_SECONDS;

/// What to tell the customer about paying for this booking, given its data and the result of
/// moylgrove_reconcile_booking: 'paid' (nothing due), 'held', 'waiting' (a recent order not
/// finished), 'declined' (the last attempt was) or 'none'.
function moylgrove_payment_state($data, $result) {
	if (!is_array($data)) return 'none';
	if ((float)($data['totalPrice'] ?? 0) - (float)($data['paid'] ?? 0) < 0.005) return 'paid';
	if ($result === 'held') return 'held';
	$pending  = moylgrove_order_list($data['pending_orders'] ?? '');
	$declined = moylgrove_order_list($data['declined_orders'] ?? '');
	$paid     = moylgrove_order_list($data['paid_orders'] ?? '');
	$started  = $pending ? max($pending) : 0;
	$refused  = $declined ? max($declined) : 0;
	$last     = $paid ? max($paid) : 0; // anything from before the latest payment is history
	if ($started > $last && time() - $started < MG_UNFINISHED_SHOWN) return 'waiting';
	if ($refused && $refused >= $last && time() - $refused < MG_DECLINE_SHOWN) return 'declined';
	return 'none';
}

/// The booking page polls this while an order is unfinished: settle it if PayPal now allows, and say how things stand.
function moylgrove_payment_status(WP_REST_Request $request) {
	global $wpdb;
	$id    = intval($request->get_param('id'));
	$table = $wpdb->prefix . 'moylgrove_forms';
	$row   = $id ? $wpdb->get_row($wpdb->prepare("SELECT text FROM $table WHERE id = %d", $id)) : null;
	if (!$row || !moylgrove_booking_key_ok(json_decode($row->text, true), moylgrove_clean_key($request->get_param('key')))) {
		return new WP_Error('not_found', 'Booking not found', ['status' => 404]);
	}
	$result = moylgrove_reconcile_booking($id, true);
	$row    = $wpdb->get_row($wpdb->prepare("SELECT text FROM $table WHERE id = %d", $id));
	return rest_ensure_response(['state' => $result === 'credited' ? 'paid' : moylgrove_payment_state(json_decode($row->text, true), $result)]);
}

/// How long an order can stay worth checking: PayPal voids unapproved or uncaptured orders after about 3 hours.
const MG_ORDER_LIFETIME = 4 * HOUR_IN_SECONDS;

/// Change a booking's JSON, with the caller holding the booking's payment lock (or not needing it).
function moylgrove_update_booking($id, $change) {
	global $wpdb;
	$table = $wpdb->prefix . 'moylgrove_forms';
	$row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));
	if (!$row) return false;
	$data = json_decode($row->text, true);
	if (!is_array($data)) return false;
	$change($data);
	$text = json_encode($data);
	if ($text === false || strlen($text) >= 60000) return false;
	return $wpdb->replace($table, [
		'id'   => $id,
		'time' => current_time('mysql'),
		'name' => $row->name,
		'text' => $text,
	]) !== false;
}

/// Run $work holding a MySQL lock for this booking, so two requests (the customer's tab, a
/// second tab, a cron check) can't both credit the same payment.
function moylgrove_with_payment_lock($id, $work) {
	global $wpdb;
	$name = 'moylgrove_pay_' . $wpdb->prefix . $id;
	$got  = $wpdb->get_var($wpdb->prepare("SELECT GET_LOCK(%s, 20)", $name));
	try {
		return $work();
	} finally {
		if ($got) $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $name));
	}
}

/// create-order calls this: note the order against the booking and have WP-Cron look at it
/// later, in case the customer never returns to this page after the bank's verification step.
function moylgrove_remember_order($id, $order_id, $browser = '') {
	moylgrove_with_payment_lock($id, function () use ($id, $order_id, $browser) {
		moylgrove_update_booking($id, function (&$data) use ($order_id, $browser) {
			moylgrove_orders_add_pending($data, $order_id, $browser);
		});
	});
	foreach ([3, 15, 45, 120] as $minutes) {
		wp_schedule_single_event(time() + $minutes * MINUTE_IN_SECONDS, 'moylgrove_check_payment', [$id]);
	}
}

/// Bring a PayPal order for booking $id up to date, whatever the browser did or didn't do:
/// an approved order is captured, an already captured one is credited, and either way only once.
/// $notify: send the confirmation now. False only while a booking page is being rendered, which
/// sends it itself.
/// Returns 'credited', 'already', 'waiting' (not approved yet), 'dead' (voided or expired),
/// 'held' (capture pending at PayPal), 'declined' (the card or account was refused), 'wrong_order',
/// 'failed' or 'error'. A declined order is still looked at (and credited if PayPal says the money
/// was captured after all) but is not captured again unless $retry says it has been approved afresh.
function moylgrove_settle_order($id, $order_id, $notify = false, $retry = false) {
	$detail = ''; // what PayPal said, for the log
	$result = moylgrove_with_payment_lock($id, function () use ($id, $order_id, $notify, $retry, &$detail) {
		global $wpdb;
		$table = $wpdb->prefix . 'moylgrove_forms';
		$row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));
		$data  = $row ? json_decode($row->text, true) : null;
		if (!is_array($data)) return 'error';
		if (isset(moylgrove_order_list($data['paid_orders'] ?? '')[$order_id])) return 'already';
		$declined_at = moylgrove_order_list($data['declined_orders'] ?? '')[$order_id] ?? 0;

		$forget = function ($result) use ($id, $order_id) {
			moylgrove_update_booking($id, function (&$d) use ($order_id) {
				moylgrove_orders_drop_pending($d, $order_id);
			});
			return $result;
		};

		$token = moylgrove_get_paypal_token();
		if (is_wp_error($token)) return 'error';
		$base_url = moylgrove_paypal_base_url();

		// Look at the order before taking the money: it must be this booking's, not someone else's
		$fetched = wp_remote_get("$base_url/v2/checkout/orders/" . rawurlencode($order_id), [
			'timeout' => MG_PAYPAL_TIMEOUT,
			'headers' => ['Authorization' => "Bearer $token"],
		]);
		if (is_wp_error($fetched)) { $detail = $fetched->get_error_message(); return 'error'; }
		if (wp_remote_retrieve_response_code($fetched) == 401) {
			moylgrove_paypal_forget_token(); // the next call asks for a fresh one
			$detail = 'PayPal refused the access token';
			return 'error';
		}
		$order = json_decode(wp_remote_retrieve_body($fetched), true);
		if (!moylgrove_order_is_for_booking($order, $id)) {
			error_log("moylgrove-forms: PayPal order $order_id is not for booking $id: " . substr(wp_remote_retrieve_body($fetched), 0, 1500));
			return $forget('wrong_order');
		}

		$status = $order['status'] ?? '';
		if ($declined_at && !$retry && $status !== 'COMPLETED') return 'declined';
		if ($status === 'APPROVED' && (float)($data['totalPrice'] ?? 0) - (float)($data['paid'] ?? 0) < 0.005) {
			return $forget('dead'); // a left-over order: nothing is owed, so don't take it
		}
		if ($status === 'APPROVED') {
			$response = wp_remote_post("$base_url/v2/checkout/orders/" . rawurlencode($order_id) . "/capture", [
				'timeout' => MG_PAYPAL_CAPTURE_TIMEOUT,
				'headers' => [
					'Content-Type'      => 'application/json',
					'Authorization'     => "Bearer $token",
					// Capturing twice is harmless; after a decline it's a new request, or PayPal may repeat the old answer
					'PayPal-Request-Id' => "moylgrove-$order_id" . ($declined_at ? "-$declined_at" : ''),
				],
				'body' => '{}',
			]);
			if (is_wp_error($response)) { $detail = 'capture request: ' . $response->get_error_message(); return 'error'; }
			$order = json_decode(wp_remote_retrieve_body($response), true);
			if (($order['status'] ?? '') !== 'COMPLETED') {
				error_log("moylgrove-forms: PayPal capture of order $order_id for booking $id failed: " . substr(wp_remote_retrieve_body($response), 0, 1500));
				$detail = moylgrove_paypal_issue($order); // e.g. INSTRUMENT_DECLINED, PAYER_ACTION_REQUIRED
				if (!in_array('INSTRUMENT_DECLINED', array_column((array)($order['details'] ?? []), 'issue'), true)) return 'failed';
				// Refused: nothing taken. Stop trying this order, and remember to tell the customer
				moylgrove_update_booking($id, function (&$d) use ($order_id) {
					moylgrove_orders_mark_declined($d, $order_id);
				});
				return 'declined';
			}
		} elseif ($status !== 'COMPLETED') {
			$detail = "order status $status";
			return in_array($status, ['VOIDED'], true) ? $forget('dead') : 'waiting';
		}

		$amount = moylgrove_captured_amount($order, $id);
		if ($amount <= 0 && moylgrove_has_held_capture($order, $id)) {
			// PayPal has the money but is holding it (e.g. for review). It will tell us with a
			// PAYMENT.CAPTURE.COMPLETED webhook, which settles this order again.
			error_log("moylgrove-forms: PayPal order $order_id for booking $id has a capture that is pending, not yet creditable");
			$detail = 'capture pending at PayPal';
			return 'held';
		}
		if ($amount <= 0) {
			error_log("moylgrove-forms: PayPal order $order_id for booking $id captured nothing creditable: " . substr(json_encode($order), 0, 1500));
			$detail = 'captured nothing creditable';
			return 'failed';
		}

		moylgrove_update_booking($id, function (&$d) use ($order_id, $amount) {
			$d['paid'] = number_format(round($amount + (float)($d['paid'] ?? 0), 2), 2, '.', '');
			// A confirmation is owed. The form shortcode, which has the email template, sends it
			// and clears this: run for it just below, or by the page view that got us here.
			$d['confirm_due'] = '1';
			moylgrove_orders_mark_paid($d, $order_id);
		});

		// Cancel the pending "please pay" delayed email
		wp_clear_scheduled_hook('moylgrove_delayed_email', [$id]);
		delete_transient("moylgrove_pending_email_$id");

		return 'credited';
	});
	// One line for every outcome, so a customer's problem can be traced
	error_log("moylgrove-forms: PayPal settle of order $order_id for booking $id: $result" . ($detail !== '' ? " ($detail)" : ''));
	// The page polls and cron revisits, so 'waiting' and 'already' would drown the log; the rest are worth keeping
	if (!in_array($result, ['waiting', 'already', 'dead'], true)) moylgrove_payment_log($id, $order_id, "settle: $result", $detail);
	// Outside the lock: rendering the page and sending mail can take a while
	if ($notify && $result === 'credited') moylgrove_send_payment_confirmation($id);
	return $result;
}

/// Settle every order still pending for the booking. Called when its page is viewed, polled, and by cron.
/// Returns the most telling outcome: 'credited', else 'held', 'waiting', 'declined' or 'none'.
function moylgrove_reconcile_booking($id, $notify = false) {
	global $wpdb;
	$table = $wpdb->prefix . 'moylgrove_forms';
	$row   = $wpdb->get_row($wpdb->prepare("SELECT text FROM $table WHERE id = %d", $id));
	$data  = $row ? json_decode($row->text, true) : null;
	if (!is_array($data)) return 'none';

	$results = [];
	// While money is still owed, look again at recently declined orders: one may have gone through since
	if ((float)($data['totalPrice'] ?? 0) - (float)($data['paid'] ?? 0) >= 0.005) {
		foreach (moylgrove_order_list($data['declined_orders'] ?? '') as $order_id => $refused) {
			if (time() - $refused < MG_DECLINE_SHOWN) $results[] = moylgrove_settle_order($id, $order_id, $notify);
		}
	}
	foreach (moylgrove_order_list($data['pending_orders'] ?? '') as $order_id => $created) {
		if (time() - $created > MG_ORDER_LIFETIME) {
			moylgrove_with_payment_lock($id, function () use ($id, $order_id) {
				moylgrove_update_booking($id, function (&$d) use ($order_id) {
					moylgrove_orders_drop_pending($d, $order_id);
				});
			});
			continue;
		}
		$results[] = moylgrove_settle_order($id, $order_id, $notify);
	}
	foreach (['credited', 'held', 'waiting', 'declined'] as $outcome) {
		if (in_array($outcome, $results, true)) return $outcome;
	}
	return 'none';
}

/// Take on the job of sending the booking's owed confirmation: true for exactly one caller.
function moylgrove_claim_confirmation($id) {
	return moylgrove_with_payment_lock($id, function () use ($id) {
		$claimed = false;
		moylgrove_update_booking($id, function (&$d) use (&$claimed) {
			$claimed = !empty($d['confirm_due']);
			unset($d['confirm_due']);
		});
		return $claimed;
	});
}

const MG_CONFIRM_TRIES = 5;

/// After trying to send a claimed confirmation: if the mail system refused it, owe it again and
/// have cron retry (a view of the booking will too), up to MG_CONFIRM_TRIES attempts.
function moylgrove_confirmation_result($id, $sent) {
	$tries = 0;
	moylgrove_with_payment_lock($id, function () use ($id, $sent, &$tries) {
		moylgrove_update_booking($id, function (&$d) use ($sent, &$tries) {
			if ($sent) {
				unset($d['confirm_tries']);
				return;
			}
			$tries = (int)($d['confirm_tries'] ?? 0) + 1;
			$d['confirm_tries'] = (string)$tries;
			if ($tries < MG_CONFIRM_TRIES) $d['confirm_due'] = '1';
		});
	});
	if ($sent) return;
	if ($tries < MG_CONFIRM_TRIES) {
		error_log("moylgrove-forms: confirmation for booking $id not sent (attempt $tries); will retry");
		wp_schedule_single_event(time() + 15 * $tries * MINUTE_IN_SECONDS, 'moylgrove_check_payment', [$id]);
	} else {
		error_log("moylgrove-forms: confirmation for booking $id not sent after $tries attempts; giving up");
	}
}

/// Send the confirmation a booking is owed, now, without waiting for anyone to view its page.
/// The booking's row names its page, and the page's shortcode holds the email template: render the
/// page content for this booking, and the shortcode sends the usual email. If the shortcode doesn't
/// run (page gone, or the form isn't in the post content), send a plain note. If rendering breaks,
/// the confirmation stays owed for the next view of the booking.
function moylgrove_send_payment_confirmation($id) {
	global $wpdb;
	$table = $wpdb->prefix . 'moylgrove_forms';
	$row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));
	$data  = $row ? json_decode($row->text, true) : null;
	if (!is_array($data) || empty($data['confirm_due'])) {
		error_log("moylgrove-forms: confirmation for booking $id: nothing owed (already sent, or not due)");
		return;
	}
	$GLOBALS['moylgrove_confirmation_tried'] = false;
	$page = get_page_by_path($row->name, OBJECT, ['page', 'post']);
	error_log("moylgrove-forms: confirmation for booking $id: " . ($page ? "rendering page '{$row->name}' to send it" : "no page '{$row->name}' found, will send the plain note"));
	if ($page) {
		$GLOBALS['moylgrove_render_for'] = ['post' => $page, 'id' => $id, 'key' => moylgrove_clean_key($data['key'] ?? '')];
		$level = ob_get_level();
		try {
			ob_start();
			apply_filters('the_content', $page->post_content);
		} catch (Throwable $e) {
			error_log("moylgrove-forms: could not render the page to confirm booking $id: " . $e->getMessage());
			return;
		} finally {
			while (ob_get_level() > $level) ob_end_clean();
			unset($GLOBALS['moylgrove_render_for']);
		}
	}
	if ($GLOBALS['moylgrove_confirmation_tried']) {
		error_log("moylgrove-forms: confirmation for booking $id: the page's own shortcode handled it");
		return;
	}
	if (!moylgrove_claim_confirmation($id)) {
		error_log("moylgrove-forms: confirmation for booking $id: the page's shortcode did not run, and someone else has already taken the confirmation");
		return;
	}
	error_log("moylgrove-forms: confirmation for booking $id: the page's shortcode did not send it; sending the plain note");
	moylgrove_confirmation_result($id, moylgrove_send_payment_received($id, $row, $data));
}

/// A plain "payment received" email: the fallback when the page's email template isn't available.
function moylgrove_send_payment_received($id, $row, $data) {
	$customer = (isset($data['email']) && is_string($data['email']) && is_email($data['email'])) ? $data['email'] : '';
	$page  = get_page_by_path($row->name);
	$title = $page ? html_entity_decode(get_the_title($page)) : $row->name;
	$link  = $page ? moylgrove_booking_link(get_permalink($page), $id, $data) : '';
	$message = '';
	if ($customer === '') {
		$message = "(The booking has no valid customer email, so this wasn't sent to them.)\n\n";
	}
	$message .= "Thank you! We have received your payment for '$title' (booking $id). Total paid: £" . number_format((float)($data['paid'] ?? 0), 2) . ".\n";
	if ($link !== '') $message .= "\nYou can see or adjust your booking here: $link\n";
	$message .= "\nMoylgrove Old School Hall\ninfo@moylgrove.wales\n";
	$to   = $customer !== '' ? $customer : 'info@moylgrove.wales';
	$sent = wp_mail($to, "Booking at Moylgrove: payment received", $message, $customer !== '' ? ['Bcc: info@moylgrove.wales'] : []);
	error_log("moylgrove-forms: plain 'payment received' note for booking $id to $to: " . ($sent ? 'handed to the mail system' : 'REFUSED by the mail system'));
	return $sent;
}

add_action('moylgrove_check_payment', 'moylgrove_check_payment');
function moylgrove_check_payment($id) {
	moylgrove_reconcile_booking((int)$id, true);
	moylgrove_send_payment_confirmation((int)$id); // any still owed, e.g. one the mail system refused
}

/// Is this request really from PayPal? Ask PayPal to check the signature of the raw body.
function moylgrove_verify_webhook(WP_REST_Request $request, $raw) {
	$mode       = get_option('moylgrove_paypal_mode', 'sandbox');
	$webhook_id = trim((string)get_option("moylgrove_paypal_webhook_id_$mode", ''));
	if ($webhook_id === '') {
		error_log('moylgrove-forms: PayPal webhook received but no webhook ID is set on the Moylgrove Forms admin page');
		return false;
	}
	$token = moylgrove_get_paypal_token();
	if (is_wp_error($token)) return false;
	$headers = [];
	foreach (['auth_algo', 'cert_url', 'transmission_id', 'transmission_sig', 'transmission_time'] as $h) {
		$headers[$h] = (string)$request->get_header('paypal_' . $h);
		if ($headers[$h] === '') return false;
	}
	// The event must go to PayPal exactly as received, so build the JSON around the raw body
	$body = '{"auth_algo":' . json_encode($headers['auth_algo'])
		. ',"cert_url":' . json_encode($headers['cert_url'])
		. ',"transmission_id":' . json_encode($headers['transmission_id'])
		. ',"transmission_sig":' . json_encode($headers['transmission_sig'])
		. ',"transmission_time":' . json_encode($headers['transmission_time'])
		. ',"webhook_id":' . json_encode($webhook_id)
		. ',"webhook_event":' . $raw . '}';
	$response = wp_remote_post(moylgrove_paypal_base_url() . '/v1/notifications/verify-webhook-signature', [
		'timeout' => MG_PAYPAL_TIMEOUT,
		'headers' => ['Content-Type' => 'application/json', 'Authorization' => "Bearer $token"],
		'body'    => $body,
	]);
	if (is_wp_error($response)) return false;
	$reply = json_decode(wp_remote_retrieve_body($response), true);
	return is_array($reply) && ($reply['verification_status'] ?? '') === 'SUCCESS';
}

/// PayPal's notifications. They only tell us which order to look at: the money is credited by
/// moylgrove_settle_order, from what PayPal says about the order when we ask it, never from the
/// notification's own contents. 200 means "got it" (PayPal stops retrying); 500 asks PayPal to retry.
function moylgrove_paypal_webhook(WP_REST_Request $request) {
	global $wpdb;
	$raw = $request->get_body();
	if (!moylgrove_verify_webhook($request, $raw)) {
		return new WP_Error('bad_signature', 'Could not verify this notification', ['status' => 400]);
	}
	$event    = json_decode($raw, true);
	$type     = is_array($event) ? ($event['event_type'] ?? '') : '';
	$resource = is_array($event) ? ($event['resource'] ?? []) : [];
	if ($type === 'CHECKOUT.ORDER.APPROVED') {
		$order_id   = $resource['id'] ?? '';
		$booking_id = $resource['purchase_units'][0]['custom_id'] ?? '';
	} elseif ($type === 'PAYMENT.CAPTURE.COMPLETED') {
		$order_id   = $resource['supplementary_data']['related_ids']['order_id'] ?? '';
		$booking_id = $resource['custom_id'] ?? '';
	} else {
		return rest_ensure_response(['ignored' => $type]);
	}
	$order_id   = preg_replace('/[^A-Za-z0-9]/', '', (string)$order_id);
	$booking_id = ctype_digit((string)$booking_id) ? (int)$booking_id : 0;
	$table = $wpdb->prefix . 'moylgrove_forms';
	if ($order_id === '' || !$booking_id || !$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE id = %d", $booking_id))) {
		return rest_ensure_response(['ignored' => 'not one of our bookings']);
	}
	// Nobody is looking at the page, so settling also sends the confirmation
	// An approval made after we recorded a decline is a new one, worth capturing; a redelivery of
	// the approval that was declined is older than the decline
	$data     = json_decode((string)$wpdb->get_var($wpdb->prepare("SELECT text FROM $table WHERE id = %d", $booking_id)), true);
	$declined = moylgrove_order_list($data['declined_orders'] ?? '')[$order_id] ?? 0;
	$fresh    = $type === 'CHECKOUT.ORDER.APPROVED' && $declined && strtotime((string)($event['create_time'] ?? '')) > $declined;
	$result = moylgrove_settle_order($booking_id, $order_id, true, $fresh);
	if ($result === 'error' || $result === 'failed') {
		return new WP_Error('not_settled', 'Could not settle that order; please retry', ['status' => 500]);
	}
	return rest_ensure_response(['result' => $result]);
}

function moylgrove_capture_paypal_order(WP_REST_Request $request) {
	global $wpdb;
	$order_id = preg_replace('/[^A-Za-z0-9]/', '', (string)$request->get_param('orderID'));
	$id       = intval($request->get_param('id'));
	if (!$order_id || !$id) {
		return new WP_Error('missing_params', 'Missing orderID or id', ['status' => 400]);
	}

	// Only whoever holds the booking's key may credit a payment to it
	$table = $wpdb->prefix . 'moylgrove_forms';
	$row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));
	if (!$row || !moylgrove_booking_key_ok(json_decode($row->text, true), moylgrove_clean_key($request->get_param('key')))) {
		return new WP_Error('not_found', 'Booking not found', ['status' => 404]);
	}

	$result = moylgrove_settle_order($id, $order_id, true, true);
	if (!in_array($result, ['credited', 'already'], true)) moylgrove_payment_log($id, $order_id, "capture-order replied: $result");
	if ($result === 'credited' || $result === 'already') {
		return rest_ensure_response(['success' => true]);
	}
	if ($result === 'declined') {
		return rest_ensure_response(['success' => false, 'declined' => true]);
	}
	if ($result === 'held') {
		return rest_ensure_response(['success' => false, 'held' => true]);
	}
	if ($result === 'wrong_order') {
		return new WP_Error('wrong_order', 'That payment is not for this booking', ['status' => 400]);
	}
	return new WP_Error('capture_failed', 'Payment capture failed', ['status' => 500]);
}

