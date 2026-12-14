<?php
/**
 * Web Push, in plain PHP with openssl and curl: no Composer, no library.
 *
 *   - VAPID (RFC 8292): an ES256 JWT signed with the site's key pair, which lives
 *     in the gitignored config.php as 'vapid_public' / 'vapid_private' (raw P-256
 *     point and scalar, base64url) and 'vapid_subject' (mailto: or https URL).
 *     Made with bin/vapid_keys.php ON THE HOST; changing them later orphans every
 *     subscription, so the tool refuses to replace a pair without --force.
 *   - Payload encryption (RFC 8291, aes128gcm per RFC 8188): ECDH with a fresh
 *     key per message, HKDF, AES-128-GCM, one record. pushEncrypt() takes the
 *     salt and the server key as parameters so bin/check.php can reproduce the
 *     RFC's own worked example byte for byte.
 *
 * Subscriptions are rows in push_subscriptions. Only endpoints on the known push
 * services are accepted (pushEndpointAllowed): the server POSTs to them, so an
 * arbitrary URL would let anyone make this site call any address. A 404 or 410
 * from the push service means the subscription is gone, and its row goes too.
 *
 * Sending happens after the response has gone (pushLater), so saving a GP or
 * publishing a broadcast never waits on a push service.
 */

const PUSH_TOPICS = ['gp' => 'New GP results', 'news' => 'New broadcasts', 'santa' => 'Your Secret Santa present is ready'];
const PUSH_HOSTS = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'];
const PUSH_HOST_SUFFIXES = ['.push.apple.com', '.notify.windows.com', '.push.services.mozilla.com', '.googleapis.com'];

function b64u(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }
function b64uDecode(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

/** True for an https endpoint on one of the push services browsers use. */
function pushEndpointAllowed(string $url): bool {
    $p = parse_url($url);
    if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['port'])) return false;
    $host = strtolower($p['host']);
    if (in_array($host, PUSH_HOSTS, true)) return true;
    foreach (PUSH_HOST_SUFFIXES as $suffix) if (str_ends_with($host, $suffix)) return true;
    return false;
}

// ── Keys ─────────────────────────────────────────────────────────────────

/** A raw uncompressed P-256 point (65 bytes, 0x04…) as a PEM public key. */
function pushPublicPem(string $point): string {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** A raw P-256 private scalar (32 bytes) and its public point as a PEM private key (RFC 5915). */
function pushPrivatePem(string $d, string $point): string {
    $der = hex2bin('30770201010420') . $d . hex2bin('a00a06082a8648ce3d030107a144034200') . $point;
    return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
}

/** A fresh P-256 key pair as ['d' => 32 bytes, 'public' => 65 bytes]. */
function pushNewKeyPair(): array {
    $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $e = openssl_pkey_get_details($k)['ec'];
    $pad = fn($v) => str_pad($v, 32, "\0", STR_PAD_LEFT);
    return ['d' => $pad($e['d']), 'public' => "\x04" . $pad($e['x']) . $pad($e['y'])];
}

/** The site's VAPID keys from config.php, or null when they are not set up. */
function pushVapid(): ?array {
    $c = function_exists('kartfolioConfig') ? kartfolioConfig() : [];
    $pub = b64uDecode((string)($c['vapid_public'] ?? ''));
    $d = b64uDecode((string)($c['vapid_private'] ?? ''));
    $sub = (string)($c['vapid_subject'] ?? '');
    if (strlen($pub) !== 65 || strlen($d) !== 32 || $sub === '') return null;
    return ['public' => $pub, 'd' => $d, 'subject' => $sub];
}

// ── VAPID (RFC 8292) ─────────────────────────────────────────────────────

/** A DER ECDSA signature as the 64-byte r||s a JWT wants. */
function pushDerToRaw(string $der): string {
    $o = 3;   // 0x30 len 0x02
    $rl = ord($der[$o]); $r = substr($der, $o + 1, $rl); $o += 1 + $rl + 1;
    $sl = ord($der[$o]); $s = substr($der, $o + 1, $sl);
    $fix = fn($v) => str_pad(ltrim($v, "\0"), 32, "\0", STR_PAD_LEFT);
    return $fix($r) . $fix($s);
}

/** The Authorization header value for one endpoint: "vapid t=…, k=…". */
function pushVapidHeader(array $v, string $endpoint, ?int $now = null): string {
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'];
    $head = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $claims = b64u(json_encode(['aud' => $aud, 'exp' => ($now ?? time()) + 12 * 3600, 'sub' => $v['subject']]));
    openssl_sign("$head.$claims", $der, pushPrivatePem($v['d'], $v['public']), OPENSSL_ALGO_SHA256);
    return 'vapid t=' . "$head.$claims." . b64u(pushDerToRaw($der)) . ', k=' . b64u($v['public']);
}

// ── Encryption (RFC 8291 / RFC 8188 aes128gcm) ───────────────────────────

/**
 * The encrypted body for one subscription. $uaPublic (65 bytes) and $auth (16)
 * come from the subscription's keys. $salt and $server (['d','public']) are
 * random per message; they are parameters only so the RFC example can be
 * reproduced in a test.
 */
function pushEncrypt(string $payload, string $uaPublic, string $auth, ?string $salt = null, ?array $server = null): string {
    $salt ??= random_bytes(16);
    $server ??= pushNewKeyPair();
    $secret = openssl_pkey_derive(pushPublicPem($uaPublic), pushPrivatePem($server['d'], $server['public']));
    if ($secret === false) throw new RuntimeException('ECDH failed: ' . openssl_error_string());
    $prkKey = hash_hmac('sha256', $secret, $auth, true);
    $ikm = hash_hmac('sha256', "WebPush: info\0" . $uaPublic . $server['public'] . "\x01", $prkKey, true);
    $prk = hash_hmac('sha256', $ikm, $salt, true);
    $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
    $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
    $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    return $salt . pack('N', 4096) . chr(65) . $server['public'] . $cipher . $tag;
}

// ── Subscriptions ────────────────────────────────────────────────────────

function pushTopicsClean(array $topics): string {
    return implode(',', array_values(array_intersect(array_keys(PUSH_TOPICS), array_map('strval', $topics))));
}

/** Add or update a subscription. Returns its id. */
function pushSaveSubscription(PDO $pdo, string $endpoint, string $p256dh, string $auth, ?int $racerId, array $topics): int {
    if (!pushEndpointAllowed($endpoint)) throw new InvalidArgumentException('That is not a push service address.');
    if (strlen(b64uDecode($p256dh)) !== 65 || strlen(b64uDecode($auth)) !== 16) throw new InvalidArgumentException('The subscription keys are not valid.');
    $pdo->prepare("INSERT INTO push_subscriptions (endpoint, p256dh, auth, racer_id, topics) VALUES (?, ?, ?, ?, ?)
                   ON CONFLICT(endpoint) DO UPDATE SET p256dh = excluded.p256dh, auth = excluded.auth, racer_id = excluded.racer_id, topics = excluded.topics, fail_count = 0")
        ->execute([$endpoint, $p256dh, $auth, $racerId, pushTopicsClean($topics)]);
    $st = $pdo->prepare("SELECT id FROM push_subscriptions WHERE endpoint = ?");
    $st->execute([$endpoint]);
    return (int)$st->fetchColumn();
}

function pushRemoveSubscription(PDO $pdo, string $endpoint): void {
    $pdo->prepare("DELETE FROM push_subscriptions WHERE endpoint = ?")->execute([$endpoint]);
}

/** Subscriptions wanting $topic, optionally only those linked to these racers. */
function pushSubscribers(PDO $pdo, string $topic, ?array $racerIds = null): array {
    try {
        $rows = $pdo->query("SELECT * FROM push_subscriptions")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { return []; }
    return array_values(array_filter($rows, function ($r) use ($topic, $racerIds) {
        if (!in_array($topic, explode(',', (string)$r['topics']), true)) return false;
        return $racerIds === null || ($r['racer_id'] !== null && in_array((int)$r['racer_id'], $racerIds, true));
    }));
}

// ── Sending ──────────────────────────────────────────────────────────────

/**
 * Send one message to each subscription, in parallel, 8 seconds at most.
 * $message: ['title', 'body', 'url', 'tag'?], or a callable(row) => that array
 * (null to skip the row) for messages that differ per racer. Returns
 * ['sent' => n, 'gone' => n, 'failed' => n]. Never throws.
 */
function pushSend(PDO $pdo, array $subs, $message): array {
    $out = ['sent' => 0, 'gone' => 0, 'failed' => 0];
    $v = pushVapid();
    if ($v === null || !$subs || !function_exists('curl_multi_init')) return $out;
    $mh = curl_multi_init();
    $handles = [];
    foreach ($subs as $s) {
        try {
            $m = is_callable($message) ? $message($s) : $message;
            if ($m === null || !pushEndpointAllowed((string)$s['endpoint'])) continue;
            $body = pushEncrypt(json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), b64uDecode($s['p256dh']), b64uDecode($s['auth']));
            $ch = curl_init($s['endpoint']);
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400',
                                       'Urgency: normal', 'Authorization: ' . pushVapidHeader($v, $s['endpoint'])],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[] = [$ch, $s];
        } catch (Throwable $e) {
            $out['failed']++;
            error_log('push encrypt: ' . $e->getMessage());
        }
    }
    do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running && $st === CURLM_OK);
    foreach ($handles as [$ch, $s]) {
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($code >= 200 && $code < 300) {
            $out['sent']++;
            $pdo->prepare("UPDATE push_subscriptions SET last_ok = CURRENT_TIMESTAMP, fail_count = 0 WHERE id = ?")->execute([$s['id']]);
        } elseif ($code === 404 || $code === 410) {
            $out['gone']++;
            $pdo->prepare("DELETE FROM push_subscriptions WHERE id = ?")->execute([$s['id']]);
        } else {
            $out['failed']++;
            $pdo->prepare("UPDATE push_subscriptions SET fail_count = fail_count + 1 WHERE id = ?")->execute([$s['id']]);
            error_log('push ' . parse_url((string)$s['endpoint'], PHP_URL_HOST) . ': HTTP ' . $code . ' ' . substr((string)curl_multi_getcontent($ch), 0, 200));
        }
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    return $out;
}

/**
 * Run $fn after the response has been sent, so the person who saved a GP or
 * published a broadcast never waits on a push service. Under PHP-FPM that is
 * fastcgi_finish_request(); elsewhere it simply runs at shutdown.
 */
function pushLater(callable $fn): void {
    register_shutdown_function(function () use ($fn) {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        try { $fn(); } catch (Throwable $e) { error_log('push: ' . $e->getMessage()); }
    });
}

// ── What gets sent ───────────────────────────────────────────────────────

/** The messages for a saved GP: one for the league, a personal line for racers who were in it. */
function pushGpMessages(PDO $pdo, string $gpid): array {
    $st = $pdo->prepare("SELECT x.racer_id, x.gp_points, x.rank, x.cup_name, r.name FROM results x JOIN racers r ON r.id = x.racer_id WHERE x.gpid = ? ORDER BY x.gp_points DESC, x.rank ASC, r.name ASC");
    $st->execute([$gpid]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $cup = (string)($rows[0]['cup_name'] ?? '');
    $title = '🏁 ' . strtoupper($gpid) . ($cup !== '' ? ' · ' . $cup . ' Cup' : '');
    $line = implode(', ', array_map(fn($r) => $r['name'] . ' ' . (int)$r['gp_points'], $rows));
    $place = []; $n = 0; $last = null;
    foreach ($rows as $i => $r) { if ($last === null || (int)$r['gp_points'] !== $last) { $n = $i + 1; $last = (int)$r['gp_points']; } $place[(int)$r['racer_id']] = [$n, (int)$r['gp_points']]; }
    return ['title' => $title, 'body' => $line, 'url' => '/timeline/' . $gpid, 'tag' => 'gp-' . $gpid, 'place' => $place, 'humans' => count($rows), 'winner' => $rows[0]['name']];
}

/** Queue the pushes for a saved GP: the result for everyone who wants it, and any present it sealed. */
function pushAfterGpSaved(PDO $pdo, string $gpid): void {
    if (pushVapid() === null) return;
    pushLater(function () use ($pdo, $gpid) {
        $m = pushGpMessages($pdo, $gpid);
        if (!$m) return;
        pushSend($pdo, pushSubscribers($pdo, 'gp'), function ($s) use ($m) {
            $mine = $s['racer_id'] !== null ? ($m['place'][(int)$s['racer_id']] ?? null) : null;
            $body = $mine
                ? ($mine[0] === 1 ? 'You won it with ' . $mine[1] . '. ' : 'You were ' . ordinalShort($mine[0]) . ' of ' . $m['humans'] . ' with ' . $mine[1] . '. ') . $m['body']
                : $m['body'];
            return ['title' => $m['title'], 'body' => $body, 'url' => $m['url'], 'tag' => $m['tag']];
        });
        // Secret Santa: presents sealed by this GP are ready to open.
        try {
            $season = preg_replace('/gp\d+$/', '', $gpid);
            if (function_exists('santaPresents')) {
                $ready = [];
                foreach (santaPresents($pdo, $season) as $rid => $p) if ($p['sealed_gpid'] === $gpid && empty($p['opened_at'])) $ready[] = (int)$rid;
                if ($ready) pushSend($pdo, pushSubscribers($pdo, 'santa', $ready), [
                    'title' => '🎁 Your Secret Santa present is ready',
                    'body' => 'It was sealed at your first race. Open it with your profile code and it counts.',
                    'url' => '/secret-santa', 'tag' => 'santa-' . $season]);
            }
        } catch (Throwable $e) { error_log('push santa: ' . $e->getMessage()); }
    });
}

/** Queue the push for a broadcast that has just been published for the first time. */
function pushAfterPublish(PDO $pdo, int $recapId): void {
    if (pushVapid() === null) return;
    $st = $pdo->prepare("UPDATE recap_archive SET pushed_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'published' AND pushed_at IS NULL");
    $st->execute([$recapId]);
    if ($st->rowCount() !== 1) return;   // already announced once, or not published
    pushLater(function () use ($pdo, $recapId) {
        $st = $pdo->prepare("SELECT * FROM recap_archive WHERE id = ?");
        $st->execute([$recapId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return;
        require_once __DIR__ . '/programs.php';
        $prog = getProgramInfo((string)($r['program_key'] ?? 'core_team'));
        $title = '📰 ' . trim((string)($prog['label'] ?? 'New broadcast'));
        $head = trim((string)($r['headline'] ?? ''));
        pushSend($pdo, pushSubscribers($pdo, 'news'), ['title' => $title, 'body' => $head !== '' ? $head : 'A new broadcast is out.', 'url' => '/view-recap/' . $recapId, 'tag' => 'news-' . $recapId]);
    });
}

/** 1st, 2nd, 3rd, 4th… without needing mk_data.php. */
function ordinalShort(int $n): string {
    $s = ($n % 100 >= 11 && $n % 100 <= 13) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');
    return $n . $s;
}
