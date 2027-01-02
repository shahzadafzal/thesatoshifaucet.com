<?php
// wos-pay.php — JSON actions behind the "Send to my phone" button (see wos-pay-lib.php).
// POST action=send|check, id=<claim id>, csrf=<token from the payout page>. Needs the admin login.

ini_set('display_errors', '0');
require __DIR__ . '/../helper.php';
require __DIR__ . '/../config.local.php';
require_once __DIR__ . '/../faucet-balance-lib.php';
require_once __DIR__ . '/admin-session.php';
require_once __DIR__ . '/wos-pay-lib.php';

function wos_reply(int $http, array $data): void {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

if (!wos_pay_enabled()) wos_reply(404, ['state' => 'error', 'message' => 'Not found.']);

admin_session_start();
$isAdmin = ($_SESSION['is_admin'] ?? false) === true;
$csrf    = (string)($_SESSION['wos_csrf'] ?? '');
session_write_close();   // don't make other admin pages wait while we talk to the wallet server

if (!$isAdmin) wos_reply(403, ['state' => 'error', 'message' => 'You are logged out. Reload the page and log in.']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wos_reply(405, ['state' => 'error', 'message' => 'POST only.']);
if ($csrf === '' || !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
    wos_reply(403, ['state' => 'error', 'message' => 'This page is out of date. Reload it and try again.']);
}

$action = (string)($_POST['action'] ?? '');
$id     = (int)($_POST['id'] ?? 0);
if ($id <= 0 || !in_array($action, ['send', 'check'], true)) wos_reply(400, ['state' => 'error', 'message' => 'Bad request.']);

// Metadata only: never the invoice, the wallet or the connection link.
$log = static function (string $result) use ($action, $id): void {
    @file_put_contents(__DIR__ . '/scheduler.log', '[' . date('Y-m-d H:i:s') . "] Send to phone: {$action} id={$id}; {$result}\n", FILE_APPEND | LOCK_EX);
};

try {
    $pdo = new PDO("mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4", $DB_USER, $DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $result = $action === 'send' ? wos_send_claim($pdo, $id) : wos_check_claim($pdo, $id);
    if ($action === 'send' || $result['state'] !== 'waiting') $log($result['state']);
    wos_reply(200, $result);
} catch (WosPayError $e) {
    $log('error: ' . $e->getMessage());
    wos_reply(200, ['state' => 'error', 'message' => $e->getMessage(), 'retry' => $e->retry]);
} catch (Throwable $e) {
    $log('error: ' . get_class($e) . ' ' . $e->getCode());
    $noTable = $e instanceof PDOException && $e->getCode() === '42S02';
    wos_reply(500, ['state' => 'error', 'message' => $noTable
        ? 'Database table missing: run add-wos-pay-requests.sql first.'
        : 'Something went wrong on the server. Check your wallet history before paying this claim again.']);
}
