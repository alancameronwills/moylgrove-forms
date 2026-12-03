<?php
/// TEMPORARY: records what arrives at the PayPal webhook, shown under Tools > PayPal webhook log.
/// To remove: delete this file and its include in moylgrove-forms.php, and the option
/// moylgrove_webhook_log (the page's "Clear the log" button does that).

const MG_WEBHOOK_LOG = 'moylgrove_webhook_log';
const MG_WEBHOOK_LOG_SIZE = 30;

// Watches the webhook's replies, so the webhook code itself is untouched
add_filter('rest_request_after_callbacks', 'moylgrove_log_webhook', 10, 3);

function moylgrove_log_webhook($response, $handler, $request) {
	if ($request->get_route() !== '/moylgrove/v1/paypal-webhook') return $response;
	// Anyone can post here, so keep only short, plain strings
	$clean = function ($v) { return is_scalar($v) ? substr(preg_replace('/[^A-Za-z0-9 ._:\-]/', '', (string)$v), 0, 60) : ''; };
	$event    = json_decode($request->get_body(), true);
	$event    = is_array($event) ? $event : [];
	$resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
	$type     = $clean($event['event_type'] ?? '');
	$capture  = strpos($type, 'PAYMENT.CAPTURE') === 0;
	$mode     = get_option('moylgrove_paypal_mode', 'sandbox');

	if (is_wp_error($response)) {
		if ($response->get_error_code() === 'bad_signature') {
			if (trim((string)get_option("moylgrove_paypal_webhook_id_$mode", '')) === '') {
				$outcome = "REFUSED: no Webhook ID is set for $mode mode";
			} elseif (!$request->get_header('paypal_transmission_sig')) {
				$outcome = 'REFUSED: no PayPal signature headers (not sent by PayPal, or stripped by the web server)';
			} else {
				$outcome = "REFUSED: PayPal did not confirm the signature (does the Webhook ID belong to this URL and to $mode mode?)";
			}
		} else {
			$outcome = 'ERROR (PayPal will retry): ' . $response->get_error_message();
		}
	} else {
		$data = rest_ensure_response($response)->get_data();
		$outcome = isset($data['result']) ? 'OK: verified, order ' . $clean($data['result'])
			: 'OK: verified, ignored (' . $clean($data['ignored'] ?? '') . ')';
	}

	$log = get_option(MG_WEBHOOK_LOG, []);
	$log = is_array($log) ? $log : [];
	array_unshift($log, [
		'time'    => current_time('mysql'),
		'mode'    => $mode,
		'type'    => $type,
		'order'   => $clean($capture ? ($resource['supplementary_data']['related_ids']['order_id'] ?? '') : ($resource['id'] ?? '')),
		'booking' => $clean($capture ? ($resource['custom_id'] ?? '') : ($resource['purchase_units'][0]['custom_id'] ?? '')),
		'outcome' => $outcome,
	]);
	update_option(MG_WEBHOOK_LOG, array_slice($log, 0, MG_WEBHOOK_LOG_SIZE), false);
	error_log("moylgrove-forms: PayPal webhook $type: $outcome");
	return $response;
}

add_action('admin_menu', function () {
	add_management_page('PayPal webhook log', 'PayPal webhook log', 'manage_options', 'moylgrove-webhook-log', 'moylgrove_webhook_log_page');
});

function moylgrove_webhook_log_page() {
	if (!current_user_can('manage_options')) return;
	if (isset($_POST['moylgrove_clear_log']) && check_admin_referer('moylgrove_clear_log')) {
		delete_option(MG_WEBHOOK_LOG);
	}
	$mode = get_option('moylgrove_paypal_mode', 'sandbox');
	$set  = trim((string)get_option("moylgrove_paypal_webhook_id_$mode", '')) !== '';
	$log  = get_option(MG_WEBHOOK_LOG, []);
	echo '<div class="wrap"><h1>PayPal webhook log (temporary)</h1>';
	echo '<p>Mode: <b>' . esc_html($mode) . '</b>. Webhook ID for this mode: <b>' . ($set ? 'set' : 'NOT SET') . '</b>.<br>'
		. 'URL to register with PayPal: <code>' . esc_html(rest_url('moylgrove/v1/paypal-webhook')) . '</code></p>';
	echo '<p>Make a payment, then reload this page. A working webhook shows lines starting <b>OK: verified</b>. '
		. 'Events from PayPal&rsquo;s Webhooks Simulator are expected to be refused, as they can&rsquo;t be verified.</p>';
	if (empty($log)) {
		echo '<p><b>Nothing received yet.</b></p>';
	} else {
		echo '<table class="widefat striped"><thead><tr><th>Time</th><th>Mode</th><th>Event</th><th>Order</th><th>Booking</th><th>Outcome</th></tr></thead><tbody>';
		foreach ($log as $e) {
			echo '<tr>';
			foreach (['time', 'mode', 'type', 'order', 'booking', 'outcome'] as $k) echo '<td>' . esc_html($e[$k] ?? '') . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
	echo '<form method="post">';
	wp_nonce_field('moylgrove_clear_log');
	echo '<p><button class="button" name="moylgrove_clear_log" value="1">Clear the log</button></p></form></div>';
}
