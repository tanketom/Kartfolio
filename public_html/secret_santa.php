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

$seasonId = getCurrentSeasonNumber();
if (preg_match('/^s[0-9]{2}$/', (string)($_GET['season'] ?? ''))) $seasonId = $_GET['season'];
$rules = getSeasonRules($pdo, $seasonId);
$isSanta = ($rules['scoring_system'] ?? '') === 'secret_santa';
$names = racerNamesMap($pdo);
if ($isSanta) santaSyncIfNeeded($pdo, $seasonId);

$flash = ''; $flashOk = false; $peek = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isSanta) {
    verify_csrf();
    $rid = (int)($_POST['racer_id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['open', 'peek'], true) || !isset($names[$rid])) {
        $flash = 'Pick your name first.';
    } elseif (!throttleAllow($pdo, 'santa', 10, 10)) {
        $flash = 'Too many attempts from this connection. Wait ten minutes and try again.';
    } elseif (!profileHasCode($pdo, $rid)) {
        $flash = $names[$rid] . ' has no profile code yet. The commissioner issues them on the racers page.';
    } elseif (!profileCodeCheck($pdo, $rid, (string)($_POST['code'] ?? ''))) {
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
$wrappedIds = array_values(array_filter($people, fn($r) => $state($r) === 'wrapped'));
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
            career average if that is higher. It counts once you <strong>open it</strong> below; one nobody opened opens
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
            <div class="santa-gift santa-gift--<?= $st ?>" id="present-<?= (int)$rid ?>">
                <div class="santa-box" aria-hidden="true"><?= $st === 'open' ? (int)$p['value'] : ($st === 'wrapped' ? '🎁' : '·') ?></div>
                <div class="santa-name"><a href="/racer/<?= (int)$rid ?>"><?= htmlspecialchars($names[$rid] ?? '?') ?></a></div>
                <div class="santa-state">
                    <?php if ($st === 'open'): ?><?= htmlspecialchars($fromText($rid)) ?>
                    <?php elseif ($st === 'wrapped'): ?>wrapped · waiting to be opened
                    <?php else: ?>race once to earn it<?php endif; ?>
                </div>
                <?php if ($revealed && isset($santaOf[$rid]) && $st === 'none'): ?><div class="santa-state">Santa: <?= htmlspecialchars($names[$santaOf[$rid]] ?? '?') ?></div><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>

    <?php if (!$s['over'] && $wrappedIds): ?>
    <section class="card santa-form-card">
        <h2 class="card-header">Open your present</h2>
        <form method="POST" class="santa-form" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="open">
            <label for="santa-open-who">Who are you?</label>
            <select id="santa-open-who" name="racer_id" required>
                <option value="">Pick your name</option>
                <?php foreach ($wrappedIds as $rid): ?><option value="<?= (int)$rid ?>"><?= htmlspecialchars($names[$rid] ?? '?') ?></option><?php endforeach; ?>
            </select>
            <label for="santa-open-code">Profile code</label>
            <input id="santa-open-code" type="text" name="code" required autocapitalize="characters" spellcheck="false">
            <button type="submit" class="btn btn-primary">🎁 Open it</button>
        </form>
    </section>
    <?php endif; ?>

    <?php if (!$s['over'] && $draw && !$revealed): ?>
    <section class="card santa-form-card">
        <h2 class="card-header">Who am I Secret Santa for?</h2>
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
