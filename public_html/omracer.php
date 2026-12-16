<?php
/**
 * OMRacer — /omracer[?r=<racer id>]
 *
 * Log in once with your profile code and everything that asks for it knows it
 * is you. Logged in, the page gathers what a racer can do: their Secret Santa
 * present and giftee, OMKredits, nickname and catchphrase, notifications, sticker
 * packs and trading card, and their season so far.
 *
 * The login lives in racer_session.php: a browser session that ends after two
 * idle hours, or "remember me on this phone" for 30 days. Logging in is a public
 * write: POST + CSRF + throttleAllow('omracer_login'). ?r= preselects a name (the
 * code slips' QR code links here with it); it is never the code.
 */
require_once __DIR__ . '/../private/includes/db.php';
require_once __DIR__ . '/../private/includes/gp_logic.php';
require_once __DIR__ . '/../private/includes/settings.php';
require_once __DIR__ . '/../private/includes/csrf.php';
require_once __DIR__ . '/../private/includes/throttle.php';
require_once __DIR__ . '/../private/includes/racer_session.php';

$me = omracerCurrent($pdo);
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'login') {
        $rid = (int)($_POST['racer_id'] ?? 0);
        $names = racerNamesMap($pdo);
        if (!isset($names[$rid])) $error = 'Pick your name first.';
        elseif (!throttleAllow($pdo, 'omracer_login', 10, 10)) $error = 'Too many attempts from this connection. Wait ten minutes and try again.';
        elseif (!profileHasCode($pdo, $rid)) $error = $names[$rid] . ' has no profile code yet. Ask the commissioner for one.';
        elseif (!profileCodeCheck($pdo, $rid, (string)($_POST['code'] ?? ''))) $error = "That code doesn't match.";
        else {
            omracerLogin($pdo, $rid, !empty($_POST['remember']));
            header('Location: /omracer', true, 303);
            exit;
        }
    } elseif ($action === 'logout') {
        omracerLogout($pdo);
        header('Location: /omracer', true, 303);
        exit;
    } elseif ($action === 'logout_everywhere' && $me) {
        omracerLogoutEverywhere($pdo, $me['id']);
        omracerLogout($pdo);
        $_SESSION['omracer_flash'] = 'Logged out on every phone and computer.';
        header('Location: /omracer', true, 303);
        exit;
    }
}
$flash = $_SESSION['omracer_flash'] ?? '';
unset($_SESSION['omracer_flash']);

$pageTitle = 'OMRacer';
$extraCss  = '<link rel="stylesheet" href="/assets/css/pages.css"><link rel="stylesheet" href="/assets/css/card.css">';
include __DIR__ . '/../private/templates/header.php';

if (!$me):
    $roster = $pdo->query("SELECT id, name FROM racers WHERE COALESCE(is_retired, 0) = 0 ORDER BY name COLLATE NOCASE ASC, id ASC")->fetchAll(PDO::FETCH_KEY_PAIR);
    $pre = (int)($_POST['racer_id'] ?? $_GET['r'] ?? 0);
?>
<div class="stats-container omr-page">
    <div class="card omr-login">
        <h1 class="omr-title">🪪 OMRacer</h1>
        <p>Log in with the profile code from your slip. Then your Secret Santa present, the OMK Exchange, your profile and your notifications all know it is you, and you do not have to type the code again.</p>
        <?php if ($flash !== ''): ?><div class="alert alert-success"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
        <?php if ($error !== ''): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <form method="POST" class="omr-form" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="login">
            <label for="omr-who">Name</label>
            <select id="omr-who" name="racer_id" required>
                <option value="">Pick your name</option>
                <?php foreach ($roster as $id => $nm): ?><option value="<?= (int)$id ?>" <?= $pre === (int)$id ? 'selected' : '' ?>><?= htmlspecialchars($nm) ?></option><?php endforeach; ?>
            </select>
            <label for="omr-code">Profile code</label>
            <input id="omr-code" type="text" name="code" required autocapitalize="characters" spellcheck="false" <?= $pre ? 'autofocus' : '' ?>>
            <label class="omr-remember"><input type="checkbox" name="remember" value="1"> Remember me on this phone for <?= OMRACER_REMEMBER_DAYS ?> days</label>
            <p class="omr-small">Leave it unticked on a shared computer or the Gameslab tablet: you are logged out when the browser closes, or after two hours without using it.</p>
            <button type="submit" class="btn btn-primary">Log in</button>
        </form>
    </div>
</div>
<?php include __DIR__ . '/../private/templates/footer.php'; return; endif;

// ── Logged in ────────────────────────────────────────────────────────────
$rid = $me['id'];
$season = getCurrentSeasonNumber();
$rules = getSeasonRules($pdo, $season);
$racer = $pdo->prepare("SELECT * FROM racers WHERE id = ?"); $racer->execute([$rid]); $racer = $racer->fetch(PDO::FETCH_ASSOC);

// 1. Secret Santa
$santa = null;
if (($rules['scoring_system'] ?? '') === 'secret_santa') {
    santaSyncIfNeeded($pdo, $season);
    $p = santaPresents($pdo, $season)[$rid] ?? null;
    $santa = ['present' => $p, 'open' => $p && (!empty($p['opened_at']) || santaSeasonOver($rules)), 'giving' => santaGiverView($pdo, $season, $rid)];
}
// 2. OMKredits
$omk = null;
if (moduleEnabled($pdo, 'omk')) {
    require_once __DIR__ . '/../private/includes/omk.php';
    $st = $pdo->prepare("SELECT amount, detail, created_at FROM omk_ledger WHERE racer_id = ? ORDER BY id DESC LIMIT 5");
    $st->execute([$rid]);
    $omk = ['balance' => omkBalance($pdo, $rid), 'recent' => $st->fetchAll(PDO::FETCH_ASSOC)];
}
// 4. Notifications linked to this racer
$devices = 0;
try { $st = $pdo->prepare("SELECT COUNT(*) FROM push_subscriptions WHERE racer_id = ?"); $st->execute([$rid]); $devices = (int)$st->fetchColumn(); } catch (PDOException $e) {}
// 5. Stickers and card
$packs = 0;
try { $st = $pdo->prepare("SELECT COUNT(*) FROM racer_packs WHERE racer_id = ? AND opened_at IS NULL"); $st->execute([$rid]); $packs = (int)$st->fetchColumn(); } catch (PDOException $e) {}
require_once __DIR__ . '/../private/includes/card_rendering.php';
// 6. The season so far
require_once __DIR__ . '/../private/includes/leaderboard.php';
$row = null;
foreach (leaderboardRows($pdo, $season, 0) as $r) if ((int)$r['id'] === $rid) { $row = $r; break; }
$recent = getRacerSeasonRows($pdo, $rid, $season);
usort($recent, fn($a, $b) => strcmp((string)$b['race_date'], (string)$a['race_date']) ?: strnatcmp((string)$b['gpid'], (string)$a['gpid']));
$recent = array_slice($recent, 0, 3);
$system = $rules['scoring_system'] ?? 'average_attendance';
$seasonName = trim((string)($rules['season_name'] ?? '')) ?: strtoupper($season);
?>
<div class="stats-container omr-page">
    <div class="card omr-head">
        <div>
            <h1 class="omr-title">🪪 <?= htmlspecialchars($me['name']) ?></h1>
            <p class="omr-small">Logged in on this <?= $me['remembered'] ? 'phone for ' . OMRACER_REMEMBER_DAYS . ' days' : 'browser until it closes, or two hours without use' ?>.</p>
        </div>
        <div class="omr-head-buttons">
            <form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button class="btn btn-secondary btn-sm" type="submit">Log out</button></form>
            <form method="POST" onsubmit="return confirm('Log out on every phone and computer?');"><?= csrf_field() ?><input type="hidden" name="action" value="logout_everywhere"><button class="btn btn-secondary btn-sm" type="submit">Log out everywhere</button></form>
        </div>
    </div>

    <div class="omr-grid">
        <?php if ($santa !== null): $sp = $santa['present']; $gv = $santa['giving']; ?>
        <section class="card omr-box">
            <h2 class="card-header">🎁 Secret Santa</h2>
            <?php if (!$sp): ?>
                <p>Your present is sealed at your first race this season. Race once and it is waiting for you.</p>
            <?php elseif (!$santa['open']): ?>
                <p>Your present is wrapped and waiting.</p>
                <form method="POST" action="/secret-santa"><?= csrf_field() ?><input type="hidden" name="action" value="open"><input type="hidden" name="racer_id" value="<?= $rid ?>"><button type="submit" class="btn btn-primary">🎁 Open it</button></form>
            <?php else: ?>
                <p>Your present: <strong class="omr-big"><?= (int)$sp['value'] ?></strong> <?= $sp['giver'] === null ? 'from the OMK' : 'from your Secret Santa' ?>.</p>
            <?php endif; ?>
            <?php if ($gv): ?>
                <p class="omr-small">🤫 You are Secret Santa for <strong><?= htmlspecialchars(racerNamesMap($pdo)[$gv['giftee']] ?? '?') ?></strong>.
                    <?= $gv['sealed'] ? 'Your present was sealed at ' . (int)$gv['value'] . ($gv['opened'] ? ' and has been opened.' : '; not opened yet.') : 'If they raced today it would be worth ' . (int)$gv['value'] . '.' ?></p>
            <?php endif; ?>
            <a href="/secret-santa">Under the tree →</a>
        </section>
        <?php endif; ?>

        <?php if ($omk !== null): ?>
        <section class="card omr-box">
            <h2 class="card-header"><?= omkSign() ?> OMKredits</h2>
            <p>Balance: <strong class="omr-big"><?= omkFormatHtml($omk['balance']) ?></strong></p>
            <?php if ($omk['recent']): ?><ul class="omr-list"><?php foreach ($omk['recent'] as $l): ?><li><span class="<?= (int)$l['amount'] >= 0 ? 'omr-plus' : 'omr-minus' ?>"><?= ((int)$l['amount'] >= 0 ? '+' : '') . (int)$l['amount'] ?></span> <?= htmlspecialchars((string)$l['detail']) ?></li><?php endforeach; ?></ul><?php endif; ?>
            <a href="/omk-exchange?racer=<?= $rid ?>">The Exchange is open for you →</a>
        </section>
        <?php endif; ?>

        <section class="card omr-box">
            <h2 class="card-header">✏️ Your profile</h2>
            <p>Nickname: <strong><?= htmlspecialchars((string)($racer['nickname'] ?? '') ?: '(none)') ?></strong></p>
            <p>Catchphrase: <em><?= htmlspecialchars((string)($racer['catchphrase'] ?? '') ?: '(none)') ?></em></p>
            <a href="/edit-profile/<?= $rid ?>">Change them →</a> · <a href="/racer/<?= $rid ?>">Your profile page →</a>
        </section>

        <section class="card omr-box">
            <h2 class="card-header">🔔 Notifications</h2>
            <p><?= $devices ? $devices . ' ' . ($devices === 1 ? 'phone or computer gets' : 'phones or computers get') . ' your notifications.' : 'None of your phones or computers get notifications yet.' ?></p>
            <p class="omr-small">New GP results (with where you finished), new broadcasts, and your Secret Santa present.</p>
            <a href="/notifications">Turn them on for this device →</a>
        </section>

        <section class="card omr-box">
            <h2 class="card-header">🃏 Stickers and card</h2>
            <p><?= $packs ? '<strong class="omr-big">' . $packs . '</strong> unopened sticker pack' . ($packs === 1 ? '' : 's') . ' waiting.' : 'No unopened sticker packs.' ?></p>
            <a href="/stickers/<?= $rid ?>">Your sticker album →</a> · <a href="/racer/<?= $rid ?>">Your racer page and card →</a>
            <a class="omr-card" href="/racer/<?= $rid ?>" title="Your racer page"><?= renderRacerCard($pdo, $rid, $season, 0.9, true) ?></a>
        </section>

        <section class="card omr-box">
            <h2 class="card-header">🏁 <?= htmlspecialchars($seasonName) ?></h2>
            <?php if (!$row): ?>
                <p>No GPs this season yet.</p>
            <?php else: ?>
                <p><?= $row['rank'] ? 'You are <strong class="omr-big">' . ordinal((int)$row['rank']) . '</strong>' : 'Not ranked yet' ?> with <strong><?= htmlspecialchars($row['display'] ?? scoreText($system, $row['score'])) ?></strong> after <?= (int)$row['raceCount'] ?> GP<?= (int)$row['raceCount'] === 1 ? '' : 's' ?>.</p>
                <p class="omr-small"><?= htmlspecialchars((string)$row['tooltip']) ?></p>
                <?php $fresh = array_filter($row['badges'] ?? [], fn($b) => !empty($b['is_new'])); if ($fresh): ?>
                    <p>New on the latest race night: <?= implode(' ', array_map(fn($b) => '<span data-tooltip="' . htmlspecialchars($b['title']) . '">' . htmlspecialchars($b['icon']) . '</span>', $fresh)) ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($recent): ?><ul class="omr-list"><?php foreach ($recent as $g): ?><li><a href="/timeline/<?= htmlspecialchars($g['gpid']) ?>"><?= htmlspecialchars(strtoupper($g['gpid'])) ?></a> · <?= htmlspecialchars((string)$g['cup_name']) ?> · <strong><?= (int)$g['gp_points'] ?></strong></li><?php endforeach; ?></ul><?php endif; ?>
        </section>
    </div>
</div>
<?php include __DIR__ . '/../private/templates/footer.php'; ?>
