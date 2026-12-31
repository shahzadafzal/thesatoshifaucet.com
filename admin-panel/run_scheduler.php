<?php
/**
 * run_scheduler.php
 *
 * Admin-only AJAX endpoint that fires scheduler_process.php via PHP CLI
 * and returns its output as plain text so the admin panel can display it.
 *
 * Access is protected by the same session/password as the admin panel.
 */

// Same admin login as the admin panel (TSF_ADMIN session, see admin-session.php).
if (file_exists(__DIR__ . '/../config.local.php')) require_once __DIR__ . '/../config.local.php';   // for $ADMIN_SESSION_HOURS
require_once __DIR__ . '/admin-session.php';
admin_session_start();
session_write_close();   // done with the session; don't lock the admin panel while the scheduler runs
header('Content-Type: text/plain; charset=utf-8');

// --- Auth guard: must be logged-in admin ---
if (empty($_SESSION['is_admin']) || $_SESSION['is_admin'] !== true) {
    http_response_code(403);
    echo "403 Forbidden – not logged in as admin.";
    exit;
}

// --- Only allow POST to prevent accidental GETs / browser pre-fetches ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo "405 Method Not Allowed – use POST.";
    exit;
}

// --- Load config for PHP CLI path and scheduler path ---
$configFile = __DIR__ . '/../config.local.php';
if (!file_exists($configFile)) {
    http_response_code(500);
    echo "ERROR: config.local.php not found.";
    exit;
}
require_once $configFile;

$phpBin      = $PHP_CLI_PATH ?? 'php';
$scheduler   = $SCHEDULER_FILE ?? (__DIR__ . '/scheduler_process.php');
$batchSize   = max(1, min(50, (int)($_POST['batch'] ?? 5)));

if (!file_exists($scheduler)) {
    http_response_code(500);
    echo "ERROR: scheduler_process.php not found at:\n" . $scheduler;
    exit;
}

// --- Optional: only these claim IDs. Any problem stops here; it never falls back to the next batch. ---
$idsArg = '';
if (isset($_POST['ids'])) {
    if (empty($ADMIN_SCHEDULER_IDS_ENABLED)) {
        http_response_code(400);
        echo 'Nothing was run: running by ID is off ($ADMIN_SCHEDULER_IDS_ENABLED in config.local.php).';
        exit;
    }
    require_once __DIR__ . '/claim-ids.php';
    $parsed = parse_claim_ids((string)$_POST['ids'], 50);
    if ($parsed['error'] !== '') {
        http_response_code(400);
        echo 'Nothing was run. ' . $parsed['error'];
        exit;
    }
    $idsArg = ' --ids=' . implode(',', $parsed['ids']);   // digits and commas only
}

// --- Build and run the command synchronously so we can capture output ---
$cmd = escapeshellarg($phpBin)
     . ' ' . escapeshellarg($scheduler)
     . ($idsArg !== '' ? $idsArg : ' --batch=' . $batchSize)
     . ' 2>&1';   // merge stderr into stdout

echo "=== Scheduler triggered by admin at " . date('Y-m-d H:i:s') . " UTC ===\n";
echo "Command: php scheduler_process.php" . ($idsArg !== '' ? $idsArg : " --batch={$batchSize}") . "\n";
echo str_repeat('-', 60) . "\n";
flush();

// Execute and stream the output back
$output = [];
$exitCode = 0;
exec($cmd, $output, $exitCode);

echo implode("\n", $output);
echo "\n" . str_repeat('-', 60) . "\n";
echo "Exit code: {$exitCode}\n";
echo ($exitCode === 0) ? "✅ Completed successfully.\n" : "⚠️  Completed with errors.\n";
