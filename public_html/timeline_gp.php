<?php
require_once __DIR__ . '/../private/includes/prose.php';
/**
 * Single-GP detail page — /timeline/<gpid>
 *
 * One Grand Prix in full: results table, Elo deltas, cup link, MONSTER HUNT
 * role assignments (if applicable), MH Chronicles (if generated), and any
 * news broadcasts that reference this GPID in their linked_gpids field.
 *
 * Path: /cdnmk/public_html/timeline_gp.php
 */

require_once __DIR__ . '/../private/includes/db.php';
require_once __DIR__ . '/../private/includes/gp_logic.php';
require_once __DIR__ . '/../private/includes/mk_data.php';
require_once __DIR__ . '/../private/includes/elo_engine.php';
require_once __DIR__ . '/../private/includes/settings.php';
require_once __DIR__ . '/../private/includes/session.php';
require_once __DIR__ . '/../private/includes/csrf.php';
require_once __DIR__ . '/../private/includes/throttle.php';
if (session_status() === PHP_SESSION_NONE) kartfolioSessionStart();

$gpid = trim((string)($_GET['gp'] ?? ''));

if ($gpid === '' || !preg_match('/^s[0-9]+gp[0-9]+$/', $gpid)) {
    http_response_code(404);
    $pageTitle = "Unknown GP — Kartfolio";
    include __DIR__ . '/../private/templates/header.php';
    echo '<div class="stats-container"><h1>🏁 Unknown GP</h1>';
    echo '<p>No GP matches "<code>' . htmlspecialchars($gpid) . '</code>". ';
    echo '<a href="/timeline">Back to timeline</a>.</p></div>';
    include __DIR__ . '/../private/templates/footer.php';
    exit;
}

$seasonId = substr($gpid, 0, 3);

// ── Verify GP exists ────────────────────────────────────────────────────
$existsStmt = $pdo->prepare("SELECT COUNT(*) FROM results WHERE gpid = ?");
$existsStmt->execute([$gpid]);
if ((int)$existsStmt->fetchColumn() === 0) {
    http_response_code(404);
    $pageTitle = "Unknown GP — Kartfolio";
    include __DIR__ . '/../private/templates/header.php';
    echo '<div class="stats-container"><h1>🏁 No results for that GP</h1>';
    echo '<p>GPID <code>' . htmlspecialchars($gpid) . '</code> has no results recorded. ';
    echo '<a href="/timeline">Back to timeline</a>.</p></div>';
    include __DIR__ . '/../private/templates/footer.php';
    exit;
}

// ── "This looks wrong" ───────────────────────────────────
// Anyone can flag a result; it lands on /admin/audit and nowhere else. The note
// is never shown publicly and never reaches a broadcast. Stored with newlines and
// control characters collapsed, as every other public text box here is.
$flagged = isset($_GET['flagged']);
$flagError = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'flag_result') {
    verify_csrf();
    $note = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($_POST['note'] ?? '')));
    if ($note === '') {
        $flagError = 'Say what looks wrong, so we know what to check.';
    } elseif (!throttleAllow($pdo, 'result_flag', 5, 10)) {
        $flagError = "That's a lot of flags in a short time. Try again in a few minutes.";
    } else {
        $pdo->prepare("INSERT INTO result_flags (gpid, note) VALUES (?, ?)")->execute([$gpid, mb_substr($note, 0, 500)]);
        header('Location: /timeline/' . rawurlencode($gpid) . '?flagged=1#flag', true, 303);
        exit;
    }
}

// ── 1. GP-level header info ────────────────────────────────────────────
$headerStmt = $pdo->prepare("
    SELECT cup_name, MIN(race_date) AS race_date, COUNT(*) AS racer_count,
           MAX(gp_points) AS top_score, SUM(is_lol) AS total_lols
    FROM results WHERE gpid = ?
");
$headerStmt->execute([$gpid]);
$gpHeader = $headerStmt->fetch(PDO::FETCH_ASSOC);

$seasonInfo = $pdo->prepare("SELECT season_name, scoring_system FROM season_meta WHERE season_id = ?");
$seasonInfo->execute([$seasonId]);
$season = $seasonInfo->fetch(PDO::FETCH_ASSOC) ?: ['season_name' => $seasonId, 'scoring_system' => 'average_attendance'];

$scoringDef = getScoringSystemDef($season['scoring_system']);
$cupEmoji   = $gpHeader['cup_name'] ? getMKCupEmoji($gpHeader['cup_name']) : '🏁';
$cupSlug    = $gpHeader['cup_name'] ? getMKCupSlug($gpHeader['cup_name']) : null;
// A cup sponsored when this GP was raced says so, for good (OMK Exchange).
$gpCupSponsor = null;
if ($gpHeader['cup_name'] && moduleEnabled($pdo, 'omk')) {
    require_once __DIR__ . '/../private/includes/omk.php';
    $gpCupSponsor = omkCupSponsorAt($pdo, (string)$gpHeader['cup_name'], (string)$gpHeader['race_date']);
}

// ── 2. Full results in finishing order ─────────────────────────────────
$resStmt = $pdo->prepare("
    SELECT res.id AS result_id, res.rank, res.gp_points, res.character_used, res.kart_setup,
           res.is_lol, res.is_monster, r.id AS racer_id, r.name, r.nickname
    FROM results res
    JOIN racers r ON r.id = res.racer_id
    WHERE res.gpid = ?
    ORDER BY res.rank ASC
");
$resStmt->execute([$gpid]);
$results = $resStmt->fetchAll(PDO::FETCH_ASSOC);

// LOLs somebody has paid to offset. They stay on the record; they just get a tag.
$lolOffsets = [];
if (moduleEnabled($pdo, 'omk')) {
    require_once __DIR__ . '/../private/includes/omk.php';
    $lolOffsets = omkLolOffsets($pdo, $gpid);
}

// ── 3. Elo deltas around this GP ───────────────────────────────────────
// Re-running the full Elo engine to extract per-GP deltas is heavy but
// already cached in elo_engine.php's static memoisation per request.
// gp_changelog is a LIST of {gpid, racers: [{name, change, …}]}. This used
// to index it by gpid and match on racer_id / delta — keys the engine never
// sets — so the column printed "—" on every GP since it was written.
$eloData = calculateAllELORatings($pdo);
$eloDeltas = [];   // racer name => Elo change in this GP
foreach ($eloData['gp_changelog'] ?? [] as $g) {
    if (($g['gpid'] ?? '') !== $gpid) continue;
    foreach ($g['racers'] ?? [] as $r) $eloDeltas[(string)$r['name']] = (float)$r['change'];
    break;
}

// ── 3b. Haunted: how each racer fared against their own ghost ─────────
$hauntOutcome = [];   // racer_id => [kind, text]
if (($season['scoring_system'] ?? '') === 'haunted') {
    $hs = hauntedSeason($pdo, $seasonId, getSeasonRules($pdo, $seasonId));
    $gpDate = substr((string)$gpHeader['race_date'], 0, 10);
    foreach ($results as $row) {
        $rid = (int)$row['racer_id'];
        // The exact line played this GP (a newcomer's ghost moves within a night).
        $line = hauntedLineAt($hs, $rid, $gpid) ?? hauntedLineToday($hs, $rid, $gpDate);
        $ghostSince = $hs['racers'][$rid]['ghost']['seq'] ?? null;
        $hauntOutcome[$rid] = ($ghostSince !== null && $ghostSince < ($hs['gps'][$gpid] ?? 0))
            ? ['ghost', '👻 already a ghost']
            : ['safe', '🕯️ safe · ghost ' . scoreNum($line)];
    }
    foreach ($hs['events'] as $e) {
        if (($e['gpid'] ?? '') !== $gpid) continue;
        $rid = (int)$e['rid'];
        if ($e['type'] === 'debut')  $hauntOutcome[$rid] = ['safe', '✨ debut — the ghost is born at ' . (int)$e['points']];
        if ($e['type'] === 'ghost_coins') $hauntOutcome[$rid] = ['ghost', '👻 ghost beat its line ' . scoreNum($e['line']) . ' · +' . $e['coins'] . ' coin' . ($e['coins'] === 1 ? '' : 's')];
        if ($e['type'] === 'beat')   $hauntOutcome[$rid] = ['beat',  '😈 beat ghost ' . scoreNum($e['line']) . ' · +' . $e['coins'] . ' coin' . ($e['coins'] === 1 ? '' : 's')];
        if ($e['type'] === 'heart')  $hauntOutcome[$rid] = ['heart', '💔 lost a heart · ghost ' . scoreNum($e['line'])];
        if ($e['type'] === 'haunted') {
            $who = racerNamesMap($pdo)[$e['by']] ?? 'a ghost';
            // Can stack with a heart lost to their own ghost in the same GP.
            $hauntOutcome[$rid] = ($hauntOutcome[$rid][0] ?? '') === 'heart' && str_starts_with($hauntOutcome[$rid][1], '💔')
                ? ['heart', '💔 lost 2 hearts — own ghost and ' . $who . '’s']
                : ['heart', '🫥 ' . $who . '’s ghost took a heart'];
        }
        if ($e['type'] === 'died')   $hauntOutcome[$rid] = ['heart', '💀 last heart' . (!empty($e['by']) ? ' — to ' . (racerNamesMap($pdo)[$e['by']] ?? 'a ghost') . '’s ghost' : '') . ' — became a ghost'];
    }
}

// ── 3c. What this GP was worth under the season's system, if it says (Slipstream) ──
$gpNotes = [];
try { $gpNotes = scoringGpNotes($pdo, $seasonId, $gpid); }
catch (Throwable $e) { error_log('gp notes: ' . $e->getMessage()); }

// ── 4. Adjacent GPs for prev/next navigation within the season ─────────
$navStmt = $pdo->prepare("
    SELECT DISTINCT gpid FROM results
    WHERE gpid LIKE ? ORDER BY race_date ASC, gpid ASC
");
$navStmt->execute([$seasonId . '%']);
$seasonGpids = $navStmt->fetchAll(PDO::FETCH_COLUMN);
$ix = array_search($gpid, $seasonGpids, true);
$prevGp = $ix > 0 ? $seasonGpids[$ix - 1] : null;
$nextGp = $ix !== false && $ix < count($seasonGpids) - 1 ? $seasonGpids[$ix + 1] : null;

// ── 5. MONSTER HUNT Chronicles (if generated for this GP) ──────────────
$storyStmt = $pdo->prepare("SELECT story_text, generated_at FROM gp_stories WHERE gpid = ?");
$storyStmt->execute([$gpid]);
$mhStory = $storyStmt->fetch(PDO::FETCH_ASSOC) ?: null;

// ── 6. News broadcasts that reference this GP ──────────────────────────
$newsStmt = $pdo->prepare("
    SELECT id, headline, key_quote, program_key, created_at
    FROM recap_archive
    WHERE status = 'published' AND (linked_gpids LIKE ? OR linked_gpids LIKE ? OR linked_gpids LIKE ? OR linked_gpids = ?)
    ORDER BY created_at DESC
");
$pat1 = $gpid;
$pat2 = $gpid . ',%';
$pat3 = '%,' . $gpid;
$pat4 = '%,' . $gpid . ',%';
$newsStmt->execute([$pat1, $pat2, $pat3, $pat4]);
$newsItems = $newsStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = strtoupper($gpid) . " — " . htmlspecialchars($season['season_name']);
$extraCss  = '<link rel="stylesheet" href="/assets/css/pages.css">';
// The link preview: the podium, and the winner's face.
$ogTitle = strtoupper($gpid) . ($gpHeader['cup_name'] ? ' · ' . $gpHeader['cup_name'] . ' Cup' : '');
$ogBits = [];
foreach (array_slice($results, 0, 3) as $i => $r) $ogBits[] = ($i + 1) . '. ' . $r['name'] . ' ' . (int)$r['gp_points'];
$ogDescription = implode(' · ', $ogBits) . ' · ' . date('j M Y', strtotime((string)$gpHeader['race_date']));
require_once __DIR__ . '/../private/includes/assets.php';
$ogImage = previewPortrait($results[0]['character_used'] ?? null);

include __DIR__ . '/../private/templates/header.php';
?>

<div class="stats-container">
    <nav class="breadcrumb">
        <a href="/">← Home</a>
        <span class="breadcrumb-separator">/</span>
        <a href="/timeline?season=<?= htmlspecialchars($seasonId) ?>">Timeline</a>
        <span class="breadcrumb-separator">/</span>
        <span class="breadcrumb-current"><?= strtoupper(htmlspecialchars($gpid)) ?></span>
    </nav>

    <header class="gp-detail-header">
        <div class="gp-detail-cup"><?= $cupEmoji ?></div>
        <div class="gp-detail-info">
            <h1 class="gp-detail-title"><?= strtoupper(htmlspecialchars($gpid)) ?></h1>
            <div class="gp-detail-sub">
                <?php if ($gpHeader['cup_name']): ?>
                    <?php if ($cupSlug): ?>
                        <a href="/cup/<?= htmlspecialchars($cupSlug) ?>"><strong><?= htmlspecialchars($gpHeader['cup_name']) ?> Cup</strong></a><?php if ($gpCupSponsor): ?>, presented by <?= htmlspecialchars($gpCupSponsor['name']) ?> <span class="omk-paid" title="Sponsored at the OMK Exchange">PAID</span><?php endif; ?>
                    <?php else: ?>
                        <strong><?= htmlspecialchars($gpHeader['cup_name']) ?> Cup</strong>
                    <?php endif; ?>
                    ·
                <?php endif; ?>
                <?= $gpHeader['race_date'] ? date('F j, Y', strtotime($gpHeader['race_date'])) : '' ?>
                · <?= (int)$gpHeader['racer_count'] ?> racers
                · Top <?= (int)$gpHeader['top_score'] ?>
                <?php if ((int)$gpHeader['total_lols'] > 0): ?>
                    · <?= (int)$gpHeader['total_lols'] ?> 😂 LOLs
                <?php endif; ?>
            </div>
            <div class="gp-detail-scoring">
                <?= $scoringDef['icon'] ?> <?= htmlspecialchars($season['season_name']) ?>
                · <?= htmlspecialchars(is_callable($scoringDef['name']) ? ($scoringDef['name'])([]) : $scoringDef['name']) ?>
            </div>
        </div>
        <div class="gp-detail-nav">
            <?php if ($prevGp): ?>
                <a href="/timeline/<?= htmlspecialchars($prevGp) ?>" class="gp-nav-btn">← <?= strtoupper(htmlspecialchars($prevGp)) ?></a>
            <?php endif; ?>
            <?php if ($nextGp): ?>
                <a href="/timeline/<?= htmlspecialchars($nextGp) ?>" class="gp-nav-btn"><?= strtoupper(htmlspecialchars($nextGp)) ?> →</a>
            <?php endif; ?>
        </div>
    </header>

    <!-- Results table -->
    <section class="gp-results-section">
        <h2 class="gp-section-h">🏁 Results</h2>
        <table class="gp-results-table">
            <thead>
                <tr>
                    <th>Rank</th>
                    <th>Racer</th>
                    <th>Character / Setup</th>
                    <th class="num">Points</th>
                    <th class="num">Elo Δ</th>
                    <th>Flags</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($results as $row):
                    $eloDelta = $eloDeltas[(string)$row['name']] ?? null;
                    $rowClass = $row['rank'] === 1 ? 'gp-row-gold'
                        : ($row['rank'] === 2 ? 'gp-row-silver'
                        : ($row['rank'] === 3 ? 'gp-row-bronze' : ''));
                ?>
                <tr class="<?= $rowClass ?>">
                    <td class="gp-rank">#<?= (int)$row['rank'] ?></td>
                    <td class="gp-c-racer">
                        <a href="/racer/<?= (int)$row['racer_id'] ?>" class="gp-racer-link">
                            <strong><?= htmlspecialchars($row['name']) ?></strong>
                            <?php if ($row['nickname']): ?>
                                <small>"<?= htmlspecialchars($row['nickname']) ?>"</small>
                            <?php endif; ?>
                        </a>
                    </td>
                    <td class="gp-c-char">
                        <?= htmlspecialchars($row['character_used'] ?: '—') ?>
                        <?php if ($row['kart_setup']): ?>
                            <small class="gp-setup"><?= htmlspecialchars($row['kart_setup']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td class="num gp-c-points"><strong><?= (int)$row['gp_points'] ?></strong></td>
                    <td class="num gp-c-elo">
                        <?php if ($eloDelta !== null):
                            $d = $eloDelta; ?>
                            <span class="elo-delta <?= $d > 0 ? 'pos' : ($d < 0 ? 'neg' : 'zero') ?>">
                                <?= ($d > 0 ? '+' : '') . round($d, 1) ?>
                            </span>
                        <?php else: ?>
                            <span class="elo-delta zero">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="gp-flags">
                        <?php if ($row['is_monster']): ?><span class="flag flag-monster">👹 Monster</span><?php endif; ?>
                        <?php if ($row['is_lol']): ?><?php if (isset($lolOffsets[(int)$row['result_id']])): ?><span class="flag flag-lol flag-offset" title="Paid for at the OMK Exchange. It still happened.">😂 LOL · offset by <?= htmlspecialchars($row['name']) ?></span><?php else: ?><span class="flag flag-lol">😂 LOL</span><?php endif; ?><?php endif; ?>
                        <?php if ((int)$row['gp_points'] === MK_MAX_GP_POINTS): ?><span class="flag flag-perfect">💎 Perfect</span><?php endif; ?>
                        <?php if (isset($hauntOutcome[(int)$row['racer_id']])): [$hk, $ht] = $hauntOutcome[(int)$row['racer_id']]; ?><span class="flag flag-haunt flag-haunt--<?= $hk ?>"><?= htmlspecialchars($ht) ?></span><?php endif; ?>
                        <?php if (isset($gpNotes[(int)$row['racer_id']])): [$nk, $nt] = $gpNotes[(int)$row['racer_id']]; ?><span class="flag flag-note flag-note--<?= htmlspecialchars($nk) ?>"><?= htmlspecialchars($nt) ?></span><?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <details class="gp-flag" id="flag" <?= ($flagged || $flagError) ? 'open' : '' ?>>
            <summary>This looks wrong</summary>
            <?php if ($flagged): ?>
                <p class="gp-flag-done">Thanks. It's on the commissioners' list to check.</p>
            <?php else: ?>
                <form method="POST" action="/timeline/<?= htmlspecialchars($gpid) ?>#flag">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="flag_result">
                    <label for="flag-note">What's wrong with this result?</label>
                    <textarea id="flag-note" name="note" rows="2" maxlength="500" required placeholder="Tom and Tegan's points are the wrong way round"><?= htmlspecialchars((string)($_POST['note'] ?? '')) ?></textarea>
                    <?php if ($flagError): ?><p class="gp-flag-error"><?= htmlspecialchars($flagError) ?></p><?php endif; ?>
                    <button type="submit" class="btn btn-secondary btn-sm">Send to the commissioners</button>
                </form>
            <?php endif; ?>
        </details>
    </section>

    <!-- MH Chronicles -->
    <?php if ($mhStory): ?>
    <section class="gp-story-section">
        <h2 class="gp-section-h">⚔️ MONSTER HUNT Chronicles</h2>
        <p class="gp-section-sub">Generated <?= date('M j, Y', strtotime($mhStory['generated_at'])) ?></p>
        <div class="gp-story-body"><?= lexiconLinkify($pdo, nl2br(htmlspecialchars($mhStory['story_text']))) ?></div>
        <?php /* /stories collects every Chronicle the league has written, and
                 nothing linked to it — this is the page where the subject
                 already is, so it is where the way in belongs. */ ?>
        <p class="gp-story-more"><a href="/stories?season=<?= rawurlencode($seasonId) ?>">Every Chronicle from <?= strtoupper(htmlspecialchars($seasonId)) ?> →</a></p>
    </section>
    <?php endif; ?>

    <!-- News broadcasts referencing this GP -->
    <?php if (!empty($newsItems)): ?>
    <section class="gp-news-section">
        <h2 class="gp-section-h">📻 Broadcasts About This GP</h2>
        <div class="gp-news-list">
            <?php foreach ($newsItems as $n): ?>
                <a href="/view-recap/<?= (int)$n['id'] ?>" class="gp-news-item">
                    <div class="gp-news-headline"><?= htmlspecialchars($n['headline'] ?: 'Untitled broadcast') ?></div>
                    <?php if ($n['key_quote']): ?>
                        <div class="gp-news-quote">"<?= htmlspecialchars($n['key_quote']) ?>"</div>
                    <?php endif; ?>
                    <div class="gp-news-meta">
                        <?= htmlspecialchars($n['program_key']) ?>
                        · <?= date('M j, Y', strtotime($n['created_at'])) ?>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

</div>

<style>
.gp-detail-header {
    display: flex;
    align-items: center;
    gap: 20px;
    padding: 22px 26px;
    background: var(--gray-50);
    border: 2.5px solid var(--dark-bg);
    box-shadow: 4px 4px 0 var(--dark-bg);
    border-radius: 12px;
    margin-bottom: 24px;
    border-left: 6px solid #FFD700;
    flex-wrap: wrap;
}
.gp-detail-cup { font-size: 3.2rem; line-height: 1; }
.gp-detail-info { flex: 1; min-width: 200px; }
.gp-detail-title {
    margin: 0 0 4px 0;
    font-size: 2rem;
    font-weight: 900;
    color: var(--nintendo-red);
    letter-spacing: 1px;
}
.gp-detail-sub { color: var(--gray-700); font-size: 0.95rem; margin-bottom: 6px; }
.gp-detail-sub a { color: var(--nintendo-red); text-decoration: none; }
.gp-detail-sub a:hover { text-decoration: underline; }
.gp-detail-scoring { color: var(--gray-500); font-size: 0.85rem; }
.gp-detail-nav { display: flex; flex-direction: column; gap: 6px; }
.gp-nav-btn {
    background: var(--gray-200);
    color: var(--nintendo-red);
    padding: 6px 14px;
    border-radius: 6px;
    text-decoration: none;
    font-weight: 700;
    font-size: 0.85rem;
    border: 1px solid #333;
    white-space: nowrap;
}
.gp-nav-btn:hover { background: #2a2a2a; }

.gp-section-h {
    color: var(--nintendo-red);
    margin: 28px 0 4px 0;
    font-size: 1.3rem;
    font-weight: 900;
    text-transform: uppercase;
}
.gp-section-sub { color: var(--gray-500); font-size: 0.85rem; margin: 0 0 14px 0; font-style: italic; }

.gp-results-table {
    width: 100%;
    border-collapse: collapse;
    margin-top: 12px;
    background: var(--gray-50);
    border-radius: 8px;
    overflow: hidden;
    color: var(--gray-900);
}
.gp-results-table th, .gp-results-table td {
    padding: 10px 14px;
    text-align: left;
    border-bottom: 1px solid var(--gray-200);
}
.gp-results-table th {
    background: var(--gray-200);
    color: var(--nintendo-red);
    font-size: 0.8rem;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}
.gp-results-table td.num, .gp-results-table th.num { text-align: right; font-variant-numeric: tabular-nums; }
.gp-results-table tr.gp-row-gold   { background: rgba(255, 215, 0, 0.08); }
.gp-results-table tr.gp-row-silver { background: rgba(192, 192, 192, 0.06); }
.gp-results-table tr.gp-row-bronze { background: rgba(205, 127, 50, 0.06); }
.gp-rank {
    font-weight: 900;
    font-style: italic;
    color: var(--nintendo-red);
    font-size: 1.05rem;
}
.gp-row-gold .gp-rank   { color: var(--nintendo-red); }
.gp-row-silver .gp-rank { color: #c0c0c0; }
.gp-row-bronze .gp-rank { color: #cd7f32; }
.gp-racer-link { color: var(--gray-900); text-decoration: none; }
.gp-racer-link:hover { color: var(--nintendo-red); }
.gp-racer-link small { color: var(--gray-500); font-style: italic; margin-left: 4px; }
.gp-setup { display: block; color: var(--gray-500); font-size: 0.75rem; }
.elo-delta { font-weight: 700; }
.elo-delta.pos  { color: #2ebd59; }
.elo-delta.neg  { color: var(--nintendo-red); }
.elo-delta.zero { color: var(--gray-600); }
.gp-flags { display: flex; gap: 4px; flex-wrap: wrap; }
.flag {
    font-size: 0.7rem;
    padding: 2px 6px;
    border-radius: 4px;
    background: #2a2a2a;
    color: var(--gray-700);
    white-space: nowrap;
}
.flag-monster { background: #5a2a8a; color: #fff; }
.flag-lol     { background: #444; color: var(--nintendo-red); }
.flag-offset  { background: #e6f6ec; color: #157347; }
.flag-perfect { background: #2ebd59; color: #fff; }
.flag-haunt--beat  { background: #e8f7ec; color: #14602c; }
.flag-haunt--heart { background: #fde8e8; color: #9b1c1c; }
.flag-haunt--safe, .flag-haunt--ghost { background: #f1efe9; color: #5b5546; }
.flag-note { white-space: normal; }
.flag-note--bonus { background: #e8f7ec; color: #14602c; }
.flag-note--plain { background: #eef3fb; color: #1f4b8f; }
.flag-note--out   { background: #f1efe9; color: #5b5546; }

.gp-story-section {
    background: var(--gray-50);
    border-left: 4px solid #8e44ad;
    border-radius: 8px;
    padding: 18px 22px;
    margin-top: 14px;
}
.gp-story-body { color: var(--gray-700); line-height: 1.6; white-space: pre-wrap; }

.gp-news-list {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
    gap: 12px;
}
.gp-news-item {
    background: var(--gray-50);
    border: 1px solid var(--gray-200);
    border-left: 3px solid #0066cc;
    border-radius: 8px;
    padding: 14px 18px;
    color: var(--gray-900);
    text-decoration: none;
}
.gp-flag { margin-top: 12px; font-size: 0.85rem; color: var(--gray-600); }
.gp-flag summary { cursor: pointer; width: fit-content; }
.gp-flag form { display: flex; flex-direction: column; align-items: flex-start; gap: 8px; margin-top: 10px; max-width: 520px; }
.gp-flag textarea { width: 100%; box-sizing: border-box; font: inherit; padding: 8px 10px; border: 1px solid var(--gray-400); border-radius: 6px; background: var(--gray-50); color: var(--gray-900); }
.gp-flag-done { margin: 8px 0 0; color: var(--success-text); font-weight: 600; }
.gp-flag-error { margin: 0; color: var(--error-text); font-weight: 600; }
.gp-news-item:hover { border-color: var(--nintendo-red); }
.gp-news-headline { font-weight: 900; color: var(--nintendo-red); font-size: 0.95rem; }
.gp-news-quote { color: var(--gray-700); font-size: 0.85rem; font-style: italic; margin-top: 4px; }
.gp-news-meta { color: var(--gray-500); font-size: 0.75rem; margin-top: 6px; }

@media (max-width: 700px) {
    .gp-detail-header { flex-direction: column; align-items: flex-start; }
    .gp-results-table { font-size: 0.85rem; }
    .gp-results-table th, .gp-results-table td { padding: 8px 10px; }
}
/* Phones: a card per racer. The table was 460px wide on a 375px screen and its
   section does not scroll, so the whole page slid sideways. */
@media (max-width: 640px) {
    .gp-results-table, .gp-results-table tbody { display: block; }
    .gp-results-table thead { position: absolute; left: -9999px; }
    .gp-results-table tr { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: 2px 10px; align-items: baseline; padding: 10px 12px; border-bottom: 1px solid var(--gray-200); }
    .gp-results-table tr:last-child { border-bottom: 0; }
    .gp-results-table td { padding: 0; border: 0; min-width: 0; }
    .gp-results-table td.gp-rank     { grid-column: 1; grid-row: 1; }
    .gp-results-table td.gp-c-racer  { grid-column: 2; grid-row: 1; overflow-wrap: anywhere; }
    .gp-results-table td.gp-c-points { grid-column: 3; grid-row: 1; font-size: 1.15rem; }
    .gp-results-table td.gp-c-points::after { content: ' pts'; font-size: 0.7rem; font-weight: 400; color: var(--gray-500); }
    .gp-results-table td.gp-c-char   { grid-column: 2; grid-row: 2; font-size: 0.8rem; color: var(--gray-700); overflow-wrap: anywhere; }
    .gp-results-table td.gp-c-elo    { grid-column: 3; grid-row: 2; font-size: 0.8rem; }
    .gp-results-table td.gp-c-elo::before { content: 'Elo '; color: var(--gray-500); }
    .gp-results-table td.gp-flags    { grid-column: 1 / -1; grid-row: 3; }
    .gp-results-table .flag { white-space: normal; }
    .gp-setup { display: inline; }
}
</style>

<?php include __DIR__ . '/../private/templates/footer.php'; ?>
