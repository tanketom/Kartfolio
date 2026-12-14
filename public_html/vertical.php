<?php
/**
 * Ghost Screen (Vertical) - Component Mirror Edition
 * Style: Rounded index.php racer-cards | Layout: 2048x2560 Edge-to-Edge
 * Background: Transparent
 */
require_once __DIR__ . '/../private/includes/db.php';
require_once __DIR__ . '/../private/includes/gp_logic.php';
require_once __DIR__ . '/../private/includes/badges.php';
require_once __DIR__ . '/../private/includes/leaderboard.php';
require_once __DIR__ . '/../private/includes/settings.php';
require_once __DIR__ . '/../private/includes/assets.php';

$seasonId = getCurrentSeasonNumber();
santaSyncIfNeeded($pdo, $seasonId);   // Secret Santa: seal presents earned since (no-op otherwise)
if (isTeamSeason($pdo, $seasonId)) {
    require_once __DIR__ . '/../private/includes/team_season.php';
    teamSeasonSwapIfDue($pdo, $seasonId);   // the halfway swap, on its date, before anything reads the rosters
}
$leagueName = getSetting($pdo, 'league_name', 'Kartfolio League');
$seasonTag = strtoupper($seasonId);

// 1. DATA GATHERING
$rules = getSeasonRules($pdo, $seasonId);

$latestDate       = getLatestRaceDate($pdo, $seasonId);
$previousStandings = calculatePreviousStandings($pdo, $seasonId, $latestDate, $rules);

// One builder for the homepage and every sign: badges rarest-first with the
// ones earned tonight marked and kept, tie notes, Mikkoliiga rank, rank moves.
// A sign that disagrees with the homepage is noticed from across the room.
$standings = leaderboardRows($pdo, $seasonId, 10);
$newTonight = leaderboardNewTonight($pdo, $seasonId);
$scoringSystem = $rules['scoring_system'] ?? 'average_attendance';
$systemName    = getScoringSystemInfo($pdo, $seasonId)['name'] ?? 'GPScore™';
$isTerritory   = ($scoringSystem === 'territory');
$ttMap = $isTerritory ? territoryMapPayload($pdo, $seasonId) : null;

// Systems with their own panel in the map's slot: Kart Bingo's card wall and
// The Price Is Right's price board. Everything they need comes from the season
// cache; the standings below shrink to five like on Territory seasons.
$signPanel = in_array($scoringSystem, ['kart_bingo', 'price_is_right', 'slipstream', 'secret_santa'], true) ? $scoringSystem : null;
// A team season's panel is the team table, once there are teams to show.
$signTeams = isTeamSeason($pdo, $seasonId) ? getTeamStandings($pdo, $seasonId) : [];
if ($signTeams) $signPanel = 'teams';
// The league's birthday (anniversary.php) takes the slot every other minute when the
// season has its own panel or map, and every minute when it has none. The sign
// reloads each minute, so the room sees both. ?anniversary=1 shows it now.
require_once __DIR__ . '/../private/includes/anniversary.php';
$annPreview = isset($_GET['anniversary']);
$annN = leagueAnniversaryToday($pdo, $annPreview);
$anniv = $annN ? leagueAnniversaryFacts($pdo, $annN) : null;
if ($anniv && ($annPreview || (!$signPanel && !$isTerritory) || (int)date('i') % 2 === 0)) {
    $signPanel = 'anniversary';
    $ttMap = null;
}
$leaderboard = array_slice($standings, 0, ($isTerritory || $signPanel) ? 5 : 10);
// The season's banner, except while the birthday panel is up: on the day that is the news.
$sysBanner = $signPanel === 'anniversary' ? null : scoringSystemBanner($pdo, $seasonId);
// The team and birthday panels leave room for four rows, or three while a banner is up.
if (in_array($signPanel, ['teams', 'anniversary'], true)) $leaderboard = array_slice($standings, 0, $sysBanner ? 3 : 4);
$racerColour = territoryRacerColors(array_column($standings, 'id'));
$names = racerNamesMap($pdo);

$bingoCards = []; $bingoChasers = [];
if ($signPanel === 'kart_bingo') {
    $withCards = array_values(array_filter($standings, fn($r) => $r['raceCount'] > 0));
    foreach ($withCards as $i => $r) {
        $b = bingoProgress($pdo, (int)$r['id'], $seasonId, $rules) + ['name' => $r['name'], 'id' => (int)$r['id']];
        if ($i < 3) $bingoCards[] = $b; elseif (count($bingoChasers) < 5) $bingoChasers[] = $b;
    }
}
$priceGps = []; $priceLadder = [];
if ($signPanel === 'price_is_right') {
    $pir = priceIsRightSeason($pdo, $seasonId, $rules);
    $cups = []; foreach (seasonGpGroups($pdo, $seasonId) as $gpid => $g) $cups[$gpid] = reset($g)['cup_name'];
    foreach (array_reverse(array_slice($pir['gps'], -3, 3, true), true) as $gpid => $g) $priceGps[] = $g + ['gpid' => $gpid, 'num' => (int)substr($gpid, 5), 'cup' => $cups[$gpid] ?? ''];
    foreach ($standings as $r) { if (!racerQualifies($r['raceCount'], $rules) || count($priceLadder) >= 5) continue; $x = $pir['racers'][(int)$r['id']] ?? null; if ($x) $priceLadder[] = ['name' => $r['name'], 'score' => (int)$x['score'], 'hits' => (int)$x['hits'], 'busts' => (int)$x['busts']]; }
}
/** Card square label, shortened for the sign. */
function signSquareLabel(string $label): string {
    $s = str_replace(['Finish directly behind ', 'Finish ahead of ', 'Finish last of the humans (2+ racing)', 'Post a perfect 60', 'Score between 50 and 55', 'Score exactly ', 'Score under ', 'Three GPs in one night', 'Two podiums in a row', 'Finish ', ' Cup'], ['Behind ', 'Ahead of ', 'Last human', 'A 60', '50–55', 'Exactly ', 'Under ', '3 GPs one night', '2 podiums in a row', '', ' Cup'], $label);
    return $s;
}

// News Ticker Logic
$tickerLines = [];
$newsStmt = $pdo->query("SELECT headline, key_quote FROM recap_archive WHERE status = 'published' ORDER BY pinned DESC, created_at DESC LIMIT 2");
while($row = $newsStmt->fetch()) {
    $tickerLines[] = strtoupper($row['headline']) . ": \"" . $row['key_quote'] . "\"";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Vertical Signage - <?= htmlspecialchars($leagueName) ?></title>
    <link rel="stylesheet" href="<?= assetUrl('/assets/css/global.css') ?>">
    <link rel="stylesheet" href="<?= assetUrl('/assets/css/screen-v.css') ?>">
</head>
<body>

    <div class="signage-container">
        <header class="signage-header">
            <div class="header-title"><?= htmlspecialchars($leagueName) ?> Mario Kart League</div>
            <div class="header-season"><?= $seasonTag ?></div>
        </header>

        

        <?php if ($ttMap): ?>
        <div class="tt-map-card tt-map-card--signage">
            <canvas id="tt-map" data-layout="portrait" aria-label="Territory map: who holds each cup"></canvas>
            <div class="tt-overlay" id="tt-overlay"></div>
        </div>
        <script id="tt-data" type="application/json"><?= json_encode($ttMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
        <script src="<?= assetUrl('/assets/js/overworld.js') ?>"></script>
        <script src="<?= assetUrl('/assets/js/territory_map.js') ?>"></script>
        <?php endif; ?>

        <?php if ($signPanel === 'anniversary'): $ag = $anniv['gp']; ?>
        <section class="sign-panel sign-panel--anniv">
            <div class="sp-title"><h3>🎂 Year <?= (int)$anniv['number'] ?></h3><span>happy <?= htmlspecialchars(leagueAnniversaryLabel($anniv['number'])) ?></span></div>
            <div class="sa-first">
                <div class="sa-first-head"><small><?= date('j F Y', strtotime($anniv['first'])) ?> · the first Grand Prix</small><b><?= htmlspecialchars($ag['cup']) ?> Cup</b></div>
                <?php foreach (array_slice($ag['rows'], 0, 4) as $i => [$an, $ap]): ?>
                <div class="sa-row<?= $i === 0 ? ' sa-row--win' : '' ?>"><span><?= $i === 0 ? '👑 ' : '' ?><?= htmlspecialchars($an) ?></span><b><?= (int)$ap ?></b></div>
                <?php endforeach; ?>
            </div>
            <div class="sa-nums">
                <div><b><?= number_format($anniv['gps']) ?></b><span>Grand Prix</span></div>
                <div><b><?= number_format($anniv['races']) ?></b><span>races</span></div>
                <div><b><?= number_format($anniv['racers']) ?></b><span>racers</span></div>
            </div>
            <div class="sp-hint"><?= count($anniv['night']['racers']) ?> racers raced <?= (int)$anniv['night']['gps'] ?> GPs on night one<?= $anniv['busiest'] ? '. Busiest this year: ' . htmlspecialchars($anniv['busiest'][0]) . ', ' . (int)$anniv['busiest'][1] . ' GPs' : '' ?>.<?= $anniv['still'] ? ' Still racing from night one: ' . htmlspecialchars(implode(', ', $anniv['still'])) . '.' : '' ?></div>
        </section>
        <?php elseif ($signPanel === 'teams'):
            $rc = rollCallSeason($pdo, $seasonId, $rules);
            $thisWeek = rollCallWeekOf(date('Y-m-d'));
            $careerAvg = hauntedGhostBase($pdo, $seasonId)['per']; ?>
        <section class="sign-panel sign-panel--teams">
            <div class="sp-title"><h3><?= htmlspecialchars(getScoringSystemInfo($pdo, $seasonId)['icon'] . ' ' . $systemName) ?></h3><span>this week so far</span></div>
            <?php foreach ($signTeams as $i => $t): ?>
            <div class="sp-team" style="--team-color: <?= htmlspecialchars($t['color']) ?>">
                <div class="sp-team-head">
                    <span class="sp-team-rank"><?= (int)$t['rank'] ?></span>
                    <span class="sp-team-name"><?= htmlspecialchars($t['name']) ?></span>
                    <span class="sp-team-score"><?= (int)$t['score'] ?></span>
                </div>
                <div class="sp-team-members">
                    <?php foreach ($t['members'] as $rid => $mname):
                        $w = $rc['racers'][$rid]['by_week'][$thisWeek] ?? null;
                        $num = $rc['racers'][$rid]['number'] ?? $careerAvg[$rid] ?? null; ?>
                    <span class="sp-team-member <?= $w ? ($w['beat'] ? 'is-beat' : 'is-in') : '' ?>"><?= $w ? ($w['beat'] ? '⭐ ' : '✓ ') : '' ?><?= htmlspecialchars($mname) ?><small><?= $num === null ? 'new' : number_format((float)$num, 1) ?></small></span>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
            <div class="sp-hint">✓ raced this week: <?= (int)$rc['knobs']['show'] ?> point. ⭐ beat their number: <?= (int)$rc['knobs']['beat'] ?> points. The number beside each name is theirs to beat.</div>
        </section>
        <?php elseif ($signPanel === 'secret_santa'):
            // Everyone under the tree: open presents first (biggest first), then wrapped, then not earned yet.
            $snPresents = santaPresents($pdo, $seasonId);
            $snOver = santaSeasonOver($rules);
            $snPeople = array_unique(array_merge(array_keys(santaDraw($pdo, $seasonId)), array_keys($snPresents)));
            $snState = fn($rid) => !isset($snPresents[$rid]) ? 2 : (($snOver || !empty($snPresents[$rid]['opened_at'])) ? 0 : 1);
            usort($snPeople, fn($a, $b) => ($snState($a) <=> $snState($b)) ?: ((int)($snPresents[$b]['value'] ?? 0) <=> (int)($snPresents[$a]['value'] ?? 0)) ?: strcmp($names[$a] ?? '', $names[$b] ?? ''));
            $snShown = array_slice($snPeople, 0, 16);
            $snCount = [0, 0, 0]; foreach ($snPeople as $rid) $snCount[$snState($rid)]++; ?>
        <section class="sign-panel sign-panel--santa">
            <div class="sp-title"><h3>🎁 Secret Santa</h3><span><?= $snCount[0] ?> opened · <?= $snCount[1] ?> wrapped</span></div>
            <?php if (!$snShown): ?>
                <p class="sp-empty">The presents go under the tree when the draw is made.</p>
            <?php else: ?>
            <div class="sp-santa">
                <?php foreach ($snShown as $rid): $st = $snState($rid); ?>
                <div class="sp-gift sp-gift--<?= ['open', 'wrapped', 'none'][$st] ?>">
                    <span class="b"><?= $st === 0 ? (int)$snPresents[$rid]['value'] : ($st === 1 ? '🎁' : '·') ?></span>
                    <span class="n"><?= htmlspecialchars($names[$rid] ?? '') ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="sp-hint">Race once and your present from your Secret Santa is sealed. It counts once you open it at /secret-santa: your best <?= santaKnobs((array)$rules)['best_n'] ?> GPs plus the present<?= count($snPeople) > count($snShown) ? '. ' . (count($snPeople) - count($snShown)) . ' more under the tree' : '' ?>.</div>
        </section>
        <?php elseif ($signPanel === 'slipstream'):
            // The table as it froze on Monday: anyone above you on it is worth more to you all week.
            $ssBoard = slipstreamWeekBoard(slipstreamSeason($pdo, $seasonId, (array)$rules), date('Y-m-d'));
            $ssBonus = slipstreamKnobs((array)$rules)['bonus'];
            $ssRows  = array_slice($ssBoard['rows'], 0, 9); ?>
        <section class="sign-panel sign-panel--slip">
            <div class="sp-title"><h3>💨 Slipstream</h3><span><?= $ssBoard['seed'] ? 'week one: last season’s order' : 'the table on Monday ' . date('j M', strtotime($ssBoard['monday'])) ?></span></div>
            <?php if (!$ssRows): ?>
                <p class="sp-empty">The table is set with the first result of the season.</p>
            <?php else: ?>
            <div class="sp-slip">
                <?php foreach ($ssRows as $r): ?>
                <div class="sp-slip-row<?= $r['place'] === 1 ? ' is-top' : '' ?><?= $r['week'] === null ? ' is-idle' : '' ?>">
                    <span class="r"><?= $r['place'] ?? '–' ?></span>
                    <span class="n"><span class="sp-dot" style="background:<?= $racerColour[$r['id']] ?? '#999' ?>"></span><?= htmlspecialchars($names[$r['id']] ?? '') ?></span>
                    <span class="v"><?= $r['value'] === null ? '–' : ($ssBoard['seed'] ? ordinal((int)$r['value']) : htmlspecialchars(scoreNum($r['value']))) ?></span>
                    <span class="sp-pips"><?php for ($i = 0; $i < SLIPSTREAM_GPS_PER_WEEK; $i++): ?><i class="<?= $i < $r['counted'] ? 'on' : '' ?>"></i><?php endfor; ?></span>
                    <span class="w"><?= $r['week'] === null ? '' : '+' . htmlspecialchars(scoreNum($r['week'])) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="sp-hint">Finish ahead of anyone above you on this table: <?= htmlspecialchars(scoreNum(1 + $ssBonus)) ?> points instead of 1. It stays as it is until Monday. Green boxes are GPs counted this week, best <?= SLIPSTREAM_GPS_PER_WEEK ?> count<?= count($ssBoard['rows']) > count($ssRows) ? '. ' . (count($ssBoard['rows']) - count($ssRows)) . ' more racers are further down' : '' ?>.</div>
        </section>
        <?php elseif ($signPanel === 'kart_bingo'): ?>
        <section class="sign-panel">
            <div class="sp-title"><h3>🎱 Kart Bingo</h3><span><?= (int)($rules['bg_line_pts'] ?? 100) ?> a line · <?= (int)($rules['bg_card_pts'] ?? 500) ?> the card</span></div>
            <?php if (!$bingoCards): ?>
                <p class="sp-empty">Cards are dealt with the first result of the season.</p>
            <?php else: ?>
            <div class="sp-wall">
                <?php $best = max(array_column($bingoCards, 'done')); foreach ($bingoCards as $b): ?>
                <div class="sp-card<?= $b['done'] === $best && $best > 0 ? ' sp-card--hot' : '' ?>">
                    <div class="sp-card-head"><b><span class="sp-dot" style="background:<?= $racerColour[$b['id']] ?? '#999' ?>"></span><?= htmlspecialchars($b['name']) ?></b><i><?= $b['lines'] ?> line<?= $b['lines'] === 1 ? '' : 's' ?></i></div>
                    <div class="sp-grid"><?php foreach ($b['card'] as $sq): ?><div class="sp-sq<?= $sq['done'] ? ' on' : '' ?>"><?= htmlspecialchars(signSquareLabel($sq['label'])) ?></div><?php endforeach; ?></div>
                    <div class="sp-card-foot"><?= $b['done'] ?> / 9<?= $b['full'] ? ' · FULL CARD' : '' ?></div>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="sp-chase">
                <?php foreach ($bingoChasers as $b): ?>
                <div class="sp-chase-row"><b><span class="sp-dot" style="background:<?= $racerColour[$b['id']] ?? '#999' ?>"></span><?= htmlspecialchars($b['name']) ?></b><span class="sp-pips"><?php foreach ($b['card'] as $sq): ?><i class="<?= $sq['done'] ? 'on' : '' ?>"></i><?php endforeach; ?></span><em><?= $b['lines'] ?> line<?= $b['lines'] === 1 ? '' : 's' ?> · <?= $b['done'] ?>/9</em></div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </section>
        <?php elseif ($signPanel === 'price_is_right'): ?>
        <section class="sign-panel sign-panel--price">
            <div class="sp-title"><h3>🏷️ The Price Is Right</h3><span>closest under the <?= ($rules['pir_target'] ?? 'median') === 'mean' ? 'mean' : 'median' ?> wins</span></div>
            <?php if (!$priceGps): ?>
                <div class="sp-hero"><div class="sp-tag"><small>GP 1</small><b>??</b><span class="sp-cup">revealed when the last human finishes</span></div></div>
            <?php else: $hero = array_shift($priceGps); ?>
            <div class="sp-hero">
                <div class="sp-tag"><small>GP <?= $hero['num'] ?></small><b><?= rtrim(rtrim(number_format($hero['target'], 1), '0'), '.') ?></b><span class="sp-cup"><?= htmlspecialchars($hero['cup']) ?> Cup</span></div>
                <div class="sp-bids" style="grid-template-columns: repeat(<?= max(2, min(4, count($hero['bids']))) ?>, 1fr)">
                    <?php foreach (array_slice($hero['bids'], 0, 4) as $bd): ?>
                    <div class="sp-bid<?= $bd['over'] ? ' over' : ($bd['rank'] === 1 ? ' win' : '') ?>"><span class="n"><?= htmlspecialchars($names[$bd['rid']] ?? '') ?></span><span class="pts"><?= $bd['pts'] ?></span><span class="lad"><?= $bd['over'] ? 'over by ' . rtrim(rtrim(number_format($bd['gap'], 1), '0'), '.') : ($bd['rank'] === 1 ? 'on the nose' : ordinal($bd['rank'])) ?> · <?= $bd['ladder'] ?></span></div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="sp-prev">
                <?php foreach ($priceGps as $g): ?>
                <div class="sp-prev-row"><span class="t"><small>GP <?= $g['num'] ?></small><?= rtrim(rtrim(number_format($g['target'], 1), '0'), '.') ?> · <?= htmlspecialchars($g['cup']) ?></span><span class="b"><?php foreach ($g['bids'] as $bd): ?><?= $bd['over'] ? '<s>' : ($bd['rank'] === 1 ? '<span class="w">' : '<span>') ?><?= htmlspecialchars($names[$bd['rid']] ?? '') ?> <?= $bd['pts'] ?><?= $bd['over'] ? '</s>' : '</span>' ?><?php endforeach; ?></span></div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if ($priceLadder): ?>
            <div class="sp-ladder">
                <?php foreach ($priceLadder as $i => $l): ?><div><span class="r"><?= $i + 1 ?></span><span class="n"><?= htmlspecialchars($l['name']) ?></span><span class="m"><?= $l['score'] ?></span><small><?= $l['hits'] ?> on the nose · <?= $l['busts'] ?> over</small></div><?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="sp-hint">A GP pays <?= implode(' · ', array_slice(MK_POINTS_SCALE, 0, 4)) ?> down the Mario Kart ladder. Best <?= (int)($rules['pir_best_n'] ?? 15) ?> GPs count. The price is revealed when the last human finishes.</div>
        </section>
        <?php endif; ?>

        <?php /* The season's own announcement (Haunted: the last one standing) —
                 the same scoringSystemBanner() the homepage prints. */
              if ($sysBanner): ?>
        <section class="sign-crown">
            <span class="sign-crown-icon"><?= htmlspecialchars($sysBanner['icon']) ?></span>
            <div class="sign-crown-body">
                <b><?= htmlspecialchars($sysBanner['title']) ?></b>
                <span><?= htmlspecialchars($sysBanner['text']) ?></span>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($newTonight): ?>
        <section class="sign-tonight">
            <span class="sign-tonight-label">Earned tonight</span>
            <div class="sign-tonight-items">
                <?php foreach (array_slice($newTonight, 0, 6) as $n): ?>
                    <span class="sign-tonight-item"><span class="sign-tonight-icon"><?= $n['icon'] ?></span><b><?= htmlspecialchars($n['name']) ?></b><em><?= htmlspecialchars($n['title']) ?></em></span>
                <?php endforeach; ?>
                <?php if (count($newTonight) > 6): ?><span class="sign-tonight-more">+<?= count($newTonight) - 6 ?> more</span><?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php /* Nine or ten rows leave each card under 210px, which the roomy
                 type overflows — the sign drops to a compact scale there. */ ?>
        <main class="signage-main<?= count($leaderboard) >= 9 ? ' signage-main--dense' : '' ?>">
            <?php foreach ($leaderboard as $idx => $row):
                $rank = $row['rank'];
                $isQualifying = $row['qualifies'];
                $rankClass = ($isQualifying && $rank <= 3) ? ['gold', 'silver', 'bronze'][$rank-1] : "";
            ?>
            <div class="racer-card <?= $rankClass ?> <?= !$isQualifying ? 'racer-ineligible' : '' ?>">
                <div class="rank-number">
                    <?= $isQualifying ? "#$rank" : "--" ?>
                    <?php if (isset($row['rank_change'])): ?>
                        <?php if ($row['rank_change'] > 0): ?>
                            <span class="rank-up">↑<?= $row['rank_change'] ?></span>
                        <?php elseif ($row['rank_change'] < 0): ?>
                            <span class="rank-down">↓<?= abs($row['rank_change']) ?></span>
                        <?php else: ?>
                            <span class="rank-same">–</span>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
                
                <div class="racer-portrait">
                    <img src="/assets/img/<?= htmlspecialchars($row['char']) ?>.png" onerror="this.src='/assets/img/Mii.png'">
                </div>

                <div class="racer-info">
                    <div class="racer-name-row">
                        <div class="racer-name<?= omkPlateClass($row['plate'] ?? null) ?>"><?= htmlspecialchars($row['name']) ?><?= omkPlateTag($row['plate'] ?? null) ?></div><?php if (!empty($row['team'])): ?><span class="racer-team-dot" style="background:<?= htmlspecialchars($row['team']['color']) ?>" title="<?= htmlspecialchars($row['team']['name']) ?>"></span><?php endif; ?>
                        <?php if (!empty($row['tie'])): ?><span class="rank-tie" title="<?= htmlspecialchars($row['tie']) ?>">TIE</span><?php endif; ?>
                        <?php if (!empty($row['mikko'])): ?>
                            <span class="mikko-leaderboard-badge">🌟 #<?= (int)$row['mikko']['rank'] ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($row['badges'])): ?>
                    <div class="badge-container badge-container--below">
                        <?php foreach ($row['badges'] as $badge): ?>
                            <span class="badge-icon<?= !empty($badge['is_new']) ? ' badge-icon--new' : '' ?>" title="<?= htmlspecialchars($badge['title']) ?>"><?= $badge['icon'] ?></span>
                        <?php endforeach; ?>
                        <?php if (!empty($row['badge_overflow'])): ?><span class="badge-more">+<?= (int)$row['badge_overflow'] ?></span><?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <div class="racer-stat-label">
                        <?= $row['raceCount'] ?> GP<?= $row['raceCount'] > 1 ? 's' : '' ?> Raced
                        <?= !$isQualifying ? '• Ineligible' : '• ' . htmlspecialchars($systemName) . ' Active' ?>
                    </div>
                </div>

                <div class="racer-score">
                    <?php if (!empty($row['display'])): ?>
                        <span class="score-display"><?= htmlspecialchars($row['display']) ?></span>
                    <?php elseif (($rules['scoring_system'] ?? '') === 'top_12_unique'): ?>
                        <?= (int)$row['score'] ?>
                        <div class="cup-completion"><?= $row['cupsCounted'] ?? 0 ?> of 12 cups counted</div>
                    <?php else: ?>
                        <?= htmlspecialchars($row['score_text']) ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </main>

        <footer class="signage-footer">
            <div class="news-ticker-wrap">
                <div class="ticker-label">LIVE</div>
                <div class="ticker-content">
                    <div class="ticker-move">
                        <?php foreach (array_merge($tickerLines, $tickerLines) as $line): ?>
                            <span class="ticker-item"><?= htmlspecialchars($line) ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </footer>
    </div>

    <script>
        setTimeout(() => { location.reload(); }, 60000);
    </script>
</body>
</html>