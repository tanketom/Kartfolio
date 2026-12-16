<?php
/**
 * Notifications — /notifications
 *
 * Turn push notifications on for this phone or browser: new GP results, new
 * broadcasts, and (with your name and profile code) your Secret Santa present.
 * The browser asks permission only after a tap, so this page is where it
 * starts. Everything is per browser: a phone and a laptop are two subscriptions.
 *
 * On an iPhone, notifications only work in the app added to the home screen
 * (iOS 16.4 or later), so the page says so when it is opened in Safari.
 * The sending side is webpush.php; the endpoint is /api/push.
 */
require_once __DIR__ . '/../private/includes/db.php';
require_once __DIR__ . '/../private/includes/csrf.php';
require_once __DIR__ . '/../private/includes/webpush.php';
require_once __DIR__ . '/../private/includes/racer_session.php';

$vapid = pushVapid();
$me = omracerCurrent($pdo);   // logged in at OMRacer: link this device to them without a code
$racers = $pdo->query("SELECT id, name FROM racers WHERE COALESCE(is_retired, 0) = 0 ORDER BY name ASC")->fetchAll(PDO::FETCH_KEY_PAIR);

$pageTitle = 'Notifications';
$extraCss  = '<link rel="stylesheet" href="/assets/css/pages.css">';
include __DIR__ . '/../private/templates/header.php';
?>
<div class="stats-container push-page">
    <div class="card">
        <h1 class="card-header">🔔 Notifications</h1>
        <?php if ($vapid === null): ?>
            <p>Notifications are not set up on this site yet.</p>
        <?php else: ?>
        <p>Get a notification on this phone or computer when something happens in the league. You can turn it off here at any time.</p>

        <div class="push-ios" id="push-ios" hidden>
            <strong>On an iPhone:</strong> notifications only work in the league's app on your home screen.
            Tap the Share button, then <em>Add to Home Screen</em>, open the league from there, and come back to this page.
            It needs iOS 16.4 or later.
        </div>
        <p class="push-unsupported" id="push-unsupported" hidden>This browser cannot receive notifications from websites.</p>

        <form id="push-form" class="push-form" onsubmit="return false">
            <?= csrf_field() ?>
            <fieldset>
                <legend>What to send</legend>
                <label><input type="checkbox" name="topics[]" value="gp" checked> 🏁 Every new GP result</label>
                <label><input type="checkbox" name="topics[]" value="news" checked> 📰 New broadcasts</label>
                <label><input type="checkbox" name="topics[]" value="santa" checked> 🎁 Your Secret Santa present is ready <small>(needs your name below)</small></label>
            </fieldset>
            <?php if ($me): ?>
            <input type="hidden" name="racer_id" value="<?= (int)$me['id'] ?>">
            <p class="push-small">🪪 Logged in as <strong><?= htmlspecialchars($me['name']) ?></strong>: notifications on this device are linked to you, so a GP notification says where you finished.</p>
            <?php else: ?>
            <fieldset>
                <legend>Who are you? <small>(optional)</small></legend>
                <p class="push-small">With your name and profile code, a GP notification tells you where you finished, and you hear when your Secret Santa present is ready. <a href="/omracer">Log in at OMRacer</a> and you can skip the code.</p>
                <label for="push-who">Name</label>
                <select id="push-who" name="racer_id">
                    <option value="">Rather not say</option>
                    <?php foreach ($racers as $id => $nm): ?><option value="<?= (int)$id ?>"><?= htmlspecialchars($nm) ?></option><?php endforeach; ?>
                </select>
                <label for="push-code">Profile code</label>
                <input id="push-code" type="text" name="code" autocomplete="off" autocapitalize="characters" spellcheck="false">
            </fieldset>
            <?php endif; ?>
            <div class="push-buttons">
                <button type="button" class="btn btn-primary" id="push-on">🔔 Turn on</button>
                <button type="button" class="btn btn-secondary" id="push-test" hidden>Send me a test</button>
                <button type="button" class="btn btn-secondary" id="push-off" hidden>Turn off</button>
            </div>
            <p class="push-status" id="push-status" role="status" aria-live="polite"></p>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($vapid !== null): ?>
<script>
(function () {
    const KEY = <?= jsonForScript(b64u($vapid['public'])) ?>;
    const form = document.getElementById('push-form');
    const status = document.getElementById('push-status');
    const btnOn = document.getElementById('push-on'), btnOff = document.getElementById('push-off'), btnTest = document.getElementById('push-test');
    const say = (t, bad) => { status.textContent = t; status.classList.toggle('is-bad', !!bad); };

    const ios = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    if (ios && !standalone) { document.getElementById('push-ios').hidden = false; }
    if (!supported) {
        if (!ios || standalone) document.getElementById('push-unsupported').hidden = false;
        btnOn.disabled = true;
        return;
    }

    const keyBytes = (b64) => { const s = atob(b64.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - b64.length % 4) % 4)); return Uint8Array.from(s, c => c.charCodeAt(0)); };
    const regReady = navigator.serviceWorker.register('/sw.js').then(() => navigator.serviceWorker.ready);

    async function post(action, sub) {
        const fd = new FormData(form);
        fd.set('action', action);
        fd.set('subscription', JSON.stringify(sub));
        const res = await fetch('/api/push', { method: 'POST', body: fd, credentials: 'same-origin' });
        let j = {}; try { j = await res.json(); } catch (e) {}
        if (!res.ok || !j.ok) throw new Error(j.error || 'Something went wrong.');
        return j;
    }
    function show(on) { btnOn.textContent = on ? '💾 Save changes' : '🔔 Turn on'; btnOff.hidden = !on; btnTest.hidden = !on; }

    regReady.then(r => r.pushManager.getSubscription()).then(s => {
        show(!!s);
        if (s) say('Notifications are on for this browser.');
        else if (Notification.permission === 'denied') say('Notifications are blocked for this site. Allow them in the browser settings, then try again.', true);
    }).catch(() => {});

    btnOn.addEventListener('click', async () => {
        btnOn.disabled = true;
        try {
            const perm = await Notification.requestPermission();
            if (perm !== 'granted') throw new Error('Notifications were not allowed. You can allow them in the browser settings.');
            const reg = await regReady;
            const sub = (await reg.pushManager.getSubscription()) || await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(KEY) });
            const j = await post('subscribe', sub.toJSON());
            show(true);
            say('Done. You will get: ' + j.topics.map(t => ({ gp: 'GP results', news: 'broadcasts', santa: 'your Secret Santa present' })[t]).join(', ') + '.');
        } catch (e) { say(e.message, true); }
        btnOn.disabled = false;
    });

    btnOff.addEventListener('click', async () => {
        try {
            const reg = await regReady;
            const sub = await reg.pushManager.getSubscription();
            if (sub) { try { await post('unsubscribe', sub.toJSON()); } catch (e) {} await sub.unsubscribe(); }
            show(false);
            say('Notifications are off for this browser.');
        } catch (e) { say(e.message, true); }
    });

    btnTest.addEventListener('click', async () => {
        try {
            const sub = await (await regReady).pushManager.getSubscription();
            if (!sub) throw new Error('Turn notifications on first.');
            await post('test', sub.toJSON());
            say('Sent. It should arrive in a few seconds.');
        } catch (e) { say(e.message, true); }
    });
})();
</script>
<?php endif; ?>
<?php include __DIR__ . '/../private/templates/footer.php'; ?>
