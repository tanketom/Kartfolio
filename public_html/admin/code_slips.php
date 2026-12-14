<?php
/**
 * Profile-code slips — /admin/code-slips
 *
 * Issue profile codes in one go and print them as slips to cut out and hand
 * round: name, code, and a QR code that opens the page the code is for (the
 * Secret Santa page during a Secret Santa season, otherwise the racer's own
 * "edit my profile" page). Ticked by default: active racers who have no code.
 * Ticking someone who has one issues a new code and cancels the old.
 *
 * Only the bcrypt hash is ever stored, so the printed page is the one chance to
 * see these codes. It is the POST response itself, never saved or redirected.
 * The QR code carries the page's address only, never the code.
 */
require_once __DIR__ . '/../../private/includes/db.php';
require_once __DIR__ . '/../../private/includes/auth.php';
require_once __DIR__ . '/../../private/includes/csrf.php';
require_once __DIR__ . '/../../private/includes/settings.php';
require_once __DIR__ . '/../../private/includes/assets.php';
require_once __DIR__ . '/../../private/includes/profile_codes.php';
require_once __DIR__ . '/../../private/includes/gp_logic.php';
require_admin();

$racers = $pdo->query("SELECT id, name, profile_code_hash FROM racers WHERE COALESCE(is_retired, 0) = 0 ORDER BY name ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
$league = (string)getSetting($pdo, 'league_name', 'Kartfolio');
$santa = (getSeasonRules($pdo, getCurrentSeasonNumber())['scoring_system'] ?? '') === 'secret_santa';

$slips = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'issue') {
    verify_csrf();
    $want = array_flip(array_map('intval', (array)($_POST['racer'] ?? [])));
    foreach ($racers as $r) {
        if (!isset($want[(int)$r['id']])) continue;
        $path = $santa ? '/secret-santa' : '/edit-profile/' . (int)$r['id'];
        $slips[] = ['name' => $r['name'], 'code' => profileCodeIssue($pdo, (int)$r['id']), 'url' => siteUrl($path), 'path' => $path];
    }
}

if ($slips): ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Profile codes — <?= htmlspecialchars($league) ?></title>
<style>
    :root { --ink: #1b1b1f; --muted: #5b5b66; --line: #c9c4b8; }
    body { margin: 0; padding: 16px; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: #fff; }
    .bar { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; margin-bottom: 16px; }
    .bar p { margin: 0; color: #9b1c1c; font-weight: 600; }
    .bar button, .bar a { font: inherit; padding: 8px 14px; border-radius: 8px; border: 2px solid var(--ink); background: #fff; color: var(--ink); text-decoration: none; cursor: pointer; }
    .sheet { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 0; }
    .slip { border: 1px dashed var(--line); padding: 14px 14px 12px; display: grid; grid-template-columns: 1fr auto; gap: 4px 12px; align-items: start; break-inside: avoid; page-break-inside: avoid; }
    .slip .league { grid-column: 1 / -1; font-size: 11px; text-transform: uppercase; letter-spacing: 0.06em; color: var(--muted); }
    .slip .name { font-size: 20px; font-weight: 800; }
    .slip .code { font-family: "DM Mono", ui-monospace, Menlo, monospace; font-size: 26px; font-weight: 700; letter-spacing: 0.06em; margin: 2px 0; white-space: nowrap; }
    .slip .use { font-size: 11px; color: var(--muted); line-height: 1.35; }
    .slip img { grid-row: 2 / span 3; grid-column: 2; width: 84px; height: 84px; }
    @media print { .bar { display: none; } body { padding: 0; } @page { margin: 10mm; } }
</style>
</head>
<body>
<div class="bar">
    <p>These codes are shown once. Print this page now; reloading it will not bring them back.</p>
    <button type="button" onclick="window.print()">🖨️ Print</button>
    <a href="/admin/racers">Back to racers</a>
</div>
<div class="sheet">
<?php foreach ($slips as $s): ?>
    <div class="slip">
        <div class="league"><?= htmlspecialchars($league) ?> · your profile code</div>
        <div class="name"><?= htmlspecialchars($s['name']) ?></div>
        <img src="https://api.qrserver.com/v1/create-qr-code/?size=168x168&margin=0&data=<?= rawurlencode($s['url']) ?>" alt="QR code for <?= htmlspecialchars($s['path']) ?>">
        <div class="code"><?= htmlspecialchars($s['code']) ?></div>
        <div class="use"><?= $santa ? 'Open your Secret Santa present, ' : '' ?>edit your nickname and catchphrase, and use the OMK Exchange. Keep it to yourself; ask for a new one if it gets out.</div>
    </div>
<?php endforeach; ?>
</div>
</body>
</html>
<?php exit; endif;

$pageTitle = 'Profile code slips — Admin';
$extraCss  = '<link rel="stylesheet" href="/assets/css/admin.css">';
include __DIR__ . '/../../private/templates/header.php';
$missing = count(array_filter($racers, fn($r) => (string)$r['profile_code_hash'] === ''));
?>
<div class="container">
    <div class="admin-page-header">
        <h1>🔑 Profile code slips</h1>
        <p class="admin-page-sub"><?= $missing ?> of <?= count($racers) ?> active racers have no profile code<?= $santa ? '. They need one to open their Secret Santa present' : '' ?>.</p>
    </div>
    <section class="audit-section">
        <p class="audit-blurb">Ticked: everyone without a code. Ticking someone who already has one gives them a new code and cancels the old one. The next page shows the codes once, as slips to print and cut out. Each has a QR code to <?= $santa ? 'the Secret Santa page' : 'their own profile' ?>; the code itself is never in the QR.</p>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="issue">
            <div class="slips-pool">
                <?php foreach ($racers as $r): $has = (string)$r['profile_code_hash'] !== ''; ?>
                    <label><input type="checkbox" name="racer[]" value="<?= (int)$r['id'] ?>" <?= $has ? '' : 'checked' ?>> <?= htmlspecialchars($r['name']) ?><?= $has ? ' <small>(has one)</small>' : '' ?></label>
                <?php endforeach; ?>
            </div>
            <button type="submit" class="btn btn-primary" onclick="return confirm('Issue these codes? Anyone ticked who already has a code gets a new one, and the old one stops working.');">🔑 Issue codes and print slips</button>
        </form>
    </section>
</div>
<style>
.slips-pool { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 6px 14px; margin: 10px 0 16px; }
.slips-pool label { display: flex; gap: 8px; align-items: center; }
.slips-pool small { color: #888; }
</style>
<?php include __DIR__ . '/../../private/templates/footer.php'; ?>
