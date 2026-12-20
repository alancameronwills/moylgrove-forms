<?php
// Installed by moylgrove-forms/tests; removed by its teardown. Stands in for PayPal's REST API
// (sandbox) so the tests can create, approve and capture orders without the network.
// Orders live in a JSON file the tests edit: {"seq":n,"orders":{id:{status,custom_id,amount,capture_status?}},"calls":[...],"verifies":[raw bodies]}
const MG_MOCK_STATE = __STATE__;

foreach (['moylgrove_paypal_mode' => 'sandbox', 'moylgrove_paypal_client_id_sandbox' => 'test', 'moylgrove_paypal_secret_sandbox' => 'test', 'moylgrove_paypal_webhook_id_sandbox' => 'WH-TEST'] as $name => $value) {
  add_filter("pre_option_$name", function () use ($value) { return $value; });
}

function mg_mock_state($new = null) {
  $f = fopen(MG_MOCK_STATE, 'c+');
  flock($f, LOCK_EX);
  $cur = json_decode(stream_get_contents($f), true) ?: ['seq' => 0, 'orders' => [], 'calls' => []];
  if ($new !== null) { $cur = $new($cur); ftruncate($f, 0); rewind($f); fwrite($f, json_encode($cur)); }
  flock($f, LOCK_UN); fclose($f);
  return $cur;
}
function mg_mock_order($id, $o) {
  $unit = ['custom_id' => $o['custom_id'], 'amount' => ['currency_code' => 'GBP', 'value' => $o['amount']]];
  if ($o['status'] === 'COMPLETED') {
    $unit['payments'] = ['captures' => [['status' => $o['capture_status'] ?? 'COMPLETED', 'amount' => $unit['amount'], 'custom_id' => $o['custom_id']]]];
  }
  return ['id' => $id, 'status' => $o['status'], 'purchase_units' => [$unit]];
}

add_filter('pre_http_request', function ($pre, $args, $url) {
  $p = parse_url($url);
  if (($p['host'] ?? '') !== 'api-m.sandbox.paypal.com') return $pre;
  $path = $p['path'];
  $method = strtoupper($args['method'] ?? 'GET');
  $reply = function ($body, $code = 200) {
    return ['headers' => [], 'body' => json_encode($body), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
  };
  mg_mock_state(function ($s) use ($method, $path) { $s['calls'][] = "$method $path"; return $s; });
  if ($path === '/v1/oauth2/token') return $reply(['access_token' => 'mock']);
  if ($method === 'POST' && $path === '/v1/notifications/verify-webhook-signature') {
    $req = json_decode($args['body'], true);
    mg_mock_state(function ($s) use ($args) { $s['verifies'][] = $args['body']; return $s; });
    $ok = is_array($req) && ($req['transmission_sig'] ?? '') !== 'bad' && ($req['webhook_id'] ?? '') === 'WH-TEST' && isset($req['webhook_event']);
    return $reply(['verification_status' => $ok ? 'SUCCESS' : 'FAILURE']);
  }
  if ($method === 'POST' && $path === '/v2/checkout/orders') {
    $req = json_decode($args['body'], true);
    $rid = $args['headers']['PayPal-Request-Id'] ?? null;
    $id = null;
    mg_mock_state(function ($s) use ($req, $rid, &$id, $args) {
      $s['creates'][] = $args['body'];
      if ($rid && isset($s['reqs'][$rid])) { $id = $s['reqs'][$rid]; return $s; } // same request id: same order
      $id = 'MGORD' . (++$s['seq']);
      if ($rid) $s['reqs'][$rid] = $id;
      $u = $req['purchase_units'][0];
      $s['orders'][$id] = ['status' => 'CREATED', 'custom_id' => $u['custom_id'], 'amount' => $u['amount']['value']];
      return $s;
    });
    return $reply(['id' => $id, 'status' => 'CREATED'], 201);
  }
  if (substr($path, -8) === '/capture') {
    $rid = $args['headers']['PayPal-Request-Id'] ?? '';
    mg_mock_state(function ($s) use ($rid) { $s['captureIds'][] = $rid; return $s; });
  }
  if (preg_match('#^/v2/checkout/orders/([A-Za-z0-9]+)(/capture)?$#', $path, $m)) {
    $id = $m[1];
    $result = null;
    mg_mock_state(function ($s) use ($id, $m, $method, &$result) {
      $o = $s['orders'][$id] ?? null;
      if (!$o) { $result = [['name' => 'RESOURCE_NOT_FOUND'], 404]; return $s; }
      if (!empty($m[2])) {
        if ($o['status'] === 'APPROVED' && !empty($o['decline'])) {
          $result = [['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'INSTRUMENT_DECLINED']]], 422]; return $s;
        }
        if ($o['status'] === 'APPROVED') { $o['status'] = 'COMPLETED'; $s['orders'][$id] = $o; }
        else { $result = [['name' => 'ORDER_NOT_APPROVED_OR_ALREADY_CAPTURED'], 422]; return $s; }
      }
      $result = [mg_mock_order($id, $o), 200];
      return $s;
    });
    return $reply($result[0], $result[1]);
  }
  return $reply(['name' => 'UNMOCKED', 'path' => $path], 404);
}, 10, 3);
