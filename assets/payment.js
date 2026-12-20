/* Moylgrove Forms: the PayPal payment part of the booking page.
 * Settings come from the page as window.moylgrovePay:
 *   {createUrl, captureUrl, statusUrl, eventUrl, state}
 * and the booking's window.id and window.key are set by the page.
 */
jQuery(function () {
	var cfg = window.moylgrovePay;
	if (!cfg) return;

	// A new string for each new try at paying (see create-order)
	var newAttempt = function () { return Math.random().toString(36).slice(2, 12); };
	var attempt = newAttempt();
	var bookingUrl = function () {
		return location.pathname + '?id=' + window.id + (window.key ? '&key=' + window.key : '') + '&_t=' + Date.now() + '#form';
	};
	var container = jQuery('#paypal-button-container');

	// Tell the server what went wrong in the browser: PayPal's popup is out of its sight.
	var report = function (event, detail, orderID) {
		try {
			var body = JSON.stringify({id: window.id, key: window.key, event: event, detail: String(detail || '').slice(0, 300), orderID: orderID || ''});
			if (navigator.sendBeacon) {
				navigator.sendBeacon(cfg.eventUrl, new Blob([body], {type: 'application/json'}));
			} else {
				fetch(cfg.eventUrl, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: body, keepalive: true});
			}
		} catch (e) {}
	};

	var panel = function (html) {
		var p = jQuery('<div id="moylgrove-payment-panel" style="background:#ffd27f;color:#000;border:2px solid #c60;padding:10px;margin:8px 0;font-size:1rem"></div>').html(html);
		container.before(p);
		return p;
	};
	var heldMessage = 'PayPal has accepted your payment but is holding it for a short check. Please do not pay again: we will register it and email you when PayPal releases it.';
	var warning = jQuery('<p class="moylgrove-paypal-note" style="font-weight:bold;font-size:1rem">Paying by card? Your bank might use its app to check it\u2019s you. Afterwards, switch back to this window and wait a few seconds for the transaction to go through.</p>');
	container.before(warning);

	if (cfg.state === 'waiting') {
		var unfinished = panel('<p><b>Your payment isn\u2019t finished.</b> Open your browser\u2019s tabs and return to the PayPal window to finish paying.</p>'
			+ '<p>If you can\u2019t find that window, you can start again:</p>'
			+ '<button type="button" id="moylgrove-start-again">Start payment again</button>');
		container.hide();
		warning.hide();
		var polls = 0, polling = false, timer;
		var poll = function () {
			if (polling) return;
			polling = true;
			fetch(cfg.statusUrl, {
				method: 'POST',
				headers: {'Content-Type': 'application/json'},
				body: JSON.stringify({id: window.id, key: window.key})
			}).then(function (r) { return r.json(); }).then(function (status) {
				if (status.state === 'paid' || status.state === 'declined') {
					clearInterval(timer);
					location.replace(bookingUrl());
				} else if (status.state === 'held') {
					clearInterval(timer);
					unfinished.html('<p>' + heldMessage + '</p>');
				}
			}).catch(function () {}).then(function () { polling = false; });
		};
		// Every 8 seconds for 10 minutes, and as soon as they come back to this tab
		timer = setInterval(function () { if (++polls > 75) clearInterval(timer); else if (!document.hidden) poll(); }, 8000);
		document.addEventListener('visibilitychange', function () { if (!document.hidden && unfinished.is(':visible')) poll(); });
		jQuery('#moylgrove-start-again').on('click', function () {
			clearInterval(timer);
			unfinished.hide();
			container.show();
			warning.show();
		});
		unfinished[0].scrollIntoView({block: 'center'});
	} else if (cfg.state === 'held') {
		panel('<p>' + heldMessage + '</p>')[0].scrollIntoView({block: 'center'});
		container.hide();
		warning.hide();
	} else if (cfg.state === 'declined') {
		panel('<p><b>Your last payment was declined, and nothing was taken.</b> Please try again, perhaps with a different card. If your bank sent you a code by text or app, check you entered it exactly. Your bank may be able to tell you why.</p>')[0].scrollIntoView({block: 'center'});
	}

	if (typeof paypal === 'undefined') {
		report('sdk-missing', 'The PayPal script did not load');
		return;
	}
	var message = function (text) {
		jQuery('#moylgrove-paypal-msg').remove();
		container.after(jQuery('<p id="moylgrove-paypal-msg" style="font-size:1rem"></p>').text(text));
	};
	var lastOrder = '';
	paypal.Buttons({
		createOrder: function () {
			return fetch(cfg.createUrl, {
				method: 'POST',
				headers: {'Content-Type': 'application/json'},
				body: JSON.stringify({id: window.id, key: window.key, attempt: attempt})
			}).then(function (r) { return r.json(); }).then(function (data) {
				if (!data || !data.id) throw new Error('no order');
				lastOrder = data.id;
				return data.id;
			});
		},
		onCancel: function (data) {
			report('cancel', 'The PayPal window was closed or cancelled', data && data.orderID || lastOrder);
			attempt = newAttempt();
			message('Your payment was cancelled and nothing has been taken. You can try again when you are ready.');
		},
		onError: function (err) {
			report('error', err && (err.message || err), lastOrder);
			attempt = newAttempt();
			message('Sorry, something went wrong with PayPal. Don\u2019t pay again: reload this page in a few minutes.');
		},
		onApprove: function (data) {
			container[0].innerHTML = '<p style="font-size:1rem">Processing payment\u2026</p>';
			var bookingId = window.id;
			var keyParam = window.key ? '&key=' + window.key : '';
			return fetch(cfg.captureUrl, {
				method: 'POST',
				headers: {'Content-Type': 'application/json'},
				body: JSON.stringify({orderID: data.orderID, id: bookingId, key: window.key})
			}).then(function (r) { return r.json(); }).then(function (result) {
				if (result && result.declined) {
					// The reloaded page says it was declined, and offers fresh buttons
					location.replace(bookingUrl());
					return;
				}
				if (result && result.held) {
					container[0].innerHTML = '<p style="font-size:1rem">' + heldMessage + '</p>';
					return;
				}
				if (!result || !result.success) {
					throw new Error('not credited');
				}
				// Use a timestamp so the browser always issues a fresh GET
				// even if the URL is unchanged (same ?id= param).
				location.replace(location.pathname + '?id=' + bookingId + keyParam + '&_t=' + Date.now() + '#form');
			}).catch(function (e) {
				report('capture-failed', e && e.message, data.orderID);
				container[0].innerHTML =
					'<p style="font-size:1rem">We could not confirm your payment on this page. If PayPal has taken the money, please do not pay again: ' +
					'<a href="' + location.pathname + '?id=' + bookingId + keyParam + '">reload this page</a>, or email info@moylgrove.wales quoting booking ' + bookingId + '.</p>';
			});
		}
	}).render('#paypal-button-container');
});
