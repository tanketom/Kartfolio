<?php
/**
 * Secret Santa — Admin. /admin/santa[?season=sNN]
 *
 * Make the draw for a Secret Santa season: everyone who raced last season is
 * ticked, untick anyone who is away for good, tick anyone else who wants in.
 * One loop, so nobody draws themselves and no two people give to each other.
 * It can be redrawn until the first present is sealed (the first race); after
 * that someone's present already came from it.
 *
 * The draw itself stays hidden on this page unless asked for: the commissioner
 * usually races too.
 */
require_once __DIR__ . '/../../private/includes/db.php';
require_once __DIR__ . '/../../private/includes/auth.php';
require_once __DIR__ . '/../../private/includes/csrf.php';
require_once __DIR__ . '/../../private/includes/gp_logic.php';
require_admin();

$seasons = $pdo->query("SELECT season_id, season_name, status, start_date, end_date FROM season_meta WHERE scoring_system = 'secret_santa' ORDER BY season_id DESC")->fetchAll(PDO::FETCH_ASSOC);
$byId = array_column($seasons, null, 'season_id');
$season = (string)($_GET['season'] ?? $_POST['season'] ?? '');
if (!isset($byId[$season])) $season = $seasons ? (string)$seasons[0]['season_id'] : '';

$message = ''; $ok = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $season !== '') {
    verify_csrf();
    if (($_POST['action'] ?? '') === 'draw') {
        try {
            $loop = santaMakeDraw($pdo, $season, array_map('intval', (array)($_POST['pool'] ?? [])));
            $message = 'Drawn: ' . count($loop) . ' racers in one loop.'; $ok = true;
        } catch (Throwable $e) {
            $message = $e->getMessage();
        }
    }
}

$names = racerNamesMap($pdo);
$pageTitle = 'Secret Santa — Admin';
$extraCss  = '<link rel="stylesheet" href="/assets/css/admin.css">';
include __DIR__ . '/../../private/templates/header.php';
?>
<div class="container">
    <div class="admin-page-header">
        <h1>🎁 Secret Santa</h1>
        <p class="admin-page-sub">The draw for a Secret Santa season. Make it before the first race.</p>
    </div>

    <?php if ($message !== ''): ?><div class="alert <?= $ok ? 'alert-success' : 'alert-error' ?>"><?= htmlspecialchars($message) ?></div><?php endif; ?>

    <?php if (!$seasons): ?>
        <section class="audit-section">
            <p class="audit-blurb">No season is scored as Secret Santa yet. Create one on <a href="/admin/seasons">Seasons</a> and pick Secret Santa as its scoring system.</p>
        </section>
    <?php else:
        $meta = $byId[$season];
        $draw = santaDraw($pdo, $season);
        $presents = santaPresents($pdo, $season);
        $locked = (bool)$presents;
        $default = array_flip(santaDefaultPool($pdo, $season));
        $inDraw = array_flip(array_keys($draw));
        $active = $pdo->query("SELECT id, name FROM racers WHERE COALESCE(is_retired, 0) = 0 ORDER BY name ASC")->fetchAll(PDO::FETCH_KEY_PAIR);
        $opened = count(array_filter($presents, fn($p) => !empty($p['opened_at'])));
    ?>
        <?php if (count($seasons) > 1): ?>
        <form method="GET" class="audit-section">
            <label>Season <select name="season" onchange="this.form.submit()">
                <?php foreach ($seasons as $x): ?><option value="<?= htmlspecialchars($x['season_id']) ?>" <?= $x['season_id'] === $season ? 'selected' : '' ?>><?= htmlspecialchars(strtoupper($x['season_id']) . ' ' . ($x['season_name'] ?? '')) ?></option><?php endforeach; ?>
            </select></label>
        </form>
        <?php endif; ?>

        <section class="audit-section">
            <div class="audit-head"><h2><?= htmlspecialchars(strtoupper($season) . ' ' . ($meta['season_name'] ?? '')) ?></h2></div>
            <p class="audit-blurb">
                <?= htmlspecialchars((string)$meta['start_date']) ?> to <?= htmlspecialchars((string)$meta['end_date']) ?> ·
                <?= $draw ? count($draw) . ' in the draw' : 'no draw yet' ?> ·
                <?= count($presents) ?> present<?= count($presents) === 1 ? '' : 's' ?> sealed, <?= $opened ?> opened ·
                <a href="/secret-santa?season=<?= htmlspecialchars($season) ?>">the public page</a>
            </p>
        </section>

        <?php if (!$locked): ?>
        <section class="audit-section">
            <div class="audit-head"><h2><?= $draw ? 'Redraw' : 'Make the draw' ?></h2></div>
            <p class="audit-blurb">Ticked: everyone who raced last season<?= $draw ? ', or the current draw' : '' ?>. Untick anyone away for the whole season, tick anyone else who wants in. At least three. It can be redrawn until the first race of the season.</p>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="draw">
                <input type="hidden" name="season" value="<?= htmlspecialchars($season) ?>">
                <div class="santa-admin-pool">
                    <?php foreach ($active as $rid => $nm): $on = $draw ? isset($inDraw[$rid]) : isset($default[$rid]); ?>
                        <label><input type="checkbox" name="pool[]" value="<?= (int)$rid ?>" <?= $on ? 'checked' : '' ?>> <?= htmlspecialchars($nm) ?></label>
                    <?php endforeach; ?>
                </div>
                <button type="submit" class="btn btn-primary" <?= $draw ? 'onclick="return confirm(\'Throw the current draw away and draw again?\');"' : '' ?>>🎲 <?= $draw ? 'Draw again' : 'Draw' ?></button>
            </form>
        </section>
        <?php else: ?>
        <section class="audit-section">
            <p class="audit-blurb">The first present has been sealed, so this draw is final. Someone who joins now gets a present from the OMK and gives none.</p>
        </section>
        <?php endif; ?>

        <?php if ($draw): ?>
        <details class="audit-section">
            <summary>Show the draw (it spoils the surprise if you are in it)</summary>
            <ul>
                <?php $g = array_keys($draw); usort($g, fn($a, $b) => strcmp($names[$a] ?? '', $names[$b] ?? ''));
                foreach ($g as $giver): $t = $draw[$giver]; $p = $presents[$t] ?? null; ?>
                    <li><?= htmlspecialchars($names[$giver] ?? '?') ?> → <?= htmlspecialchars($names[$t] ?? '?') ?><?= $p ? ' · sealed at ' . (int)$p['value'] . (empty($p['opened_at']) ? ', wrapped' : ', opened') : '' ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
        <?php endif; ?>
    <?php endif; ?>
</div>
<style>
.santa-admin-pool { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 6px 14px; margin: 10px 0 16px; }
.santa-admin-pool label { display: flex; gap: 8px; align-items: center; }
</style>
<?php include __DIR__ . '/../../private/templates/footer.php'; ?>
