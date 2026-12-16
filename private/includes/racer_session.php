<?php
/**
 * OMRacer: a racer logs in once with their profile code, and every page that
 * would ask for it (Secret Santa, the OMK Exchange, editing the profile, the
 * soul shop, notifications) knows who they are.
 *
 *   - A plain login lasts for the browser session and ends after
 *     OMRACER_IDLE_SECONDS without use, so a shared device (the Gameslab
 *     tablet) does not stay logged in for the next person.
 *   - "Remember me on this phone" adds a cookie good for OMRACER_REMEMBER_DAYS.
 *     It holds a random token; only its SHA-256 is stored (racer_logins), so a
 *     copy of the database cannot log anyone in.
 *   - "Log out everywhere" bumps racers.session_gen and deletes the racer's
 *     remembered logins, so every session and cookie stops working at once.
 *     Issuing a new profile code does the same (profileCodeIssue).
 *
 * The profile code itself is never stored or carried in readable form; this
 * only remembers that it was entered.
 */
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/profile_codes.php';

const OMRACER_IDLE_SECONDS = 2 * 3600;
const OMRACER_REMEMBER_DAYS = 30;
const OMRACER_COOKIE = 'omracer';

function omracerCookieSecure(): bool {
    require_once __DIR__ . '/http_headers.php';
    $host = strtolower(strtok((string)($_SERVER['HTTP_HOST'] ?? ''), ':'));
    return kartfolioRequestIsHttps() || !(PHP_SAPI === 'cli-server' || in_array($host, ['localhost', '127.0.0.1', '::1'], true));
}

function omracerSetCookie(string $value, int $expires): void {
    if (headers_sent()) return;
    setcookie(OMRACER_COOKIE, $value, ['expires' => $expires, 'path' => '/', 'secure' => omracerCookieSecure(), 'httponly' => true, 'samesite' => 'Lax']);
}

function omracerGen(PDO $pdo, int $racerId): ?int {
    $st = $pdo->prepare("SELECT COALESCE(session_gen, 0) FROM racers WHERE id = ? AND COALESCE(is_retired, 0) = 0");
    $st->execute([$racerId]);
    $g = $st->fetchColumn();
    return $g === false ? null : (int)$g;
}

/**
 * The logged-in racer, ['id', 'name', 'remembered'], or null. Checks the
 * session (generation, idle time) and, when there is none, a remember-me
 * cookie. Once per request; never throws.
 */
function omracerCurrent(PDO $pdo): ?array {
    static $done = false, $me = null;
    if ($done) return $me;
    $done = true;
    try {
        if (session_status() === PHP_SESSION_NONE) {
            if (headers_sent()) return null;
            kartfolioSessionStart();
        }
        $now = time();
        $s = $_SESSION['omracer'] ?? null;
        if (is_array($s)) {
            $gen = omracerGen($pdo, (int)$s['id']);
            $stale = !$s['remembered'] && ($now - (int)$s['last']) > OMRACER_IDLE_SECONDS;
            if ($gen === null || $gen !== (int)$s['gen'] || $stale) { unset($_SESSION['omracer']); $s = null; }
            else $_SESSION['omracer']['last'] = $now;
        }
        if (!is_array($s) && !empty($_COOKIE[OMRACER_COOKIE]) && preg_match('/^(\d+)\.([A-Za-z0-9_-]{20,})$/', (string)$_COOKIE[OMRACER_COOKIE], $m)) {
            $st = $pdo->prepare("SELECT * FROM racer_logins WHERE id = ? AND expires_at > ?");
            $st->execute([(int)$m[1], date('Y-m-d H:i:s', $now)]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row && hash_equals((string)$row['token_hash'], hash('sha256', $m[2])) && omracerGen($pdo, (int)$row['racer_id']) === (int)$row['gen']) {
                if (!headers_sent()) session_regenerate_id(true);
                $_SESSION['omracer'] = $s = ['id' => (int)$row['racer_id'], 'gen' => (int)$row['gen'], 'last' => $now, 'remembered' => true, 'login' => (int)$row['id']];
                $pdo->prepare("UPDATE racer_logins SET last_seen = CURRENT_TIMESTAMP WHERE id = ?")->execute([(int)$row['id']]);
            } else {
                omracerSetCookie('', 1);
            }
        }
        if (!is_array($s)) return null;
        $st = $pdo->prepare("SELECT name FROM racers WHERE id = ?");
        $st->execute([(int)$s['id']]);
        return $me = ['id' => (int)$s['id'], 'name' => (string)$st->fetchColumn(), 'remembered' => (bool)$s['remembered']];
    } catch (Throwable $e) {
        error_log('omracer: ' . $e->getMessage());
        return null;
    }
}

/** True when the logged-in racer is $racerId: their own code need not be typed again. */
function omracerIs(PDO $pdo, int $racerId): bool {
    $me = omracerCurrent($pdo);
    return $me !== null && $me['id'] === $racerId;
}

/** Log in after the code has been checked. Call before any output. */
function omracerLogin(PDO $pdo, int $racerId, bool $remember): void {
    if (session_status() === PHP_SESSION_NONE) kartfolioSessionStart();
    session_regenerate_id(true);
    $gen = (int)omracerGen($pdo, $racerId);
    $_SESSION['omracer'] = ['id' => $racerId, 'gen' => $gen, 'last' => time(), 'remembered' => $remember];
    if ($remember) {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = time() + OMRACER_REMEMBER_DAYS * 86400;
        $pdo->prepare("INSERT INTO racer_logins (racer_id, token_hash, gen, expires_at) VALUES (?, ?, ?, ?)")
            ->execute([$racerId, hash('sha256', $token), $gen, date('Y-m-d H:i:s', $expires)]);
        $_SESSION['omracer']['login'] = (int)$pdo->lastInsertId();
        omracerSetCookie($_SESSION['omracer']['login'] . '.' . $token, $expires);
    }
}

/** Log out this browser. */
function omracerLogout(PDO $pdo): void {
    if (session_status() === PHP_SESSION_NONE) kartfolioSessionStart();
    $login = (int)($_SESSION['omracer']['login'] ?? 0);
    if (!$login && preg_match('/^(\d+)\./', (string)($_COOKIE[OMRACER_COOKIE] ?? ''), $m)) $login = (int)$m[1];
    if ($login) $pdo->prepare("DELETE FROM racer_logins WHERE id = ?")->execute([$login]);
    unset($_SESSION['omracer'], $_SESSION['omk_counter']);
    omracerSetCookie('', 1);
    session_regenerate_id(true);
}

/** Every session and remembered login for this racer stops working. */
function omracerLogoutEverywhere(PDO $pdo, int $racerId): void {
    $pdo->prepare("UPDATE racers SET session_gen = COALESCE(session_gen, 0) + 1 WHERE id = ?")->execute([$racerId]);
    $pdo->prepare("DELETE FROM racer_logins WHERE racer_id = ?")->execute([$racerId]);
}
