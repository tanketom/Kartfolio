<?php
/**
 * Secret Santa — /secret-santa[?season=sNN]
 *
 * Everyone's present under the tree: not earned yet (no race), wrapped (sealed
 * at the first race, not counted), or open (counted). A racer opens their own
 * with their profile code, and a Santa can look up whom they are giving to and
 * what that present is worth. Who gave what appears once the season is archived.
 *
 * Every number comes from secret_santa.php, the same functions the standings
 * read. Both forms are public writes or private reads: POST + CSRF, throttled
 * per IP, authorised by the racer's own profile code.
 */
require_once __DIR__ . '/../private/includes/db.php';
require_once __DIR__ . '/../private/includes/gp_logic.php';
require_once __DIR__ . '/../private/includes/csrf.php';
require_once __DIR__ . '/../private/includes/throttle.php';
require_once __DIR__ . '/../private/includes/profile_codes.php';
require_once __DIR__ . '/../private/includes/racer_session.php';

$seasonId = getCurrentSeasonNumber();
if (preg_match('/^s[0-9]{2}$/', (string)($_GET['season'] ?? ''))) $seasonId = $_GET['season'];
$rules = getSeasonRules($pdo, $seasonId);
$isSanta = ($rules['scoring_system'] ?? '') === 'secret_santa';
$names = racerNamesMap($pdo);
if ($isSanta) santaSyncIfNeeded($pdo, $seasonId);

$flash = ''; $flashOk = false; $peek = null;
$me = omracerCurrent($pdo);   // logged in at OMRacer: your own present needs no code
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isSanta) {
    verify_csrf();
    $rid = (int)($_POST['racer_id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    $viaLogin = $me !== null && $me['id'] === $rid;
    if (!in_array($action, ['open', 'peek'], true) || !isset($names[$rid])) {
        $flash = 'Pick your name first.';
    } elseif (!throttleAllow($pdo, 'santa', 10, 10)) {
        $flash = 'Too many attempts from this connection. Wait ten minutes and try again.';
    } elseif (!$viaLogin && !profileHasCode($pdo, $rid)) {
        $flash = $names[$rid] . ' has no profile code yet. The commissioner issues them on the racers page.';
    } elseif (!$viaLogin && !profileCodeCheck($pdo, $rid, (string)($_POST['code'] ?? ''))) {
        $flash = "That code doesn't match.";
    } elseif ($action === 'open') {
        $p = santaPresents($pdo, $seasonId)[$rid] ?? null;
        if ($p === null) {
            $flash = 'There is no present for ' . $names[$rid] . ' yet. Race once this season and it is sealed.';
        } elseif (!empty($p['opened_at'])) {
            $flash = 'That present is already open: it was worth ' . (int)$p['value'] . '.';
        } elseif (santaOpenPresent($pdo, $seasonId, $rid)) {
            // Post/redirect/get, so a reload does not re-send the form. The page
            // plays the unwrapping once, for this present.
            $_SESSION['santa_reveal'] = ['season' => $seasonId, 'racer' => $rid];
            header('Location: /secret-santa' . ($seasonId !== getCurrentSeasonNumber() ? '?season=' . $seasonId : '') . '#present-' . $rid, true, 303);
            exit;
        }
    } else {
        $peek = santaGiverView($pdo, $seasonId, $rid);
        if ($peek === null) $flash = $names[$rid] . ' is not in this year\'s draw, so they give no present.';
        else $peek['giver'] = $rid;
    }
}
// A failed opening reopens the present's code prompt with the reason, rather
// than leaving it as a notice at the top of the page.
$openFor = null; $openErr = '';
if (($_POST['action'] ?? '') === 'open' && $flash !== '' && isset($names[(int)($_POST['racer_id'] ?? 0)])) {
    $openFor = (int)$_POST['racer_id']; $openErr = $flash;
}
$reveal = null;
if (isset($_SESSION['santa_reveal']) && ($_SESSION['santa_reveal']['season'] ?? '') === $seasonId) {
    $reveal = (int)$_SESSION['santa_reveal']['racer'];
    unset($_SESSION['santa_reveal']);
}

$pageTitle = 'Secret Santa';
$ogTitle = 'Secret Santa';
$extraCss  = '<link rel="stylesheet" href="/assets/css/pages.css">';
include __DIR__ . '/../private/templates/header.php';

if (!$isSanta): ?>
<div class="stats-container">
    <div class="card">
        <h1 class="card-header">🎁 Secret Santa</h1>
        <p><?= htmlspecialchars(strtoupper($seasonId)) ?> is not a Secret Santa season, so there are no presents under the tree.</p>
    </div>
</div>
<?php include __DIR__ . '/../private/templates/footer.php'; return; endif;

$s = santaSeason($pdo, $seasonId, $rules);
$presents = santaPresents($pdo, $seasonId);
$draw = $s['draw'];
$santaOf = array_flip($draw);
$revealed = santaRevealed($rules);
$seasonName = trim((string)($rules['season_name'] ?? '')) ?: strtoupper($seasonId);
$endDate = substr((string)($rules['end_date'] ?? ''), 0, 10);
$n = $s['knobs']['best_n'];

// Everyone under the tree: the draw, plus anyone with a present (newcomers).
$people = array_unique(array_merge(array_keys($draw), array_keys($presents)));
$state = function (int $rid) use ($presents, $s): string {
    $p = $presents[$rid] ?? null;
    if ($p === null) return 'none';
    return ($s['over'] || !empty($p['opened_at'])) ? 'open' : 'wrapped';
};
$rank = ['open' => 0, 'wrapped' => 1, 'none' => 2];
usort($people, fn($a, $b) => ($rank[$state($a)] <=> $rank[$state($b)])
    ?: ((int)($presents[$b]['value'] ?? 0) <=> (int)($presents[$a]['value'] ?? 0))
    ?: strcmp($names[$a] ?? '', $names[$b] ?? ''));
if ($openFor !== null && $state($openFor) === 'wrapped') $flash = '';   // shown in the prompt instead
else $openFor = null;
// $yours: the unwrapping, said to the racer who opened it; the tree is seen by everyone.
$fromText = function (int $rid, bool $yours = false) use ($presents, $revealed, $names): string {
    $p = $presents[$rid] ?? null;
    if ($p === null) return '';
    if ($p['giver'] === null) return 'from the OMK';
    return $revealed ? 'from ' . ($names[$p['giver']] ?? '?') : ($yours ? 'from your Secret Santa' : 'from a Secret Santa');
};
?>

<div class="stats-container santa-page">
    <div class="card santa-hero">
        <h1 class="santa-title">🎁 Secret Santa</h1>
        <p class="santa-sub"><?= htmlspecialchars($seasonName) ?><?= $endDate !== '' ? ($s['over'] ? ' · the season is over' : ' · until ' . htmlspecialchars(date('j F', strtotime($endDate)))) : '' ?></p>
        <p class="santa-rules">
            Your score is your best <strong><?= $n ?> GPs</strong>, plus one present. Everyone in the draw is someone's
            Secret Santa, in one loop, so nobody gives to the person giving to them. Your present is sealed at your
            <strong>first race</strong>: one GP score from your Secret Santa, their best GP of the season so far or their
            career average if that is higher. It counts once you <strong>open it</strong>: tap your present below and enter
            your profile code. One nobody opened opens
            itself when the season ends. Newcomers get a present from the OMK.
            <?= $revealed ? 'The Santas have been revealed.' : 'Who gave what is revealed at the awards night.' ?>
        </p>
    </div>

    <?php if ($flash !== ''): ?>
        <div class="alert <?= $flashOk ? 'alert-success' : 'alert-error' ?>"><?= htmlspecialchars($flash) ?></div>
    <?php endif; ?>

    <?php if ($peek !== null): ?>
        <div class="card santa-peek" role="status">
            <p>🤫 <strong><?= htmlspecialchars($names[$peek['giver']] ?? '') ?></strong>, you are Secret Santa for
               <strong><?= htmlspecialchars($names[$peek['giftee']] ?? '?') ?></strong>.</p>
            <p><?php if ($peek['sealed']): ?>
                Your present was sealed at their first race: <strong><?= (int)$peek['value'] ?></strong><?= $peek['opened'] ? ', and they have opened it.' : '. They have not opened it yet.' ?>
            <?php else: ?>
                They have not raced yet. If they raced today, your present would be worth <strong><?= (int)$peek['value'] ?></strong>:
                your best GP so far or your career average, whichever is higher. A good night before their first race makes it bigger.
            <?php endif; ?></p>
            <p class="santa-small">Keep it to yourself. This was shown only to you and is not stored anywhere.</p>
        </div>
    <?php endif; ?>

    <section class="card">
        <h2 class="card-header">Under the tree</h2>
        <?php if (!$people): ?>
            <p class="santa-empty">No draw yet. The commissioner makes it before the first race.</p>
        <?php else: ?>
        <div class="santa-tree">
            <?php foreach ($people as $rid): $st = $state($rid); $p = $presents[$rid] ?? null; ?>
            <?php $label = ($names[$rid] ?? '?') . ($st === 'wrapped' ? ': open this present' : ($st === 'open' ? ': present worth ' . (int)$p['value'] : ': no present yet')); ?>
            <button type="button" class="santa-gift santa-gift--<?= $st ?>" id="present-<?= (int)$rid ?>" aria-label="<?= htmlspecialchars($label) ?>"
                    data-rid="<?= (int)$rid ?>" data-state="<?= $st ?>" data-name="<?= htmlspecialchars($names[$rid] ?? '?') ?>"
                    data-value="<?= $p ? (int)$p['value'] : '' ?>" data-from="<?= htmlspecialchars($fromText($rid)) ?>"
                    data-santa="<?= $revealed && isset($santaOf[$rid]) ? htmlspecialchars($names[$santaOf[$rid]] ?? '') : '' ?>">
                <span class="santa-box" aria-hidden="true"><?= $st === 'open' ? (int)$p['value'] : ($st === 'wrapped' ? '🎁' : '·') ?></span>
                <span class="santa-name"><?= htmlspecialchars($names[$rid] ?? '?') ?></span>
                <span class="santa-state">
                    <?php if ($st === 'open'): ?><?= htmlspecialchars($fromText($rid)) ?>
                    <?php elseif ($st === 'wrapped'): ?>wrapped · tap to open
                    <?php else: ?>race once to earn it<?php endif; ?>
                </span>
                <?php if ($revealed && isset($santaOf[$rid]) && $st === 'none'): ?><span class="santa-state">Santa: <?= htmlspecialchars($names[$santaOf[$rid]] ?? '?') ?></span><?php endif; ?>
            </button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>

    <?php if (!$s['over'] && $draw && !$revealed): ?>
    <section class="card santa-form-card">
        <h2 class="card-header">Who am I Secret Santa for?</h2>
        <?php if ($me && isset($draw[$me['id']])): ?>
        <form method="POST" class="santa-form santa-form--me">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="peek">
            <input type="hidden" name="racer_id" value="<?= (int)$me['id'] ?>">
            <p class="santa-small">Logged in as <?= htmlspecialchars($me['name']) ?>.</p>
            <button type="submit" class="btn btn-secondary">🤫 Tell me</button>
        </form>
        <?php else: ?>
        <form method="POST" class="santa-form" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="peek">
            <label for="santa-peek-who">Who are you?</label>
            <select id="santa-peek-who" name="racer_id" required>
                <option value="">Pick your name</option>
                <?php $givers = array_keys($draw); usort($givers, fn($a, $b) => strcmp($names[$a] ?? '', $names[$b] ?? ''));
                foreach ($givers as $rid): ?><option value="<?= (int)$rid ?>"><?= htmlspecialchars($names[$rid] ?? '?') ?></option><?php endforeach; ?>
            </select>
            <label for="santa-peek-code">Profile code</label>
            <input id="santa-peek-code" type="text" name="code" required autocapitalize="characters" spellcheck="false">
            <button type="submit" class="btn btn-secondary">🤫 Tell me</button>
        </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($revealed && $draw): ?>
    <section class="card">
        <h2 class="card-header">The Secret Santas</h2>
        <ul class="santa-reveal-list">
            <?php $givers = array_keys($draw); usort($givers, fn($a, $b) => strcmp($names[$a] ?? '', $names[$b] ?? ''));
            foreach ($givers as $g): $t = $draw[$g]; $p = $presents[$t] ?? null; ?>
                <li><strong><?= htmlspecialchars($names[$g] ?? '?') ?></strong> → <?= htmlspecialchars($names[$t] ?? '?') ?><?= $p ? ' · ' . (int)$p['value'] : ' · never raced, so never sealed' ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
</div>

<?php if (!$s['over']): ?>
<dialog class="santa-dialog" id="santa-open-dialog" aria-labelledby="santa-open-title">
    <form method="POST" autocomplete="off" class="santa-dialog-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="open">
        <input type="hidden" name="racer_id" id="santa-open-rid" value="<?= (int)($openFor ?? 0) ?>">
        <div class="santa-dialog-gift" aria-hidden="true">🎁</div>
        <h2 id="santa-open-title"><?= $openFor !== null ? 'Open ' . htmlspecialchars($names[$openFor] ?? '') . '’s present' : 'Open the present' ?></h2>
        <p class="santa-dialog-lead" id="santa-open-lead">Is it yours? Enter your profile code to open it. It counts from the moment it is open.</p>
        <div id="santa-open-codefield" class="santa-dialog-codefield">
            <label for="santa-open-code">Profile code</label>
            <input id="santa-open-code" type="text" name="code" required autocapitalize="characters" spellcheck="false" inputmode="text">
            <p class="santa-small">Or <a href="/omracer">log in at OMRacer</a> and skip the code.</p>
        </div>
        <p class="santa-dialog-error" id="santa-open-error" role="alert"><?= htmlspecialchars($openErr) ?></p>
        <div class="santa-dialog-buttons">
            <button type="submit" class="btn btn-primary">🎁 Open it</button>
            <button type="button" class="btn btn-secondary" data-close>Not now</button>
        </div>
    </form>
</dialog>
<?php endif; ?>
<dialog class="santa-dialog" id="santa-info-dialog" aria-labelledby="santa-info-title">
    <div class="santa-dialog-gift" aria-hidden="true" id="santa-info-box"></div>
    <h2 id="santa-info-title"></h2>
    <p class="santa-dialog-lead" id="santa-info-text"></p>
    <div class="santa-dialog-buttons">
        <a class="btn btn-secondary" id="santa-info-profile" href="#">Profile</a>
        <button type="button" class="btn btn-primary" data-close>Close</button>
    </div>
</dialog>
<script>
(function () {
    const openDlg = document.getElementById('santa-open-dialog');
    const infoDlg = document.getElementById('santa-info-dialog');
    const show = (d) => { if (d && !d.open) { d.showModal(); } };
    document.querySelectorAll('.santa-dialog [data-close]').forEach(b => b.addEventListener('click', () => b.closest('dialog').close()));
    document.querySelectorAll('.santa-dialog').forEach(d => d.addEventListener('click', (e) => { if (e.target === d) d.close(); }));

    const ME = <?= jsonForScript($me ? $me['id'] : null) ?>;
    function openPrompt(tile, err) {
        if (!openDlg) return;
        const mine = ME !== null && String(ME) === tile.dataset.rid;   // logged in at OMRacer: no code
        document.getElementById('santa-open-rid').value = tile.dataset.rid;
        document.getElementById('santa-open-title').textContent = mine ? 'Your present' : 'Open ' + tile.dataset.name + '’s present';
        document.getElementById('santa-open-lead').textContent = mine ? 'It is yours. Open it and it counts from now.' : 'Is it yours? Enter your profile code to open it. It counts from the moment it is open.';
        document.getElementById('santa-open-error').textContent = err || '';
        const code = document.getElementById('santa-open-code');
        code.required = !mine;
        document.getElementById('santa-open-codefield').hidden = mine;
        if (!err) code.value = '';
        show(openDlg);
        (mine ? openDlg.querySelector('button[type=submit]') : code).focus();
    }
    function openInfo(tile) {
        const name = tile.dataset.name, st = tile.dataset.state;
        document.getElementById('santa-info-box').textContent = st === 'open' ? tile.dataset.value : '🎄';
        document.getElementById('santa-info-title').textContent = st === 'open' ? name + '’s present' : name;
        document.getElementById('santa-info-text').textContent = st === 'open'
            ? 'Opened: worth ' + tile.dataset.value + ', ' + tile.dataset.from + '. It counts in the standings.'
            : name + ' has not raced yet this season. Their present is sealed at their first race.' + (tile.dataset.santa ? ' Their Secret Santa was ' + tile.dataset.santa + '.' : '');
        document.getElementById('santa-info-profile').href = '/racer/' + tile.dataset.rid;
        document.getElementById('santa-info-profile').textContent = name + '’s profile';
        show(infoDlg);
    }
    document.querySelectorAll('.santa-gift').forEach(tile => tile.addEventListener('click', () => {
        tile.dataset.state === 'wrapped' ? openPrompt(tile) : openInfo(tile);
    }));

    // A failed attempt comes back with its prompt open; a link to #present-N
    // (the profile card) opens that present's prompt, unless it is unwrapping now.
    const failed = <?= jsonForScript($openFor) ?>;
    if (failed) { const t = document.getElementById('present-' + failed); if (t) openPrompt(t, document.getElementById('santa-open-error').textContent); }
    const fromHash = () => {
        if (document.getElementById('santa-unwrap')) return;
        const m = location.hash.match(/^#present-(\d+)$/);
        const t = m && document.getElementById('present-' + m[1]);
        if (t && t.dataset.state === 'wrapped') openPrompt(t);
    };
    if (!failed) fromHash();
    window.addEventListener('hashchange', fromHash);
})();
</script>

<?php if ($reveal !== null && isset($presents[$reveal])): $rp = $presents[$reveal]; ?>
<div class="santa-unwrap" id="santa-unwrap" role="dialog" aria-modal="true" aria-labelledby="santa-unwrap-title">
    <div class="santa-unwrap-card">
        <div class="santa-unwrap-box" aria-hidden="true"><span class="santa-lid">🎀</span><span class="santa-body">🎁</span></div>
        <p class="santa-unwrap-kicker" id="santa-unwrap-title"><?= htmlspecialchars($names[$reveal] ?? '') ?>, your present:</p>
        <p class="santa-unwrap-value"><span data-to="<?= (int)$rp['value'] ?>">0</span></p>
        <p class="santa-unwrap-from"><?= htmlspecialchars($fromText($reveal, true)) ?> · it counts from now</p>
        <button type="button" class="btn btn-primary" id="santa-unwrap-close">Lovely, thanks</button>
    </div>
</div>
<script>
(function () {
    var wrap = document.getElementById('santa-unwrap');
    if (!wrap) return;
    var out = wrap.querySelector('[data-to]'), to = parseInt(out.getAttribute('data-to'), 10) || 0;
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    function count() {
        if (reduce) { out.textContent = to; return; }
        var t0 = null;
        function step(t) { if (!t0) t0 = t; var k = Math.min(1, (t - t0) / 900); out.textContent = Math.round(to * (1 - Math.pow(1 - k, 3))); if (k < 1) requestAnimationFrame(step); }
        requestAnimationFrame(step);
    }
    setTimeout(function () { wrap.classList.add('is-open'); count(); }, reduce ? 0 : 1300);
    var close = document.getElementById('santa-unwrap-close');
    close.addEventListener('click', function () { wrap.remove(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && document.getElementById('santa-unwrap')) wrap.remove(); });
    close.focus();
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../private/templates/footer.php'; ?>
