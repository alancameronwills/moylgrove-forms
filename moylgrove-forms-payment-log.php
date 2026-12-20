<?php
/// What happened to each payment attempt, so a customer who "couldn't pay by card" can be traced:
/// the browser they used, what PayPal said, and what the page's JavaScript saw in PayPal's window
/// (which the server can't otherwise see). Shown under Tools > PayPal payment log.

const MG_PAYMENT_LOG = 'moylgrove_payment_log';
const MG_PAYMENT_LOG_SIZE = 50;

/// A short plain description of the visitor's browser, e.g. "Chrome 120 on Android 14 (mobile)".
/// Only letters, digits and a few punctuation marks come out, so it can be stored and shown safely.
function moylgrove_browser_summary($ua = null) {
	$ua = (string)($ua ?? ($_SERVER['HTTP_USER_AGENT'] ?? ''));
	if ($ua === '') return 'unknown browser';
	$ua = substr($ua, 0, 400);

	$app = '';
	foreach (['FBAN|FBAV|FB_IAB' => 'Facebook app', 'Instagram' => 'Instagram app', 'GSA/' => 'Google app', 'MicroMessenger' => 'WeChat',
		'Snapchat' => 'Snapchat', 'musical_ly|BytedanceWebview|TikTok' => 'TikTok', 'LinkedInApp' => 'LinkedIn app', 'Twitter' => 'Twitter app',
		'Line/' => 'Line app', 'Messenger' => 'Messenger app'] as $pattern => $label) {
		if (preg_match("#$pattern#", $ua)) { $app = $label; break; }
	}
	if ($app === '' && preg_match('#; wv\)#', $ua)) $app = 'Android WebView';

	$browser = 'unknown browser';
	foreach ([
		'#EdgA?/([\d]+)#'            => 'Edge',
		'#OPR/([\d]+)#'              => 'Opera',
		'#SamsungBrowser/([\d]+)#'   => 'Samsung Internet',
		'#(?:Firefox|FxiOS)/([\d]+)#' => 'Firefox',
		'#(?:Chrome|CriOS)/([\d]+)#' => 'Chrome',
		'#Version/([\d]+)[^ ]* (?:Mobile/\S+ )?Safari#' => 'Safari',
	] as $pattern => $label) {
		if (preg_match($pattern, $ua, $m)) { $browser = "$label $m[1]"; break; }
	}
	if ($browser === 'unknown browser' && stripos($ua, 'Safari') !== false) $browser = 'Safari';

	$os = '';
	if (preg_match('#Windows NT ([\d.]+)#', $ua, $m)) $os = 'Windows ' . $m[1];
	elseif (preg_match('#Android ([\d.]+)#', $ua, $m)) $os = 'Android ' . $m[1];
	elseif (preg_match('#(?:iPhone|CPU) OS ([\d_]+)#', $ua, $m)) $os = 'iOS ' . str_replace('_', '.', $m[1]);
	elseif (stripos($ua, 'iPad') !== false) $os = 'iPadOS';
	elseif (stripos($ua, 'Mac OS X') !== false) $os = 'macOS';
	elseif (stripos($ua, 'CrOS') !== false) $os = 'ChromeOS';
	elseif (stripos($ua, 'Linux') !== false) $os = 'Linux';

	$device = stripos($ua, 'Mobi') !== false ? 'mobile' : ((stripos($ua, 'iPad') !== false || stripos($ua, 'Tablet') !== false) ? 'tablet' : 'desktop');
	$text = ($app !== '' ? "$app in " : '') . $browser . ($os !== '' ? " on $os" : '') . " ($device)";
	return substr(preg_replace('/[^A-Za-z0-9 ._()\/+-]/', '', $text), 0, 100);
}

/// PayPal's own words for what went wrong, from an error reply: "UNPROCESSABLE_ENTITY: INSTRUMENT_DECLINED (debug id)".
function moylgrove_paypal_issue($body) {
	if (!is_array($body)) return 'no readable reply from PayPal';
	$issues = [];
	foreach ((array)($body['details'] ?? []) as $d) {
		if (is_array($d) && !empty($d['issue'])) $issues[] = (string)$d['issue'];
	}
	$text = (string)($body['name'] ?? ($body['error'] ?? 'error'));
	if ($issues) $text .= ': ' . implode(', ', $issues);
	if (!empty($body['debug_id'])) $text .= ' (PayPal debug id ' . $body['debug_id'] . ')';
	return substr(preg_replace('/[^A-Za-z0-9 ._:,()\-]/', '', $text), 0, 200);
}

/// Keep a line about a payment attempt (the last MG_PAYMENT_LOG_SIZE are kept). $browser: true to note this request's browser.
function moylgrove_payment_log($booking, $order, $event, $detail = '', $browser = true) {
	$log = get_option(MG_PAYMENT_LOG, []);
	$log = is_array($log) ? $log : [];
	$clean = function ($v, $n) { return substr(preg_replace('/[^A-Za-z0-9 ._:,()\/+\-]/', '', (string)$v), 0, $n); };
	array_unshift($log, [
		'time'    => current_time('mysql'),
		'booking' => (int)$booking,
		'order'   => $clean($order, 30),
		'event'   => $clean($event, 60),
		'detail'  => $clean($detail, 300),
		'browser' => $browser ? moylgrove_browser_summary() : '',
	]);
	update_option(MG_PAYMENT_LOG, array_slice($log, 0, MG_PAYMENT_LOG_SIZE), false);
}

/// The page's JavaScript says something went wrong in PayPal's window (or that PayPal's script didn't load).
function moylgrove_payment_event(WP_REST_Request $request) {
	global $wpdb;
	$id    = intval($request->get_param('id'));
	$table = $wpdb->prefix . 'moylgrove_forms';
	$row   = $id ? $wpdb->get_row($wpdb->prepare("SELECT text FROM $table WHERE id = %d", $id)) : null;
	if (!$row || !moylgrove_booking_key_ok(json_decode($row->text, true), moylgrove_clean_key($request->get_param('key')))) {
		return new WP_Error('not_found', 'Booking not found', ['status' => 404]);
	}
	$event = (string)$request->get_param('event');
	if (!in_array($event, ['error', 'cancel', 'capture-failed', 'sdk-missing'], true)) {
		return new WP_Error('bad_event', 'Unknown event', ['status' => 400]);
	}
	// Anyone holding the key can post here: cap how much goes into the log
	$count_key = "moylgrove_events_$id";
	$count = (int)get_transient($count_key);
	if ($count >= 20) return rest_ensure_response(['logged' => false]);
	set_transient($count_key, $count + 1, HOUR_IN_SECONDS);

	$order  = preg_replace('/[^A-Za-z0-9]/', '', (string)$request->get_param('orderID'));
	$detail = (string)$request->get_param('detail');
	error_log("moylgrove-forms: PayPal browser event '$event' for booking $id order $order: " . substr(preg_replace('/[^\x20-\x7e]/', '', $detail), 0, 300) . ' [' . moylgrove_browser_summary() . ']');
	moylgrove_payment_log($id, $order, "browser: $event", $detail);
	return rest_ensure_response(['logged' => true]);
}

add_action('admin_menu', function () {
	add_management_page('PayPal payment log', 'PayPal payment log', 'manage_options', 'moylgrove-payment-log', 'moylgrove_payment_log_page');
});

function moylgrove_payment_log_page() {
	if (!current_user_can('manage_options')) return;
	if (isset($_POST['moylgrove_clear_payment_log']) && check_admin_referer('moylgrove_clear_payment_log')) {
		delete_option(MG_PAYMENT_LOG);
	}
	$log = get_option(MG_PAYMENT_LOG, []);
	echo '<div class="wrap"><h1>PayPal payment log</h1>';
	echo '<p>The last ' . (int)MG_PAYMENT_LOG_SIZE . ' payment events, newest first: orders started, what PayPal replied, and what the customer&rsquo;s browser reported. '
		. '&ldquo;browser: cancel&rdquo; means the PayPal window was closed; &ldquo;browser: error&rdquo; means PayPal&rsquo;s own window failed. The browser shown is the one making that request.</p>';
	if (empty($log)) {
		echo '<p><b>Nothing logged yet.</b></p>';
	} else {
		echo '<table class="widefat striped"><thead><tr><th>Time</th><th>Booking</th><th>Order</th><th>Event</th><th>Detail</th><th>Browser</th></tr></thead><tbody>';
		foreach ($log as $e) {
			echo '<tr>';
			foreach (['time', 'booking', 'order', 'event', 'detail', 'browser'] as $k) echo '<td>' . esc_html($e[$k] ?? '') . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
	echo '<form method="post">';
	wp_nonce_field('moylgrove_clear_payment_log');
	echo '<p><button class="button" name="moylgrove_clear_payment_log" value="1">Clear the log</button></p></form></div>';
}

// WordPress hands us the mail system's own error when it can't send (wp_mail only says false)
add_action('wp_mail_failed', function ($error) {
	if (!is_wp_error($error)) return;
	$to = (array)($error->get_error_data()['to'] ?? []);
	error_log('moylgrove-forms: wp_mail failed: ' . $error->get_error_message() . ($to ? ' (to ' . implode(', ', array_map('strval', $to)) . ')' : ''));
});
