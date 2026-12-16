<?php
/**
 * /api/push — subscribe, unsubscribe or send a test, for the Notifications page.
 *
 * POST only, CSRF (form field), throttled per IP. A subscription may name a
 * racer, which needs that racer's profile code: it is what makes a GP
 * notification say "you were 2nd" and lets a Secret Santa present announce
 * itself. The endpoint must be on a known push service (webpush.php), because
 * the server POSTs to it. JSON in, JSON out.
 */
require_once __DIR__ . '/../../private/includes/db.php';
require_once __DIR__ . '/../../private/includes/csrf.php';
require_once __DIR__ . '/../../private/includes/throttle.php';
require_once __DIR__ . '/../../private/includes/profile_codes.php';
require_once __DIR__ . '/../../private/includes/webpush.php';
require_once __DIR__ . '/../../private/includes/racer_session.php';

header('Content-Type: application/json; charset=utf-8');
$reply = function (int $code, array $body) { http_response_code($code); echo json_encode($body); exit; };

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') $reply(405, ['ok' => false, 'error' => 'POST only.']);
verify_csrf();
if (pushVapid() === null) $reply(503, ['ok' => false, 'error' => 'Notifications are not set up on this site yet.']);
if (!throttleAllow($pdo, 'push', 20, 10)) $reply(429, ['ok' => false, 'error' => 'Too many tries from this connection. Wait ten minutes.']);

$action = (string)($_POST['action'] ?? '');
$sub = json_decode((string)($_POST['subscription'] ?? ''), true);
$endpoint = is_array($sub) ? (string)($sub['endpoint'] ?? '') : '';
if ($endpoint === '' || !pushEndpointAllowed($endpoint)) $reply(400, ['ok' => false, 'error' => 'This browser gave an address that is not a push service.']);

if ($action === 'unsubscribe') {
    pushRemoveSubscription($pdo, $endpoint);
    $reply(200, ['ok' => true]);
}

if ($action === 'subscribe') {
    $topics = array_map('strval', (array)($_POST['topics'] ?? []));
    $racerId = (int)($_POST['racer_id'] ?? 0) ?: null;
    if ($racerId !== null && !omracerIs($pdo, $racerId)) {
        if (!profileHasCode($pdo, $racerId)) $reply(400, ['ok' => false, 'error' => 'That racer has no profile code yet. Turn notifications on without a name, or ask for a code.']);
        if (!profileCodeCheck($pdo, $racerId, (string)($_POST['code'] ?? ''))) $reply(403, ['ok' => false, 'error' => "That code doesn't match."]);
    }
    if (in_array('santa', $topics, true) && $racerId === null) $topics = array_values(array_diff($topics, ['santa']));
    if (!$topics) $reply(400, ['ok' => false, 'error' => 'Pick at least one kind of notification.']);
    try {
        pushSaveSubscription($pdo, $endpoint, (string)($sub['keys']['p256dh'] ?? ''), (string)($sub['keys']['auth'] ?? ''), $racerId, $topics);
    } catch (InvalidArgumentException $e) {
        $reply(400, ['ok' => false, 'error' => $e->getMessage()]);
    }
    $reply(200, ['ok' => true, 'topics' => explode(',', pushTopicsClean($topics))]);
}

if ($action === 'test') {
    $st = $pdo->prepare("SELECT * FROM push_subscriptions WHERE endpoint = ?");
    $st->execute([$endpoint]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) $reply(404, ['ok' => false, 'error' => 'This browser is not subscribed. Turn notifications on first.']);
    $r = pushSend($pdo, [$row], ['title' => '🔔 It works', 'body' => 'This is what a notification from the league looks like.', 'url' => '/notifications', 'tag' => 'test']);
    $reply($r['sent'] ? 200 : 502, ['ok' => (bool)$r['sent'], 'error' => $r['sent'] ? null : ($r['gone'] ? 'The push service says this subscription has expired. Turn notifications off and on again.' : 'The push service did not accept it. Try again in a minute.')]);
}

$reply(400, ['ok' => false, 'error' => 'Unknown action.']);
