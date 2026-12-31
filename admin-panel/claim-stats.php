<?php
// claim-stats.php
//
// Read-only admin page: how many claims were paid, and how many sats, per wallet, IP or domain.
// - Uses the admin panel's login (log in there first). It never changes any data.
// - Off unless $ADMIN_STATS_ENABLED = true in config.local.php.
// - Counts PAID claims by the time they were marked paid (updated_at), like the "Paid last 24h" box.
// - Days start and end at midnight in the admin's own time zone (sent by the browser as tz=...).

if (!file_exists(__DIR__ . '/../config.local.php')) {
    http_response_code(500);
    exit('Server config missing.');
}
require_once __DIR__ . '/../config.local.php';
require_once __DIR__ . '/admin-session.php';
admin_session_start();

// No link to the admin page here: this message is visible to anyone who finds this address.
if (empty($_SESSION['is_admin']) || $_SESSION['is_admin'] !== true) {
    http_response_code(403);
    exit('Please log in to the admin panel first, then reload this page.');
}
if (empty($ADMIN_STATS_ENABLED)) {
    http_response_code(404);
    exit('The stats page is off. Set $ADMIN_STATS_ENABLED = true; in config.local.php to use it.');
}

require_once __DIR__ . '/../local-time.php';    // db_use_utc(), utc_time()
require_once __DIR__ . '/../lnurl-guard.php';   // lg_lnurl_key()

function h($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function get_str(string $name): string {
    return is_string($_GET[$name] ?? null) ? trim($_GET[$name]) : '';
}

// --- Filters ---
const RANGES = [
    'today' => 'Today', 'yesterday' => 'Yesterday', '7d' => 'Last 7 days',
    '30d' => 'Last 30 days', '365d' => 'Last year', 'all' => 'All time',
];
const GROUPS = ['wallet' => 'Wallet', 'ip' => 'IP', 'domain' => 'Domain'];

$by   = array_key_exists(get_str('by'), GROUPS) ? get_str('by') : 'wallet';
$sort = in_array(get_str('sort'), ['sats', 'claims', 'last'], true) ? get_str('sort') : 'sats';
$show = max(1, min(1000, (int)(get_str('show') ?: 100)));

$tzName = get_str('tz');
try {
    $tz = new DateTimeZone($tzName !== '' ? $tzName : 'UTC');
} catch (Throwable $e) {
    $tz = new DateTimeZone('UTC');
}

// First and last day (both included), as dates in the admin's time zone; null = no limit.
$parseDay = function (string $v) use ($tz): ?DateTimeImmutable {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, $tz);
    return $d && $d->format('Y-m-d') === $v ? $d : null;
};
$today   = new DateTimeImmutable('today', $tz);
$fromDay = $parseDay(get_str('from'));
$toDay   = $parseDay(get_str('to'));
if ($fromDay || $toDay) {
    $range = 'custom';
    if ($fromDay && $toDay && $fromDay > $toDay) [$fromDay, $toDay] = [$toDay, $fromDay];
} else {
    $range = array_key_exists(get_str('range'), RANGES) ? get_str('range') : 'today';
    [$fromDay, $toDay] = [
        'today'     => [$today, $today],
        'yesterday' => [$today->modify('-1 day'), $today->modify('-1 day')],
        '7d'        => [$today->modify('-6 days'), $today],
        '30d'       => [$today->modify('-29 days'), $today],
        '365d'      => [$today->modify('-364 days'), $today],
        'all'       => [null, null],
    ][$range];
}

// --- Read the paid claims, already summed per LNURL + IP ---
$where = ["status = 'paid'"];
$params = [];
$utc = new DateTimeZone('UTC');
if ($fromDay) {
    $where[] = 'updated_at >= ?';
    $params[] = $fromDay->setTimezone($utc)->format('Y-m-d H:i:s');
}
if ($toDay) {
    $where[] = 'updated_at < ?';
    $params[] = $toDay->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
}
try {
    $pdo = new PDO("mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4", $DB_USER, $DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    db_use_utc($pdo);
    $stmt = $pdo->prepare(
        'SELECT invoice, ip_address, receiver_domain, COUNT(*) AS claims, SUM(sats_sent) AS sats, MAX(updated_at) AS last_paid
         FROM faucet_claims WHERE ' . implode(' AND ', $where) . '
         GROUP BY invoice, ip_address, receiver_domain'
    );
    $stmt->execute($params);
} catch (Throwable $e) {
    http_response_code(500);
    exit('Could not read the claims.');
}

// --- Group in PHP: the wallet is decoded from the LNURL (same key as the claim limits), because older
//     claims have no stored wallet name and one wallet can have several LNURL spellings. ---
$groups = [];
$totClaims = 0;
$totSats = 0;
$seen = ['wallet' => [], 'ip' => [], 'domain' => []];
foreach ($stmt as $r) {
    $wallet = lg_lnurl_key($r['invoice']) ?? '';
    $names = [
        'wallet' => $wallet,
        'ip'     => (string)$r['ip_address'],
        'domain' => $wallet !== '' ? explode('/', $wallet, 2)[0] : strtolower((string)$r['receiver_domain']),
    ];
    $g = &$groups['k' . $names[$by]];   // 'k' keeps PHP from turning a numeric name into an int key
    $g = $g ?? ['name' => $names[$by], 'claims' => 0, 'sats' => 0, 'last' => '', 'wallet' => [], 'ip' => []];
    $g['claims'] += (int)$r['claims'];
    $g['sats']   += (int)$r['sats'];
    $g['last']    = max($g['last'], $r['last_paid']);
    foreach (['wallet', 'ip'] as $k) {
        if ($names[$k] !== '') $g[$k][$names[$k]] = true;
    }
    unset($g);
    foreach ($names as $k => $v) {
        if ($v !== '') $seen[$k][$v] = true;
    }
    $totClaims += (int)$r['claims'];
    $totSats   += (int)$r['sats'];
}
$groups = array_values($groups);
usort($groups, fn($a, $b) => [$b[$sort], $b['sats'], $b['claims'], $a['name']] <=> [$a[$sort], $a['sats'], $a['claims'], $b['name']]);
$groupCount = count($groups);
$groups = array_slice($groups, 0, $show);

// Link to this page with some filters changed.
$url = function (array $change) use ($by, $sort, $show, $range, $fromDay, $toDay, $tz): string {
    $q = ['by' => $by, 'sort' => $sort, 'show' => $show, 'tz' => $tz->getName()];
    if ($range === 'custom' && !isset($change['range'])) {
        $q['from'] = $fromDay ? $fromDay->format('Y-m-d') : '';
        $q['to']   = $toDay ? $toDay->format('Y-m-d') : '';
    } else {
        $q['range'] = $range;
    }
    return '?' . http_build_query(array_merge($q, $change));
};

// "walletofsatoshi.com/.well-known/lnurlp/alice" reads better as "alice@walletofsatoshi.com".
$walletLabel = function (string $key): string {
    return preg_match('~^([^/]+)/\.well-known/lnurlp/([^/]+)$~', $key, $m) ? rawurldecode($m[2]) . '@' . $m[1] : $key;
};

$rangeText = !$fromDay && !$toDay ? 'all time'
    : ($fromDay && $toDay && $fromDay == $toDay ? $fromDay->format('j M Y')
    : ($fromDay ? $fromDay->format('j M Y') : 'the start') . ' to ' . ($toDay ? $toDay->format('j M Y') : 'now'));
$sortHead = fn(string $key, string $label) =>
    '<a href="' . h($url(['sort' => $key])) . '"' . ($sort === $key ? ' aria-current="true"' : '') . '>' . $label . ($sort === $key ? ' &#9660;' : '') . '</a>';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <title>Faucet Admin – Paid stats</title>
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <?php if ($tzName === ''): ?>
  <script>
    // First visit: reload once with this browser's time zone, so "today" means the admin's own day.
    (function () {
      var q = new URLSearchParams(location.search);
      q.set('tz', Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC');
      location.replace(location.pathname + '?' + q);
    })();
  </script>
  <?php endif; ?>
  <style>
    :root {
      --accent: #c9302c;
      --border-color: #ddd;
      --font-main: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
    }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: var(--font-main); background: #f5f5f5; color: #222; line-height: 1.5; }
    .page { max-width: 1100px; margin: 0 auto; padding: 20px 16px 32px; }
    header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
    h1 { font-size: 1.6rem; margin: 0; }
    .subtitle { font-size: 0.9rem; color: #666; }
    .stat-bar { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 12px; }
    .stat-card, .panel { background: #fff; border: 1px solid var(--border-color); border-radius: 6px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); }
    .stat-card { padding: 8px 14px; font-size: 0.85rem; }
    .stat-card strong { color: #1a7f37; }
    .panel { padding: 10px; overflow-x: auto; }
    .filter-row { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin: 0 0 10px; font-size: 0.8rem; }
    .filter-row-title { font-weight: 600; min-width: 48px; }
    .filter-row label { display: inline-flex; align-items: center; gap: 5px; color: #555; }
    .filter-row input { padding: 2px 4px; border-radius: 4px; border: 1px solid #ccc; font-size: 0.8rem; }
    .filter-count { width: 65px; }
    .filter-button, .filter-clear-btn { padding: 4px 10px; font-size: 0.82rem; border-radius: 4px; cursor: pointer; line-height: 1.5; }
    .filter-button { border: 1px solid var(--accent); background: var(--accent); color: #fff; }
    .filter-button:hover { background: #a72824; }
    .filter-clear-btn { border: 1px solid #6a737d; color: inherit; text-decoration: none; white-space: nowrap; }
    .filter-clear-btn:hover, .filter-clear-btn[aria-current] { background: #6a737d; color: #fff; }
    table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
    th, td { border: 1px solid var(--border-color); padding: 6px 8px; vertical-align: top; text-align: left; }
    th { background: #f4f4f4; white-space: nowrap; }
    th a { color: inherit; }
    tr:nth-child(even) td { background: #fcfcfc; }
    .num { text-align: right; font-variant-numeric: tabular-nums; }
    time { white-space: nowrap; }
    .name { word-break: break-all; min-width: 150px; }
    .note { color: #777; font-size: 0.75rem; margin-top: 8px; }
  </style>
</head>
<body>
  <div class="page">
    <header>
      <div>
        <h1>Paid stats</h1>
        <div class="subtitle">Paid claims per <?php echo h($by === 'ip' ? 'IP' : $by); ?>, <?php echo h($rangeText); ?>.</div>
      </div>
      <a href="admin-7f39c2b5s.php" class="filter-clear-btn">&larr; Transactions</a>
    </header>

    <div class="stat-bar">
      <div class="stat-card">Paid: <strong><?php echo number_format($totSats); ?> sats</strong> across <?php echo number_format($totClaims); ?> claims</div>
      <div class="stat-card">Wallets: <strong><?php echo number_format(count($seen['wallet'])); ?></strong></div>
      <div class="stat-card">IPs: <strong><?php echo number_format(count($seen['ip'])); ?></strong></div>
      <div class="stat-card">Domains: <strong><?php echo number_format(count($seen['domain'])); ?></strong></div>
    </div>

    <div class="panel">
      <div class="filter-row">
        <span class="filter-row-title">Group</span>
        <?php foreach (GROUPS as $key => $label): ?>
          <a class="filter-clear-btn" href="<?php echo h($url(['by' => $key])); ?>" <?php if ($by === $key) echo 'aria-current="true"'; ?>><?php echo $label; ?></a>
        <?php endforeach; ?>
      </div>
      <div class="filter-row">
        <span class="filter-row-title">Period</span>
        <?php foreach (RANGES as $key => $label): ?>
          <a class="filter-clear-btn" href="<?php echo h($url(['range' => $key])); ?>" <?php if ($range === $key) echo 'aria-current="true"'; ?>><?php echo $label; ?></a>
        <?php endforeach; ?>
      </div>
      <form method="get" class="filter-row">
        <span class="filter-row-title">Dates</span>
        <input type="hidden" name="by" value="<?php echo h($by); ?>" />
        <input type="hidden" name="sort" value="<?php echo h($sort); ?>" />
        <input type="hidden" name="tz" value="<?php echo h($tz->getName()); ?>" />
        <label>From <input type="date" name="from" value="<?php echo $fromDay ? $fromDay->format('Y-m-d') : ''; ?>" /></label>
        <label>To <input type="date" name="to" value="<?php echo $toDay ? $toDay->format('Y-m-d') : ''; ?>" /></label>
        <label>Show <input type="number" name="show" class="filter-count" min="1" max="1000" value="<?php echo $show; ?>" /></label>
        <?php if ($range === 'all'): ?><input type="hidden" name="range" value="all" /><?php endif; ?>
        <button type="submit" class="filter-button">Apply</button>
      </form>

      <table>
        <thead>
          <tr>
            <th class="num">#</th>
            <th><?php echo GROUPS[$by]; ?></th>
            <th class="num"><?php echo $sortHead('claims', 'Paid claims'); ?></th>
            <th class="num"><?php echo $sortHead('sats', 'Sats paid'); ?></th>
            <?php if ($by !== 'wallet'): ?><th class="num">Wallets</th><?php endif; ?>
            <?php if ($by !== 'ip'): ?><th class="num">IPs</th><?php endif; ?>
            <th><?php echo $sortHead('last', 'Last paid'); ?></th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$groups): ?>
            <tr><td colspan="7">No claims were paid in this period.</td></tr>
          <?php endif; ?>
          <?php foreach ($groups as $i => $g): ?>
            <tr>
              <td class="num"><?php echo $i + 1; ?></td>
              <td class="name" title="<?php echo h($g['name']); ?>"><?php echo $g['name'] === '' ? 'Unknown (not an LNURL)' : h($by === 'wallet' ? $walletLabel($g['name']) : $g['name']); ?></td>
              <td class="num"><?php echo number_format($g['claims']); ?></td>
              <td class="num"><?php echo number_format($g['sats']); ?></td>
              <?php if ($by !== 'wallet'): ?><td class="num"><?php echo number_format(count($g['wallet'])); ?></td><?php endif; ?>
              <?php if ($by !== 'ip'): ?><td class="num"><?php echo number_format(count($g['ip'])); ?></td><?php endif; ?>
              <td><?php echo utc_time($g['last']); ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <div class="note">
        <?php if ($groupCount > count($groups)) echo 'Showing the first ' . count($groups) . ' of ' . number_format($groupCount) . '; raise "Show" to see more. '; ?>
        Paid claims only, by the date they were marked paid (editing a paid claim later moves its date). Days are in <?php echo h($tz->getName()); ?> time.
      </div>
    </div>
  </div>
  <script src="../assets/localtime.js?v=202611131200"></script>
</body>
</html>
