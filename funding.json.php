<?php
// funding.json.php
// Public figures for the "Support received" card on support.html, read from the faucet_funding ledger
// (see add-faucet-funding.sql). Only rows with kind = 'donation' count as support; the first load,
// top-ups and adjustments are the owner's own money and are left out.
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$configFile = __DIR__ . '/config.local.php';
if (!file_exists($configFile)) {
    echo json_encode(['ok' => false]); exit;
}
require $configFile;
require_once __DIR__ . '/faucet-balance-lib.php';

try {
    $dsn = "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4";
    $pdo = new PDO($dsn, $DB_USER, $DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    if (!faucet_funding_ready($pdo)) {
        echo json_encode(['ok' => false]); exit;
    }

    $tot = $pdo->query("SELECT COALESCE(SUM(amount_sats), 0) AS total, COUNT(*) AS cnt
                        FROM faucet_funding WHERE kind = 'donation'")->fetch();

    $rows = $pdo->query("SELECT amount_sats, note, created_at
                         FROM faucet_funding WHERE kind = 'donation'
                         ORDER BY created_at DESC, id DESC LIMIT 20")->fetchAll();

    $latest = array_map(function ($r) {
        return [
            'amount_sats' => (int)$r['amount_sats'],
            'note'        => (string)($r['note'] ?? ''),
            'created_at'  => $r['created_at'],
        ];
    }, $rows);

    echo json_encode([
        'ok'              => true,
        'total_donations' => (int)$tot['total'],
        'donation_count'  => (int)$tot['cnt'],
        'latest'          => $latest,
    ]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false]);
}
