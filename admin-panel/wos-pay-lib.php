<?php
// wos-pay-lib.php — "Send to my phone": asks the admin's Wallet of Satoshi app to pay a claim's invoice.
//
// The server can only ASK. The key that spends stays on the phone, and every payment is approved there by hand.
// Protocol (https://github.com/Wallet-of-Satoshi/wos-skills): JSON-RPC over HTTPS with the tools request_payment and
// check_payment_status. Used by wos-pay.php (actions) and the buttons on admin-7f39c2b5s.php and
// manual-payments/manual-payout.php.
//
// Settings in config.local.php:
//   $WOS_PAY_ENABLED = true;    // false or missing = no button, nothing is sent
//   $WOS_CONNECT_URL = '...';   // the app's connection link, ONLY the part before the '#'

const WOS_HOST          = 'bot.walletofsatoshi.com';
const WOS_MIN_SECONDS_LEFT = 60;   // don't send an invoice that is about to expire

// A problem the admin should read. $retry = true means checking again later may work.
class WosPayError extends RuntimeException {
    public bool $retry;
    public function __construct(string $message, bool $retry = false) {
        parent::__construct($message);
        $this->retry = $retry;
    }
}

function wos_pay_enabled(): bool {
    return !empty($GLOBALS['WOS_PAY_ENABLED']);
}

// The page's token for wos-pay.php. Call while the admin session is open.
function wos_csrf(): string {
    if (empty($_SESSION['wos_csrf'])) $_SESSION['wos_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['wos_csrf'];
}

// Splits the connection link into endpoint + token. Messages never contain the link itself.
function wos_connection(): array {
    $link = trim((string)($GLOBALS['WOS_CONNECT_URL'] ?? ''));
    if (strpos($link, '#') !== false) {
        throw new WosPayError('In config.local.php, remove the "#" and everything after it from $WOS_CONNECT_URL. That part can read your wallet and must not be on the server.');
    }
    $u = parse_url($link);
    $host   = strtolower((string)($u['host'] ?? ''));
    $scheme = (string)($u['scheme'] ?? '');
    $isFake = $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true);   // tools/fake-wos-server.php
    $isReal = $scheme === 'https' && $host === WOS_HOST && !isset($u['port']);
    if ((!$isFake && !$isReal) || !preg_match('#^(/.+)/(wos_[A-Za-z0-9]{20,100})/?$#', (string)($u['path'] ?? ''), $m)) {
        throw new WosPayError('Send to my phone is not set up yet: put the connection link from your Wallet of Satoshi app in $WOS_CONNECT_URL in config.local.php.');
    }
    // The token goes in a header, not the address, so it stays out of request logs.
    return ['endpoint' => "{$scheme}://{$host}" . (isset($u['port']) ? ":{$u['port']}" : '') . $m[1], 'token' => $m[2]];
}

function wos_call(string $tool, array $args): array {
    $c  = wos_connection();
    $ch = curl_init($c['endpoint']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params'  => ['name' => $tool, 'arguments' => $args],
        ]),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
            'Authorization: Bearer ' . $c['token'],
        ],
    ]);
    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) throw new WosPayError('Could not reach Wallet of Satoshi. Try again shortly.', true);
    if ($http === 401)   throw new WosPayError('Wallet of Satoshi refused the connection. Create a new one in the app and update $WOS_CONNECT_URL.');
    if ($http === 429)   throw new WosPayError('Too many requests to Wallet of Satoshi. Wait a minute, then try again.', true);

    $json   = json_decode($body, true);
    $result = is_array($json) ? ($json['result'] ?? null) : null;
    if ($http !== 200 || !is_array($result) || isset($json['error'])) {
        throw new WosPayError("Wallet of Satoshi gave an unexpected answer (HTTP {$http}). Try again shortly.", true);
    }
    $data = is_array($result['structuredContent'] ?? null) ? $result['structuredContent'] : [];
    if (!empty($result['isError'])) {
        $code  = (string)($data['code'] ?? 'REFUSED');
        $known = [
            'TOO_MANY_PENDING'         => 'Three requests are already waiting on your phone. Answer one, then send this again.',
            'TOO_MANY_ATTEMPTS'        => 'This invoice was already sent three times. Pay it with the QR code, or get a new invoice.',
            'INVOICE_EXPIRED'          => 'This invoice has expired. Set the claim to Pending and run the scheduler for a new one.',
            'INVOICE_EXPIRES_TOO_SOON' => 'This invoice is about to expire. Set the claim to Pending and run the scheduler for a new one.',
            'NOT_CONNECTED'            => 'The connection was removed in the app. Create a new one and update $WOS_CONNECT_URL.',
            'UNAVAILABLE'              => 'Wallet of Satoshi has payment requests switched off right now. Use the QR code.',
        ];
        throw new WosPayError(
            $known[$code] ?? 'Wallet of Satoshi refused: ' . mb_substr((string)($data['message'] ?? $code), 0, 200),
            in_array($code, ['SLOW_DOWN', 'TRY_AGAIN', 'SERVER_ERROR', 'TOO_MANY_PENDING'], true)
        );
    }
    return $data;
}

// Payment hash and expiry time from a BOLT11 invoice (helper.php's decoder only reads the amount).
function wos_invoice_details(string $bolt11): array {
    $s    = strtolower(trim($bolt11));
    $data = substr($s, (int)strrpos($s, '1') + 1);
    $vals = [];
    foreach (str_split($data) as $ch) {
        $v = strpos('qpzry9x8gf2tvdw0s3jn54khce6mua7l', $ch);
        if ($v === false) throw new WosPayError('This invoice is not readable.');
        $vals[] = $v;
    }
    $number = static fn(array $w): int => array_reduce($w, static fn($n, $v) => $n * 32 + $v, 0);
    $end    = count($vals) - 6 - 104;   // checksum and signature
    if ($end < 7) throw new WosPayError('This invoice is not readable.');

    $time = $number(array_slice($vals, 0, 7));
    $hash = '';
    $ttl  = 3600;   // BOLT11 default
    for ($i = 7; $i + 3 <= $end; $i += 3 + $len) {
        $len   = $vals[$i + 1] * 32 + $vals[$i + 2];
        if ($i + 3 + $len > $end) break;
        $field = array_slice($vals, $i + 3, $len);
        if ($vals[$i] === 1 && $len === 52 && $hash === '') {
            $bits = '';
            foreach ($field as $v) $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
            foreach (str_split(substr($bits, 0, 256), 8) as $byte) $hash .= str_pad(dechex(bindec($byte)), 2, '0', STR_PAD_LEFT);
        } elseif ($vals[$i] === 6 && $len <= 10) {
            $ttl = $number($field);
        }
    }
    if ($hash === '') throw new WosPayError('This invoice is not readable.');
    return ['payment_hash' => $hash, 'expires_at' => $time + $ttl];
}

// The newest request for a claim that hasn't ended yet, or null.
function wos_open_request(PDO $pdo, int $claimId): ?array {
    $stmt = $pdo->prepare("SELECT * FROM wos_pay_requests WHERE claim_id = ? AND status IN ('PENDING','APPROVED') ORDER BY id DESC LIMIT 1");
    $stmt->execute([$claimId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Claim ids (from the given list) whose request is still open, so the page can carry on checking after a reload.
function wos_open_claim_ids(PDO $pdo, array $claimIds): array {
    if (!$claimIds) return [];
    $marks = implode(',', array_fill(0, count($claimIds), '?'));
    $stmt  = $pdo->prepare("SELECT DISTINCT claim_id FROM wos_pay_requests WHERE status IN ('PENDING','APPROVED') AND claim_id IN ({$marks})");
    $stmt->execute(array_map('intval', $claimIds));
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

// Ask the phone to pay this claim. Returns ['state' => ..., 'message' => ...].
function wos_send_claim(PDO $pdo, int $claimId): array {
    if (wos_open_request($pdo, $claimId)) return wos_check_claim($pdo, $claimId);   // already on the phone

    $stmt = $pdo->prepare("SELECT pay_bolt11, sats_requested FROM faucet_claims WHERE id = ? AND status = 'processing' AND admin_status = 'ready_to_pay'");
    $stmt->execute([$claimId]);
    $claim = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$claim || empty($claim['pay_bolt11'])) throw new WosPayError('This claim is not ready to pay any more. Reload the page.');

    // The app shows only the amount and the invoice, so check here that they belong to this claim.
    $bolt11 = trim($claim['pay_bolt11']);
    try {
        $amount = decodeBolt11Invoice($bolt11);
    } catch (Throwable $e) {
        throw new WosPayError('This invoice is not readable.');
    }
    if ($amount['network'] !== 'bc' || $amount['amount_msat'] !== (int)$claim['sats_requested'] * 1000) {
        throw new WosPayError('Not sent: the invoice amount does not match this claim. Do not pay it before checking why.');
    }
    $details = wos_invoice_details($bolt11);
    if ($details['expires_at'] < time() + WOS_MIN_SECONDS_LEFT) {
        throw new WosPayError('This invoice has expired. Set the claim to Pending and run the scheduler for a new one.');
    }

    $answer    = wos_call('request_payment', ['invoice' => $bolt11]);
    $requestId = (string)($answer['request_id'] ?? '');
    if ($requestId === '' || strlen($requestId) > 190) {
        throw new WosPayError('Wallet of Satoshi did not return a request number. If your phone shows the payment, approve it and mark the claim paid by hand.');
    }
    // The same invoice may get its earlier request back, so update instead of failing on the unique key.
    $pdo->prepare("INSERT INTO wos_pay_requests (claim_id, request_id, payment_hash) VALUES (?, ?, ?)
                   ON DUPLICATE KEY UPDATE status = 'PENDING'")
        ->execute([$claimId, $requestId, $details['payment_hash']]);
    return wos_apply_answer($pdo, wos_open_request($pdo, $claimId), $answer);
}

// Ask how this claim's open request ended, and mark the claim paid if it was.
function wos_check_claim(PDO $pdo, int $claimId): array {
    $request = wos_open_request($pdo, $claimId);
    if (!$request) {
        $stmt = $pdo->prepare("SELECT status FROM faucet_claims WHERE id = ?");
        $stmt->execute([$claimId]);
        return $stmt->fetchColumn() === 'paid'
            ? ['state' => 'paid', 'message' => 'Paid.']
            : ['state' => 'ended', 'message' => 'No request is waiting for this claim.'];
    }
    return wos_apply_answer($pdo, $request, wos_call('check_payment_status', ['request_id' => $request['request_id']]));
}

function wos_apply_answer(PDO $pdo, array $request, array $answer): array {
    $status = (string)($answer['status'] ?? '');
    $save   = static function (string $s, ?int $fee = null) use ($pdo, $request): void {
        $pdo->prepare("UPDATE wos_pay_requests SET status = ?, fee_sats = ? WHERE id = ?")->execute([$s, $fee, $request['id']]);
    };

    if ($status === 'PAID') {
        // The preimage proves that exactly this invoice was paid. Payments between Spark wallets have none.
        $preimage = strtolower((string)($answer['preimage'] ?? ''));
        if (preg_match('/^[0-9a-f]{64}$/', $preimage) && !hash_equals($request['payment_hash'], hash('sha256', hex2bin($preimage)))) {
            throw new WosPayError('The payment proof does not match this claim\'s invoice, so it was not marked paid. Check your wallet history.');
        }
        $fee = isset($answer['fee_sats']) ? max(0, (int)$answer['fee_sats']) : null;

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT status FROM faucet_claims WHERE id = ? FOR UPDATE");
            $stmt->execute([$request['claim_id']]);
            $before = (string)$stmt->fetchColumn();
            // The sats have left the wallet, so the claim is paid even if its status was changed in the meantime.
            if ($before !== 'paid') {
                $pdo->prepare("UPDATE faucet_claims SET status = 'paid', admin_status = 'paid', sats_sent = sats_requested, tx_reference = ?, reason = NULL WHERE id = ?")
                    ->execute([$request['payment_hash'], $request['claim_id']]);
            }
            $save('PAID', $fee);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        faucet_recalc_balance($pdo);
        return ['state' => 'paid', 'message' => 'Paid' . ($fee !== null ? " (fee {$fee} sats)" : '') . '. Claim updated.'
            . (in_array($before, ['processing', 'paid'], true) ? '' : " Note: it was '{$before}' before.")];
    }

    $ended = [
        'DECLINED' => 'Declined on your phone. Nothing was paid.',
        'EXPIRED'  => 'Not answered within 5 minutes. Nothing was paid; you can send it again.',
        'FAILED'   => 'Your wallet could not make this payment. The claim is still ready to pay.',
    ];
    if (isset($ended[$status])) {
        $save($status);
        return ['state' => 'ended', 'message' => $ended[$status]];
    }
    if ($status === 'APPROVED') {
        $save('APPROVED');
        return ['state' => 'waiting', 'message' => 'Approved, paying now…'];
    }
    return ['state' => 'waiting', 'message' => 'Sent. Approve it on your phone…'];
}
