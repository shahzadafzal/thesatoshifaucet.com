<?php
// fake-wos-server.php — pretend Wallet of Satoshi server for testing "Send to my phone". Pays nothing, needs no wallet.
// Local use only; don't upload it. It only runs under PHP's built-in server:
//
//   php -S 127.0.0.1:8097 tools/fake-wos-server.php
//   $WOS_CONNECT_URL = 'http://127.0.0.1:8097/mcp/wos_FAKEFAKEFAKEFAKEFAKE';   // config.local.php, local copy only
//
// By default a request is PENDING, then APPROVED, then PAID over a few checks. To choose how requests end, open
//   http://127.0.0.1:8097/mode?set=paid|declined|expired|failed|wait|badproof|busy|refuse|garbage|off
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }

$file  = sys_get_temp_dir() . '/fake-wos-server.json';
$state = json_decode((string)@file_get_contents($file), true) ?: ['mode' => 'paid', 'requests' => []];
$path  = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');

if ($path === '/mode') {
    $state = ['mode' => (string)($_GET['set'] ?? 'paid'), 'requests' => isset($_GET['keep']) ? $state['requests'] : []];
    file_put_contents($file, json_encode($state));
    exit(json_encode($state));
}

$answer = static function (array $data, bool $isError = false): void {
    exit(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['structuredContent' => $data, 'isError' => $isError]]));
};
if ($path !== '/mcp') { http_response_code(404); exit('{}'); }
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer wos_FAKEFAKEFAKEFAKEFAKE') { http_response_code(401); exit('{}'); }

$mode = $state['mode'];
if ($mode === 'busy')    { http_response_code(429); exit('{}'); }
if ($mode === 'garbage') exit('<html>not json</html>');
if ($mode === 'off')     $answer(['code' => 'UNAVAILABLE', 'message' => 'off'], true);

$call = json_decode((string)file_get_contents('php://input'), true);
$tool = $call['params']['name'] ?? '';
$args = $call['params']['arguments'] ?? [];

if ($tool === 'request_payment') {
    if ($mode === 'refuse') $answer(['code' => 'TOO_MANY_PENDING', 'message' => 'three waiting'], true);
    $id = 'fake-' . bin2hex(random_bytes(6));
    $state['requests'][$id] = ['checks' => 0, 'invoice' => $args['invoice']];
    file_put_contents($file, json_encode($state));
    $answer(['request_id' => $id, 'status' => 'PENDING']);
}
if ($tool === 'check_payment_status') {
    $id = $args['request_id'] ?? '';
    if (!isset($state['requests'][$id])) $answer(['code' => 'INVALID_REQUEST_ID', 'message' => 'unknown'], true);
    $n = ++$state['requests'][$id]['checks'];
    file_put_contents($file, json_encode($state));
    $status = $mode === 'wait' || $n === 1 ? 'PENDING' : ($n === 2 && $mode === 'paid' ? 'APPROVED' : strtoupper($mode === 'badproof' ? 'paid' : $mode));
    $data = ['request_id' => $id, 'status' => $status];
    if ($status === 'PAID') {
        $data['fee_sats'] = 0;
        if ($mode === 'badproof') $data['preimage'] = str_repeat('00', 32);
    }
    $answer($data);
}
$answer(['code' => 'UNKNOWN_TOOL', 'message' => $tool], true);
