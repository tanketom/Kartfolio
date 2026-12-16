<?php
/**
 * Kartfolio checks — the executable half of CLAUDE.md's test checklist.
 * Run through bin/check.sh (which also lints and builds the fixture).
 *
 *   php bin/check.php /path/to/fixture.db
 *
 * Fails (exit 1) on: any PHP warning/notice/deprecation while rendering a
 * page, a page that fatals, a badge icon used twice, a registry entry missing
 * its calculate/breakdown/tooltip, a replay helper that disagrees with its
 * live calculator, a map stop count that isn't the cup count, or db.php
 * costing more than its steady-state statements per request.
 */
declare(strict_types=1);
$db = $argv[1] ?? '';
if ($db === '' || !is_file($db)) { fwrite(STDERR, "usage: php bin/check.php <fixture.db>\n"); exit(2); }
putenv("KARTFOLIO_DB=$db");
error_reporting(E_ALL);
$root = realpath(__DIR__ . '/..');
$fail = 0; $pass = 0;
$ok = function (string $what, bool $cond, string $detail = '') use (&$fail, &$pass) { if ($cond) { $pass++; echo "  ✓ $what\n"; } else { $fail++; echo "  ✗ $what" . ($detail !== '' ? " — $detail" : '') . "\n"; } };

require "$root/private/includes/db.php";
require "$root/private/includes/gp_logic.php";
require "$root/private/includes/feed.php";
require "$root/private/includes/badges.php";

// ── Roll Call ──
echo "roll call\n";
require_once __DIR__ . '/../private/includes/team_season.php';
require_once __DIR__ . '/../private/includes/card_rendering.php';
$rcK = ['show' => 1, 'beat' => 3, 'swap' => true];
$rcRow = fn($rid, $n, $pts, $date) => ['racer_id' => $rid, 'gpid' => sprintf('s09gp%02d', $n), 'gp_points' => $pts, 'race_date' => $date];
$rc = rollCallFromRows([
    $rcRow(1, 1, 30, '2026-11-05'), $rcRow(1, 2, 50, '2026-11-06'), $rcRow(1, 3, 55, '2026-11-08'),   // veteran on 40: one week, one beat, however many GPs
    $rcRow(1, 4, 40, '2026-11-09'),                                                                    // exactly the number is not a beat, and Monday is a new week
    $rcRow(2, 5, 20, '2026-11-09'), $rcRow(2, 6, 21, '2026-11-10'), $rcRow(2, 7, 10, '2026-11-16'),    // newcomer: debut beats, then own running average
], [1 => 40.0], $rcK);
$ok('a week pays once, however many GPs', $rc['racers'][1]['by_week']['2026-11-02']['pts'] === 3 && $rc['racers'][1]['by_week']['2026-11-02']['gps'] === 3);
$ok('level with your number is not a beat', $rc['racers'][1]['by_week']['2026-11-09']['pts'] === 1);
$ok('a season score is its weeks', $rc['racers'][1]['points'] === 4 && $rc['racers'][1]['weeks'] === 2 && $rc['racers'][1]['beats'] === 1);
$ok("a newcomer's debut is a beat, then their own average", $rc['racers'][2]['by_week']['2026-11-09']['beat'] && !$rc['racers'][2]['by_week']['2026-11-16']['beat'] && abs($rc['racers'][2]['number'] - 17.0) < 0.001);
$ok('the last frame equals the score', $rc['frames']['s09gp07'][2]['score'] === 4.0 && $rc['frames']['s09gp04'][1]['score'] === 4.0);
$ok('the swap is the Monday nearest halfway', rollCallSwapDate(['start_date' => '2026-11-05', 'end_date' => '2026-12-21']) === '2026-11-30' && rollCallSwapDate(['start_date' => '2026-11-05', 'end_date' => '2026-12-27']) === '2026-11-30');
$ok('the swap can be switched off', rollCallSwapDate(['start_date' => '2026-11-05', 'end_date' => '2026-12-21', 'rc_swap' => 0]) === null);
$rcStints = [1 => [['from' => '2026-11-02', 'team' => 7, 'reason' => 'draw'], ['from' => '2026-11-09', 'team' => 8, 'reason' => 'swap']], 2 => [['from' => '2026-11-09', 'team' => 8, 'reason' => 'join']]];
$rcTotals = rollCallTeamTotals($rc, $rcStints, [7, 8]);
$ok('points stay with the team that earned them', $rcTotals[7]['score'] === 3 && $rcTotals[8]['score'] === 1 + 3 + 1);
$ok('a week before the first stint goes to the first team', rollCallTeamInWeek($rcStints[2], '2026-11-02') === 8);
$rcPick = teamSeasonPickSwap([7 => 20, 8 => 9, 9 => 12], [7 => [1 => 9, 2 => 7, 3 => 4], 8 => [4 => 9, 5 => 0], 9 => [6 => 12]], [1 => 'A', 2 => 'B', 3 => 'C', 4 => 'D', 5 => 'E', 6 => 'F']);
$ok("the swap: most-present team's second, least-present team's last", $rcPick === [2, 7, 5, 8]);
// The swap is due on its date, with or without racing that day: a quiet Monday left
// s07's teams as they were. Run on a copy of the fixture in a process of its own,
// because the season caches are per request.
$swapDb = tempnam(sys_get_temp_dir(), 'swap') . '.db';
$pdo->exec("VACUUM INTO " . $pdo->quote($swapDb));
$swapCopy = new PDO('sqlite:' . $swapDb);
$swapCopy->exec("UPDATE season_meta SET status = 'active', end_date = date(start_date, '+200 days') WHERE season_id = 's04'");
$swapCopy->exec("DELETE FROM team_stints WHERE season_id = 's04' AND reason = 'swap'");
$swapDate = rollCallSwapDate(['start_date' => $swapCopy->query("SELECT start_date FROM season_meta WHERE season_id = 's04'")->fetchColumn(), 'end_date' => $swapCopy->query("SELECT end_date FROM season_meta WHERE season_id = 's04'")->fetchColumn()]);
$swapLast = $swapCopy->query("SELECT MAX(date(race_date)) FROM results WHERE gpid LIKE 's04%'")->fetchColumn();
$swapCopy = null;
$swapRun = fn(string $day) => trim((string)shell_exec('KARTFOLIO_DB=' . escapeshellarg($swapDb) . ' KARTFOLIO_CONFIG=' . escapeshellarg(getenv('KARTFOLIO_CONFIG') ?: '/nonexistent') . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require "' . $root . '/private/includes/db.php"; require_once "' . $root . '/private/includes/team_season.php"; teamSeasonSwapIfDue($pdo, "s04", $argv[1]); echo count(rollCallSwapMoves($pdo, "s04"));') . ' ' . escapeshellarg($day) . ' 2>&1'));
$swapBefore = $swapRun(date('Y-m-d', strtotime($swapDate . ' -1 day')));
$swapOn = $swapRun($swapDate);
@unlink($swapDb);
$ok("the halfway swap is made on its date even when nobody has raced since (last GP $swapLast, swap $swapDate)", $swapLast < $swapDate && $swapBefore === '0' && $swapOn === '2', "before: $swapBefore, on the day: $swapOn");
$ok('no swap between level teams', teamSeasonPickSwap([7 => 5, 8 => 5], [7 => [1 => 5], 8 => [2 => 5]], []) === null);
$rcTable = getTeamStandings($pdo, 's04');
$rcSum = 0; foreach (rollCallSeason($pdo, 's04', getSeasonRules($pdo, 's04'))['racers'] as $x) $rcSum += $x['points'];
$ok('every point in the fixture season reached a team', count($rcTable) === 3 && array_sum(array_column($rcTable, 'score')) === $rcSum, array_sum(array_column($rcTable, 'score')) . " of $rcSum");
$ok('nobody who raced is left without a team', !array_diff(array_keys(getSeasonResultsByRacer($pdo, 's04')), array_merge(...array_map(fn($t) => array_keys($t['members']), $rcTable))));

$ok('a draw can come from one season, the last three, or all', teamSeasonRefSeasons($pdo, 's04', 's01') === ['s01'] && teamSeasonRefSeasons($pdo, 's04', 'all') === ['s03', 's02', 's01'] && teamSeasonRefSeasons($pdo, 's04', 'last3') === ['s03', 's02', 's01'] && teamSeasonRefSeasons($pdo, 's03', 'last3') === ['s02', 's01'] && teamSeasonRefSeasons($pdo, 's04', 'nonsense') === []);
$ok('pots from several seasons respect the size asked for', count(array_merge(...teamSeasonPots($pdo, 's04', 'all', 3, 2))) === 6);
$rcEloPots = array_column(array_merge(...teamSeasonPots($pdo, 's04', 'elo', 3, 2)), 'elo');
$rcEloSorted = $rcEloPots; rsort($rcEloSorted);
$ok('pots by Elo run highest first and respect the size asked for', count($rcEloPots) === 6 && $rcEloPots === $rcEloSorted);
$rcEloIds = array_column(array_merge(...teamSeasonPots($pdo, 's02', 'elo', 6, 10)), 'id');
$ok('pots by Elo only hold racers from the seasons before this one', $rcEloIds && !array_diff($rcEloIds, array_keys(getSeasonResultsByRacer($pdo, 's01'))));
$ok('teams level on points share a rank', array_column(teamStandingRanks([['score' => 0], ['score' => 0], ['score' => 0]]), 'rank') === [1, 1, 1] && array_column(teamStandingRanks([['score' => 9], ['score' => 5], ['score' => 5], ['score' => 2]]), 'rank') === [1, 2, 2, 4]);
$rcChamps = teamSeasonChampions($pdo, 's04');
$rcPlace = seasonPlacements($pdo, 's04')['place'];
$ok('every racer on the top team who raced is a champion', $rcChamps && count($rcChamps) === count(array_intersect_key($rcTable[0]['members'], getSeasonResultsByRacer($pdo, 's04'))));
$ok('the champions finish joint first, and the next racer after them', !array_diff_key($rcChamps, array_filter($rcPlace, fn($p) => $p === 1)) && count(array_keys($rcPlace, 1, true)) === count($rcChamps) && (count($rcPlace) === count($rcChamps) || min(array_diff($rcPlace, [1])) === count($rcChamps) + 1));
$ok('the season title holders are the racers, not the team', (seasonTitleHolders($pdo)['s04'] ?? []) === array_values($rcChamps));

echo "team badges\n";
$tbRc = rollCallFromRows([
    // Week 1 (2 Nov): 1, 2, 3 on team 7 all beat. Week 2 (9 Nov): 1 and 2 beat, 3 misses. Week 3 (16 Nov): 1 beats, 4 on team 8 beats.
    $rcRow(1, 1, 50, '2026-11-03'), $rcRow(2, 1, 50, '2026-11-03'), $rcRow(3, 1, 50, '2026-11-03'),
    $rcRow(1, 2, 50, '2026-11-10'), $rcRow(2, 2, 50, '2026-11-10'), $rcRow(3, 2, 10, '2026-11-10'),
    $rcRow(1, 3, 50, '2026-11-17'), $rcRow(4, 3, 50, '2026-11-17'),
    $rcRow(5, 3, 50, '2026-11-17'),                                  // a newcomer's single race, on team 8
    $rcRow(1, 4, 50, '2026-11-24'), $rcRow(6, 4, 10, '2026-11-24'),  // week 4: 1 on team 7 again; 6 raced once and missed, team 8
], [1 => 40.0, 2 => 40.0, 3 => 40.0, 4 => 40.0, 6 => 40.0], $rcK);
$tbStints = [
    1 => [['from' => '2026-11-02', 'team' => 7, 'reason' => 'draw']],
    2 => [['from' => '2026-11-02', 'team' => 7, 'reason' => 'draw']],
    3 => [['from' => '2026-11-02', 'team' => 7, 'reason' => 'draw']],
    4 => [['from' => '2026-11-02', 'team' => 8, 'reason' => 'draw'], ['from' => '2026-11-16', 'team' => 7, 'reason' => 'swap']],
    5 => [['from' => '2026-11-17', 'team' => 7, 'reason' => 'join']],
    6 => [['from' => '2026-11-24', 'team' => 8, 'reason' => 'join']],
];
$tbTable = rollCallTeamTotals($tbRc, $tbStints, [7, 8]);
$tbSorted = [['id' => 7, 'score' => $tbTable[7]['score']], ['id' => 8, 'score' => $tbTable[8]['score']]];
$tbLive = rollCallBadgeFacts($tbRc, $tbStints, $tbSorted, [], false, '2026-11-05');
$ok('mid-season: only Traded and finished Full Houses', isset($tbLive[4]['team_traded']) && !isset($tbLive[1]['team_full_house']) && !isset($tbLive[5]['team_cameo']) && !isset($tbLive[1]['team_present']));
$tbMid = rollCallBadgeFacts($tbRc, $tbStints, $tbSorted, [], false, '2026-11-09');
$ok('Full House lands once the week has ended, for the team that week', isset($tbMid[1]['team_full_house'], $tbMid[2]['team_full_house'], $tbMid[3]['team_full_house']) && !isset($tbMid[5]['team_full_house']) && !isset($tbMid[4]['team_full_house']));
$tbEnd = rollCallBadgeFacts($tbRc, $tbStints, $tbSorted, [1 => 'A', 2 => 'B', 3 => 'C', 4 => 'D', 5 => 'E'], true, '2026-12-01');
$ok('Cameo: one week, beat the number (a newcomer counts, a miss does not)', isset($tbEnd[5]['team_cameo']) && !isset($tbEnd[6]['team_cameo']));
$ok('By the Numbers needs four weeks, all beaten', isset($tbEnd[1]['team_by_the_numbers']) && !isset($tbEnd[2]['team_by_the_numbers']));
$ok('Present is every week anyone raced', isset($tbEnd[1]['team_present']) && !isset($tbEnd[2]['team_present']));
$ok('Top Scorer is the most points, alone', isset($tbEnd[1]['team_top_scorer']) && count(array_filter($tbEnd, fn($b) => isset($b['team_top_scorer']))) === 1);
$ok('Walk-On: joined by racing, on the winning team', isset($tbEnd[5]['team_walk_on']) && !isset($tbEnd[1]['team_walk_on']) && !isset($tbEnd[6]['team_walk_on']));
$tbClose = [['id' => 7, 'score' => 20], ['id' => 8, 'score' => 17]];
$tbTight = rollCallBadgeFacts($tbRc, $tbStints, $tbClose, [1 => 'A'], true, '2026-12-01');
$tbWide  = rollCallBadgeFacts($tbRc, $tbStints, [['id' => 7, 'score' => 20], ['id' => 8, 'score' => 16]], [1 => 'A'], true, '2026-12-01');
$ok('The Decider: final-week points at least the margin', isset($tbTight[1]['team_decider']) && !isset($tbWide[1]['team_decider']));

// ── Slipstream ──
echo "slipstream\n";
$ssRow = fn($rid, $n, $pts, $date) => ['racer_id' => $rid, 'gpid' => sprintf('s09gp%02d', $n), 'gp_points' => $pts, 'race_date' => $date];
$ssSeed = [1 => 1, 2 => 2, 3 => 3];   // last season: 1 won it; racer 4 is new
$ssRows = [
    // Week of Mon 2 Nov: the table is last season's order.
    $ssRow(1, 1, 50, '2026-11-03'), $ssRow(2, 1, 55, '2026-11-03'), $ssRow(3, 1, 40, '2026-11-03'), $ssRow(4, 1, 40, '2026-11-03'),
    $ssRow(1, 2, 60, '2026-11-04'), $ssRow(2, 2, 30, '2026-11-04'),
    $ssRow(1, 3, 60, '2026-11-05'), $ssRow(2, 3, 30, '2026-11-05'),
    $ssRow(1, 4, 60, '2026-11-06'), $ssRow(2, 4, 30, '2026-11-06'),
    $ssRow(1, 5, 60, '2026-11-07'), $ssRow(2, 5, 30, '2026-11-07'),
    // Week of Mon 9 Nov: 1 leads on 4, 2 has 4 too (one GP at 4), 3 and 4 on half a point.
    $ssRow(3, 6, 50, '2026-11-10'), $ssRow(1, 6, 45, '2026-11-10'),
    $ssRow(3, 7, 50, '2026-11-11'), $ssRow(1, 7, 45, '2026-11-11'),
];
$ss = slipstreamFromRows($ssRows, $ssSeed, ['bonus' => 1.0]);
$ssGp1 = fn($rid) => $ss['racers'][$rid]['by_week']['2026-11-02']['list'][0];
$ok('a point per racer beaten, and one more for the racer above you', $ssGp1(2)['base'] == 3 && $ssGp1(2)['bonus'] == 1 && $ssGp1(1)['pts'] == 2);
$ok('level on GP points is half a point each, no bonus', $ssGp1(3)['pts'] == 0.5 && $ssGp1(4)['pts'] == 0.5);
$ok('in week one the table is last season: beating someone unplaced earns no bonus', $ssGp1(1)['beat'][4] === false && $ssGp1(2)['beat'][1] === true);
$ok('only the best ' . SLIPSTREAM_GPS_PER_WEEK . ' GPs of a week count', $ss['racers'][1]['by_week']['2026-11-02']['pts'] == 4.0 && count(array_filter($ss['racers'][1]['by_week']['2026-11-02']['list'], fn($e) => $e['counted'])) === 3, json_encode($ss['racers'][1]['by_week']['2026-11-02']['pts']));
$ssWk2 = $ss['racers'][3]['by_week']['2026-11-09']['list'];
$ok('the table is frozen on Monday: both wins over the leader pay the bonus', $ssWk2[0]['pts'] == 2 && $ssWk2[1]['pts'] == 2 && $ss['tables']['2026-11-09']['order'][1] == 4.0);
$ssShuffled = $ssRows; mt_srand(7); shuffle($ssShuffled);
$ok('the order results are entered in changes nothing', array_map(fn($x) => $x['points'], slipstreamFromRows($ssShuffled, $ssSeed, ['bonus' => 1.0])['racers']) == array_map(fn($x) => $x['points'], $ss['racers']));
$ok('three quarters of the weeks count: 1 of 1, 3 of 4, 6 of 8, 10 of 13', [slipstreamWeeksKept(1), slipstreamWeeksKept(4), slipstreamWeeksKept(8), slipstreamWeeksKept(13)] === [1, 3, 6, 10]);
$ssLong = [];
foreach ([[1, 60, 20], [2, 60, 20], [3, 60, 20], [4, 20, 60]] as $w => [$wkNo, $a, $b]) { $ssLong[] = $ssRow(1, $w + 1, $a, date('Y-m-d', strtotime('2026-11-03 +' . ($w * 7) . ' days'))); $ssLong[] = $ssRow(2, $w + 1, $b, date('Y-m-d', strtotime('2026-11-03 +' . ($w * 7) . ' days'))); }
$ssL = slipstreamFromRows($ssLong, [], ['bonus' => 0.0]);
$ok('the weakest week is dropped once there are four', $ssL['keep'] === 3 && $ssL['racers'][1]['points'] == 3.0 && $ssL['racers'][1]['by_week']['2026-11-23']['kept'] === false && $ssL['racers'][2]['points'] == 1.0);
$ok('with no bonus the score is the plain score', !array_filter($ssL['racers'], fn($x) => $x['points'] != $x['plain']));
$ok('the last replay frame is the final table', !array_filter(array_keys($ss['racers']), fn($rid) => end($ss['frames'])[$rid]['score'] != $ss['racers'][$rid]['points']));
require_once __DIR__ . '/../private/includes/leaderboard.php';
$ssRules = getSeasonRules($pdo, 's05');
$ssLive = slipstreamSeason($pdo, 's05', (array)$ssRules);
$ssBoard = leaderboardRows($pdo, 's05', 0);
$ok('the standings read the engine (fixture s05, ' . count($ssBoard) . ' racers)', $ssBoard && !array_filter($ssBoard, fn($r) => abs((float)$r['score'] - (float)($ssLive['racers'][(int)$r['id']]['points'] ?? 0)) > 1e-9));
$ssIds = array_slice(array_keys($ssLive['racers']), 0, 2);
$ssFig = slipstreamTieFigures($pdo, 's05', $ssIds);
$ssTie = [['id' => $ssIds[0], 'name' => 'A', 'score' => 10.0], ['id' => $ssIds[1], 'name' => 'B', 'score' => 10.0]];
sortStandingsSlipstream($ssTie, $pdo, 's05');
$ssNet = fn($id) => $ssFig[$id]['won'] - $ssFig[$id]['lost'];
$ssWant = $ssNet($ssIds[0]) !== $ssNet($ssIds[1]) ? ($ssNet($ssIds[0]) > $ssNet($ssIds[1]) ? $ssIds[0] : $ssIds[1]) : ($ssFig[$ssIds[0]]['plain'] != $ssFig[$ssIds[1]]['plain'] ? ($ssFig[$ssIds[0]]['plain'] > $ssFig[$ssIds[1]]['plain'] ? $ssIds[0] : $ssIds[1]) : $ssIds[0]);
$ok('level on points: head to head decides, then points without the bonus', $ssTie[0]['id'] === $ssWant && $ssFig[$ssIds[0]]['won'] === $ssFig[$ssIds[1]]['lost']);
$ok('the tie is explained in words', str_starts_with(tieExplainSlipstream($pdo, 's05', $ssRules, $ssTie[0], $ssTie[1]), 'Level on points'));
$ssBoardWk = slipstreamWeekBoard($ss, '2026-11-11');
$ok('the sign shows the frozen table from the top, and the week so far', array_column($ssBoardWk['rows'], 'id') === [1, 2, 3, 4] && $ssBoardWk['rows'][0]['place'] === 1 && $ssBoardWk['rows'][1]['place'] === 1 && $ssBoardWk['rows'][2]['week'] == 4.0 && $ssBoardWk['rows'][2]['counted'] === 2 && $ssBoardWk['rows'][1]['week'] === null, json_encode($ssBoardWk['rows']));
$ok('before the season starts the sign shows last season\'s order', slipstreamWeekBoard(slipstreamFromRows([], $ssSeed, ['bonus' => 1.0]), '2026-11-03')['seed'] === true && array_column(slipstreamWeekBoard(slipstreamFromRows([], $ssSeed, ['bonus' => 1.0]), '2026-11-03')['rows'], 'id') === [1, 2, 3]);
$ssGpid = array_key_last($ssLive['frames']);
$ssNotes = scoringGpNotes($pdo, 's05', $ssGpid);
$ok('the GP page says what each racer took from a GP', count($ssNotes) === count(seasonGpGroups($pdo, 's05')[$ssGpid]) && !array_filter($ssNotes, fn($n) => !in_array($n[0], ['bonus', 'plain', 'out'], true) || !str_starts_with($n[1], '💨')) && scoringGpNotes($pdo, 's01', 's01gp01') === []);
$ok('the bonus setting is clamped to 0–5', slipstreamKnobs(['ss_bonus' => 99])['bonus'] === 5.0 && slipstreamKnobs(['ss_bonus' => -1])['bonus'] === 0.0 && slipstreamKnobs([])['bonus'] === 1.0);

// ── Secret Santa ──
echo "secret santa\n";
$snBad = 0;
for ($i = 0; $i < 300; $i++) { $l = santaDrawLoop(range(1, 3 + $i % 12)); if (!santaLoopValid($l)) $snBad++; }
$ok('300 draws of 3 to 14 racers: always one loop, nobody draws themselves, no two give to each other', $snBad === 0);
$ok('a draw of two is refused (it could only be a pair)', !santaLoopValid([1 => 2, 2 => 1]) && !santaLoopValid(santaLoopFromOrder([1, 2])));
$ok('two loops are not one draw', !santaLoopValid([1 => 2, 2 => 3, 3 => 1, 4 => 5, 5 => 6, 6 => 4]));
$ok('a present is the Santa\'s best GP so far, or their average if that is higher', santaPresentValue([40, 51, 38], 43.4, 40.0) === 51 && santaPresentValue([30], 43.6, 40.0) === 44 && santaPresentValue([], 43.4, 40.0) === 43);
$ok('an OMK present is the league average', santaPresentValue([60], 50.0, 39.6, true) === 40);
$snRow = fn($rid, $n, $pts, $when) => ['racer_id' => $rid, 'gpid' => sprintf('s09gp%02d', $n), 'gp_points' => $pts, 'race_date' => $when];
$snRows = [$snRow(1, 1, 50, '2026-12-16 19:00:00'), $snRow(1, 2, 40, '2026-12-16 19:30:00'), $snRow(1, 3, 45, '2026-12-17 19:00:00'),
           $snRow(1, 4, 30, '2026-12-18 19:00:00'), $snRow(1, 5, 55, '2026-12-19 19:00:00'), $snRow(2, 1, 35, '2026-12-16 19:00:00')];
$snWrapped = santaFromRows($snRows, [1 => ['value' => 48, 'giver' => 3, 'sealed_gpid' => 's09gp01', 'opened_at' => null, 'opened_by' => null]], ['best_n' => 4], false);
$ok('your best 4 GPs count (55, 50, 45, 40)', $snWrapped['racers'][1]['best'] === 190);
$ok('a wrapped present does not count', $snWrapped['racers'][1]['score'] === 190 && $snWrapped['racers'][1]['present']['counts'] === false);
$snOpen = santaFromRows($snRows, [1 => ['value' => 48, 'giver' => 3, 'sealed_gpid' => 's09gp01', 'opened_at' => '2026-12-17 20:00:00', 'opened_by' => 'racer']], ['best_n' => 4], false);
$ok('an opened present counts', $snOpen['racers'][1]['score'] === 238);
$ok('in the replay it counts from the first GP after the opening', end($snOpen['frames']['s09gp03'])['score'] !== null && $snOpen['frames']['s09gp03'][1]['score'] === 135.0 && $snOpen['frames']['s09gp04'][1]['score'] === 213.0);
$ok('when the season is over every sealed present counts, opened or not', santaFromRows($snRows, [1 => ['value' => 48, 'giver' => 3, 'sealed_gpid' => 's09gp01', 'opened_at' => null, 'opened_by' => null]], ['best_n' => 4], true)['racers'][1]['score'] === 238);
$ok('the last replay frame is the table', end($snOpen['frames'])[1]['score'] === (float)$snOpen['racers'][1]['score']);
$snDraw = santaDraw($pdo, 's06'); $snPres = santaPresents($pdo, 's06');
$snRaced = array_keys(getSeasonResultsByRacer($pdo, 's06'));
$ok('fixture s06: the draw is one valid loop', santaLoopValid($snDraw));
$ok('fixture s06: everyone who raced has a present, sealed at their first race', count($snPres) === count($snRaced) && !array_diff($snRaced, array_keys($snPres)));
$snOutside = array_diff($snRaced, array_keys($snDraw));
$ok('fixture s06: a racer outside the draw got an OMK present worth the league average', $snOutside && !array_filter($snOutside, fn($r) => $snPres[$r]['giver'] !== null || $snPres[$r]['value'] !== (int)round(hauntedGhostBase($pdo, 's06')['league'])));
$ok('fixture s06: the archived season opened every present', !array_filter($snPres, fn($p) => empty($p['opened_at'])));
$snFirstOk = true;
foreach ($snPres as $gid => $p) {
    if ($p['giver'] === null) continue;
    $gidRows = getRacerSeasonRows($pdo, $gid, 's06'); usort($gidRows, fn($a, $b) => strcmp($a['race_date'], $b['race_date']) ?: strnatcmp($a['gpid'], $b['gpid']));
    $first = $gidRows[0];
    $pts = array_map(fn($r) => (int)$r['gp_points'], array_filter(getRacerSeasonRows($pdo, $p['giver'], 's06'), fn($r) => strcmp($r['race_date'], $first['race_date']) <= 0 || $r['gpid'] === $first['gpid']));
    if ($p['value'] !== santaPresentValue($pts, hauntedGhostBase($pdo, 's06')['per'][$p['giver']] ?? null, hauntedGhostBase($pdo, 's06')['league'])) $snFirstOk = false;
}
$ok('fixture s06: each present is worth what its Santa had at the giftee\'s first race', $snFirstOk);
$snBoard = leaderboardRows($pdo, 's06', 0);
$snSeason = santaSeason($pdo, 's06', getSeasonRules($pdo, 's06'));
$ok('the standings read the engine (best 4 + present)', $snBoard && !array_filter($snBoard, fn($r) => (int)$r['score'] !== $snSeason['racers'][(int)$r['id']]['best'] + (int)($snPres[(int)$r['id']]['value'] ?? 0)));
$ok('the draw cannot be remade once a present is sealed', (function () use ($pdo) { try { santaMakeDraw($pdo, 's06', [1, 2, 3, 4]); return false; } catch (RuntimeException $e) { return true; } })());

// ── Slipstream and Secret Santa badges ──
echo "season badges\n";
$sbFacts = slipstreamBadgeFacts($pdo, 's05');
$sbKeys = []; foreach ($sbFacts as $keys) $sbKeys += $keys;
$ok('fixture s05 (Slipstream, archived): somebody gave away the most bonuses', isset($sbKeys['slip_tow_truck']), json_encode(array_keys($sbKeys)));
$ok('Slipstream badges stay on Slipstream seasons', slipstreamBadgeFacts($pdo, 's01') === [] && santaBadgeFacts($pdo, 's05') === []);
$snFacts = santaBadgeFacts($pdo, 's06');
$snKeys = []; foreach ($snFacts as $keys) $snKeys += $keys;
$ok('fixture s06 (Secret Santa, archived): the most generous Santa is named once the season is archived', isset($snKeys['santa_generous']));
$ok('fixture s06: nobody opened a present, so the OMK did and they were left under the tree', count(array_filter($snFacts, fn($k) => isset($k['santa_under_tree']))) === count(santaPresents($pdo, 's06')));
$snGen = array_keys(array_filter($snFacts, fn($k) => isset($k['santa_generous'])));
$snBest = max(array_map(fn($p) => (int)$p['value'], array_filter(santaPresents($pdo, 's06'), fn($p) => $p['giver'] !== null)));
$ok('the most generous Santa gave the biggest present', $snGen && !array_filter($snGen, fn($g) => !array_filter(santaPresents($pdo, 's06'), fn($p) => $p['giver'] === $g && (int)$p['value'] === $snBest)));
require_once __DIR__ . '/../private/includes/card_rendering.php';
$hatRid = (int)array_key_first(getSeasonResultsByRacer($pdo, 's06'));
$ok('a Secret Santa season puts a hat on the card, and no other season does', str_contains(renderRacerCard($pdo, $hatRid, 's06'), 'class="tc-hat"') && !str_contains(renderRacerCard($pdo, $hatRid, 's05'), 'tc-hat') && santaHats($pdo, 's06') && !santaHats($pdo, 's05'));
$ok('the badges reach the profile', (function () use ($pdo, $snGen) { foreach (getRacerBadges($pdo, $snGen[0], 's06') as $b) if ($b['title'] === 'Most Generous Santa') return true; return false; })());

// ── OMRacer logins ──
echo "omracer\n";
require_once __DIR__ . '/../private/includes/racer_session.php';
$omrRid = (int)$pdo->query("SELECT id FROM racers ORDER BY id LIMIT 1")->fetchColumn();
$omrGen = fn() => (int)$pdo->query("SELECT COALESCE(session_gen, 0) FROM racers WHERE id = $omrRid")->fetchColumn();
$pdo->prepare("INSERT INTO racer_logins (racer_id, token_hash, gen, expires_at) VALUES (?, ?, ?, ?)")->execute([$omrRid, hash('sha256', 'x'), $omrGen(), date('Y-m-d H:i:s', time() + 3600)]);
$omrBefore = $omrGen();
omracerLogoutEverywhere($pdo, $omrRid);
$ok('log out everywhere ends every session and remembered login', $omrGen() === $omrBefore + 1 && (int)$pdo->query("SELECT COUNT(*) FROM racer_logins WHERE racer_id = $omrRid")->fetchColumn() === 0);
$omrBefore = $omrGen();
profileCodeIssue($pdo, $omrRid);
$ok('a new profile code logs the racer out everywhere too', $omrGen() === $omrBefore + 1);
$ok('the login is never in the page or a cookie as the code: only a hash of the remember token is stored', !preg_match('/token(?!_hash)/', implode(',', array_column($pdo->query("PRAGMA table_info(racer_logins)")->fetchAll(PDO::FETCH_ASSOC), 'name'))));

// ── Push notifications ──
echo "push\n";
require_once __DIR__ . '/../private/includes/webpush.php';
$pwBody = b64u(pushEncrypt('When I grow up, I want to be a watermelon',
    b64uDecode('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'), b64uDecode('BTBZMqHH6r4Tts7J_aSIgg'), b64uDecode('DGv6ra1nlYgDCS1FRnbzlw'),
    ['d' => b64uDecode('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'), 'public' => b64uDecode('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8')]));
$ok('payload encryption reproduces RFC 8291\'s worked example byte for byte', $pwBody === 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN');
$pwKp = pushNewKeyPair();
$pwHead = pushVapidHeader(['d' => $pwKp['d'], 'public' => $pwKp['public'], 'subject' => 'https://example.org'], 'https://fcm.googleapis.com/fcm/send/x', 1700000000);
preg_match('/t=([^,]+), k=(.+)$/', $pwHead, $pwM); [$pwA, $pwB, $pwC] = explode('.', $pwM[1]);
$pwSig = b64uDecode($pwC); $pwInt = function ($x) { $x = ltrim($x, "\0"); return (ord($x[0]) & 0x80) ? "\0" . $x : $x; };
$pwR = $pwInt(substr($pwSig, 0, 32)); $pwS = $pwInt(substr($pwSig, 32));
$pwDer = "\x30" . chr(4 + strlen($pwR) + strlen($pwS)) . "\x02" . chr(strlen($pwR)) . $pwR . "\x02" . chr(strlen($pwS)) . $pwS;
$ok('the VAPID token is signed by the site key and names the push service as its audience', openssl_verify("$pwA.$pwB", $pwDer, pushPublicPem(b64uDecode($pwM[2])), OPENSSL_ALGO_SHA256) === 1 && json_decode(b64uDecode($pwB), true)['aud'] === 'https://fcm.googleapis.com');
$pwAllowed = ['https://fcm.googleapis.com/fcm/send/x', 'https://web.push.apple.com/QF', 'https://updates.push.services.mozilla.com/wpush/v2/x', 'https://db5p.notify.windows.com/w/?token=x'];
$pwRefused = ['http://fcm.googleapis.com/x', 'https://evil.example/x', 'https://fcm.googleapis.com.evil.example/x', 'https://user@fcm.googleapis.com/x', 'https://127.0.0.1/', 'https://fcm.googleapis.com:8443/x'];
$ok('only push-service addresses are accepted, so the site cannot be made to call anywhere else', !array_filter($pwAllowed, fn($u) => !pushEndpointAllowed($u)) && !array_filter($pwRefused, fn($u) => pushEndpointAllowed($u)));
$pwGp = (string)$pdo->query("SELECT gpid FROM results WHERE gpid LIKE 's02%' ORDER BY id LIMIT 1")->fetchColumn();
$pwMsg = pushGpMessages($pdo, $pwGp);
$ok('a GP notification lists the racers best first and knows each racer\'s place', $pwMsg && str_starts_with($pwMsg['title'], '🏁 ' . strtoupper($pwGp)) && min(array_column($pwMsg['place'], 0)) === 1 && count($pwMsg['place']) === $pwMsg['humans']);
$ok('a subscription keeps only known topics, and refuses a bad endpoint', pushTopicsClean(['gp', 'bogus', 'news']) === 'gp,news' && (function () use ($pdo) { try { pushSaveSubscription($pdo, 'https://evil.example/x', b64u(str_repeat("\x04", 65)), b64u(str_repeat('a', 16)), null, ['gp']); return false; } catch (InvalidArgumentException $e) { return true; } })());
$ok('ordinals read right', ordinalShort(1) === '1st' && ordinalShort(2) === '2nd' && ordinalShort(3) === '3rd' && ordinalShort(4) === '4th' && ordinalShort(11) === '11th' && ordinalShort(22) === '22nd');

echo "omkredits\n";
// A require behind a try/catch fails silently, so a wrong path never shows up as a broken page.
$badRequires = [];
foreach (array_merge(glob("$root/public_html/*.php"), glob("$root/public_html/*/*.php"), glob("$root/private/includes/*.php"), glob("$root/private/templates/*.php")) as $phpFile) {
    if (preg_match_all("/require(?:_once)?\\s+__DIR__\\s*\\.\\s*'([^']+)'/", (string)file_get_contents($phpFile), $reqs)) {
        foreach ($reqs[1] as $req) if (!is_file(dirname($phpFile) . $req)) $badRequires[] = str_replace("$root/", '', $phpFile) . ' -> ' . $req;
    }
}
$ok('every require points at a file that exists', !$badRequires, implode(', ', array_slice($badRequires, 0, 3)));
require_once "$root/private/includes/omk.php";
$omkR = (int)$pdo->query("SELECT id FROM racers ORDER BY id LIMIT 1")->fetchColumn();
$omkR2 = (int)$pdo->query("SELECT id FROM racers ORDER BY id LIMIT 1 OFFSET 1")->fetchColumn();
$omkKeys = stickerByKey($pdo); $omkFoil = null; $omkPlain = null;
foreach ($omkKeys as $k => $s) { if ($s['rarity'] === 'foil') $omkFoil ??= $k; elseif ($s['rarity'] === 'common') $omkPlain ??= $k; }
$omkSave = $pdo->prepare("INSERT OR REPLACE INTO racer_stickers (racer_id, sticker_key, count) VALUES (?, ?, ?)");
$omkSave->execute([$omkR, $omkPlain, 4]); $omkSave->execute([$omkR, $omkFoil, 2]);
$omkRefused = function (callable $fn) { try { $fn(); return false; } catch (OmkRefused $e) { return true; } };
$ok('a duplicate is worth 1, a foil 3', omkDupeValue('common') === 1 && omkDupeValue('rare') === 1 && omkDupeValue('foil') === 3);
$ok('you cannot trade your last copy', $omkRefused(fn() => omkTradeIn($pdo, $omkR, [$omkPlain => 4])) && omkBalance($pdo, $omkR) === 0);
$omkT = omkTradeIn($pdo, $omkR, [$omkPlain => 2, $omkFoil => 1]);
$omkLeft = $pdo->prepare("SELECT count FROM racer_stickers WHERE racer_id = ? AND sticker_key = ?"); $omkLeft->execute([$omkR, $omkPlain]);
$ok('trade individual copies: 2 plain and a foil pay 5, and 2 are left', $omkT === ['copies' => 3, 'credits' => 5] && omkBalance($pdo, $omkR) === 5 && (int)$omkLeft->fetchColumn() === 2);
$ok('a trade of nothing is refused', $omkRefused(fn() => omkTradeIn($pdo, $omkR, [$omkPlain => 0])));
$ok('you cannot spend what you do not have', $omkRefused(fn() => omkBuySponsor($pdo, $omkR)) && omkBalance($pdo, $omkR) === 5 && !omkSponsorQueue($pdo));
omkEntry($pdo, $omkR, 100, 'test', 'test'); omkEntry($pdo, $omkR2, 100, 'test', 'test');
$omkFav = omkBuyBribe($pdo, $omkR);
$omkFavCheck = $pdo->prepare("SELECT cup_name FROM results WHERE racer_id = ? AND gpid LIKE 's%' GROUP BY cup_name HAVING COUNT(*) >= 3 ORDER BY AVG(gp_points) DESC, COUNT(*) DESC, cup_name ASC LIMIT 1"); $omkFavCheck->execute([$omkR]);
$ok("a bribe goes on the briber's best cup, and one at a time", $omkFav['cup'] === $omkFavCheck->fetchColumn() && $omkRefused(fn() => omkBuyBribe($pdo, $omkR)) && omkBalance($pdo, $omkR) === 95);
$omkOpen = omkOpenBribes($pdo);
$omkW = omkApplyBribes([$omkFav['cup'] => 1, 'Other' => 30, 'Another' => 30], $omkOpen, [$omkR]);
$ok('a bribed cup gets 1 draw in 4, only if the briber is in it', $omkW[$omkFav['cup']] === 20 && $omkW['Other'] === 30 && omkApplyBribes([$omkFav['cup'] => 1, 'Other' => 30], $omkOpen, [$omkR2])[$omkFav['cup']] === 1);
$ok('a bribe does nothing for a cup out of the draw', !isset(omkApplyBribes(['Other' => 30], $omkOpen, [$omkR])[$omkFav['cup']]));
$ok('he admits it when it lands, and keeps the money when it does not', str_contains((string)omkBribeLine($omkOpen, $omkFav['cup'], [$omkR]), "I'm suggesting") && str_contains((string)omkBribeLine($omkOpen, '__other__', [$omkR]), 'keeping the money') && omkBribeLine($omkOpen, $omkFav['cup'], [$omkR2]) === null);
$ok('you cannot counter yourself', $omkRefused(fn() => omkBuyCounter($pdo, $omkR, (int)$omkOpen[0]['id'])));
$omkG = $pdo->prepare("SELECT gpid FROM results WHERE racer_id = ? AND gpid LIKE 's%' LIMIT 1"); $omkG->execute([$omkR]); $omkGp = (string)$omkG->fetchColumn();
$omkG = $pdo->prepare("SELECT gpid FROM results WHERE gpid LIKE 's%' AND gpid NOT IN (SELECT gpid FROM results WHERE racer_id = ?) LIMIT 1"); $omkG->execute([$omkR]); $omkElse = (string)$omkG->fetchColumn();
if ($omkElse !== '') omkAfterGpSaved($pdo, $omkElse);
$ok('a GP the briber did not race leaves the bribe alone', count(array_filter(omkOpenBribes($pdo), fn($b) => $b['status'] === 'pending')) === 1);
omkAfterGpSaved($pdo, $omkGp);
$ok('a GP the briber raced uses it up', !omkOpenBribes($pdo));
omkBuyBribe($pdo, $omkR);
// Measured as a change: the GPs saved above pay race weeks once the fixture's running
// season has weeks after the OMKredits epoch, so the balance is no longer a round 100.
$omkR2Before = omkBalance($pdo, $omkR2);
omkBuyCounter($pdo, $omkR2, (int)omkOpenBribes($pdo)[0]['id']);
$omkOpen = omkOpenBribes($pdo);
$ok('a counter-bribe cancels it, costs both, and he keeps both', $omkOpen[0]['status'] === 'countered' && omkApplyBribes(['X' => 30, $omkOpen[0]['cup_name'] => 2], $omkOpen, [$omkR])[$omkOpen[0]['cup_name']] === 2 && str_contains((string)omkBribeLine($omkOpen, 'X', [$omkR]), 'keeping both') && omkBalance($pdo, $omkR2) === $omkR2Before - 15);
omkAfterGpSaved($pdo, $omkGp);
$ok('a countered bribe closes with the next GP', !omkOpenBribes($pdo));
omkBuySponsor($pdo, $omkR);
$ok('one sponsorship at a time, queued for the next newscast', $omkRefused(fn() => omkBuySponsor($pdo, $omkR)) && (int)(omkNextSponsorship($pdo)['racer_id'] ?? 0) === $omkR);
$pdo->exec("INSERT INTO recap_archive (season_id, recap_text, headline, status) VALUES ('s01', 'x', 'x', 'draft')"); $omkRecap = (int)$pdo->lastInsertId();
$pdo->prepare("UPDATE omk_sponsorships SET recap_id = ?")->execute([$omkRecap]);
$ok('a used sponsorship leaves the queue', omkNextSponsorship($pdo) === null);
$pdo->exec("DELETE FROM recap_archive WHERE id = $omkRecap");
$ok('deleting the draft frees it for the next newscast', (int)(omkNextSponsorship($pdo)['racer_id'] ?? 0) === $omkR);
$omkAd = omkAdLine('Kart Core Team', 'Hanna', 'Honk honk!');
$ok('the ad read', $omkAd === 'Kart Core Team is brought to you by Hanna. Honk honk!');
$ok('the ad is appended only if the writer left it out, bold or not', omkEnsureAdRead('Racing.', 'Hanna', $omkAd) === "Racing.\n\n$omkAd" && omkEnsureAdRead('Now, brought to you by **Hanna**!', 'Hanna', $omkAd) === 'Now, brought to you by **Hanna**!');
$omkBefore = omkBalance($pdo, $omkR2);
$ok('a commissioner can give OMKredits, and a reason is kept to one line', omkGift($pdo, $omkR2, 7, "for\nsomething") === 7 && omkBalance($pdo, $omkR2) === $omkBefore + 7 && str_contains((string)$pdo->query("SELECT detail FROM omk_ledger ORDER BY id DESC LIMIT 1")->fetchColumn(), 'for something'));
$ok('taking back never goes below zero', omkGift($pdo, $omkR2, -100000) === -($omkBefore + 7) && omkBalance($pdo, $omkR2) === 0 && omkGift($pdo, $omkR2, -5) === 0);
$ok('the sign is omega plus a combining diaeresis', OMK_SYMBOL === "\u{03A9}\u{0308}" && omkFormat(10) === "10\u{03A9}\u{0308}");
$ok('in HTML the sign is drawn, and text around it is still escaped', omkFormatHtml(10) === '10' . omkSign() && omkHtml('Gave <b>' . omkFormat(5)) === 'Gave &lt;b&gt;5' . omkSign());
$omkNow = 1000000;
$ok('an account is open only for that racer, and only until it times out', omkCounterIsOpen(['omk_counter' => ['racer' => 5, 'until' => $omkNow + 1]], 5, $omkNow) && !omkCounterIsOpen(['omk_counter' => ['racer' => 5, 'until' => $omkNow + 1]], 6, $omkNow) && !omkCounterIsOpen(['omk_counter' => ['racer' => 5, 'until' => $omkNow]], 5, $omkNow) && !omkCounterIsOpen([], 5, $omkNow) && !omkCounterIsOpen([], 0, $omkNow));
// The vanity shelf.
omkEntry($pdo, $omkR, 1000, 'test', 'test');
$omkT0 = 2000000000;
$omkU1 = omkBuyGold($pdo, $omkR, 'gold', $omkT0); $omkU2 = omkBuyGold($pdo, $omkR, 'neon', $omkT0);
$ok('a nameplate lasts 7 days and buying more adds to the end', $omkU1 === $omkT0 + 7 * 86400 && $omkU2 === $omkT0 + 14 * 86400);
$ok('the OMK stocks only its own colours', $omkRefused(fn() => omkBuyGold($pdo, $omkR, '"><script>')));
$pdo->exec("DELETE FROM omk_cosmetics WHERE kind = 'gold_name'");
omkBuyGold($pdo, $omkR);
$ok('a nameplate shows for its owner, not for others', (omkPlates($pdo)[$omkR] ?? null) === 'gold' && !isset(omkPlates($pdo)[$omkR2]));
omkBuyGold($pdo, $omkR, 'rainbow');
$ok('the newest purchase sets the colour', (omkPlates($pdo)[$omkR] ?? null) === 'rainbow' && omkPlateClass('rainbow') === ' omk-plate omk-plate--rainbow' && omkPlateClass(null) === '' && omkPlateTag(null) === '');
$ok('every colour on sale has a rule in global.css', !array_filter(array_keys(OMK_PLATES), fn($k) => $k !== 'gold' && !str_contains(file_get_contents($root . '/public_html/assets/css/global.css'), '.omk-plate--' . $k . ' ')));
$pdo->exec("UPDATE omk_cosmetics SET until_ts = 1 WHERE kind = 'gold_name'");
$ok('an expired nameplate is gone', !isset(omkPlates($pdo)[$omkR]));
$ok('a holographic card cannot rent holo', $omkRefused(fn() => omkBuyFoilRental($pdo, $omkR, true)));
$omkU1 = omkBuyFoilRental($pdo, $omkR, false, $omkT0);
$ok('a foil rental is a week, shown on the profile card and never on the printed set', $omkU1 === $omkT0 + 7 * 86400 && isset(omkFoilRentals($pdo)[$omkR])
    && str_contains(renderRacerCard($pdo, $omkR, 's01', 1.0, true), 'tc-stamp--rental') && !str_contains(renderRacerCard($pdo, $omkR, 's01', 1.0), 'tc-stamp--rental'));
$omkU1 = omkBuyBillboard($pdo, $omkR, $omkT0);
$ok('a billboard is a day, one slide per racer however many bought', $omkU1 === $omkT0 + 86400 && omkBuyBillboard($pdo, $omkR, $omkT0) === $omkT0 + 2 * 86400 && count(array_filter(omkBillboards($pdo), fn($b) => (int)$b['racer_id'] === $omkR)) === 1);
omkEntry($pdo, $omkR, 100, 'gift', 'x'); omkEntry($pdo, $omkR2, 100, 'gift', 'x');
// Enter in a text field presses a form's FIRST submit button. On the Exchange that was a bribe.
$omkPage = file_get_contents($root . '/public_html/omk_exchange.php');
$ok('the Exchange form opens with a disabled default button, so Enter buys nothing', (bool)preg_match('/id="omk-form">.*?<button\b([^>]*)>/s', $omkPage, $omkM) && str_contains($omkM[1], 'disabled') && str_contains($omkM[1], 'type="submit"'));
$omkC1 = omkBuyCupSponsor($pdo, $omkR, 'Mushroom', $omkT0);
$ok('a cup sponsorship is 30 days and costs 25', $omkC1 === $omkT0 + 30 * 86400 && (int)$pdo->query("SELECT SUM(-amount) FROM omk_ledger WHERE kind = 'cup'")->fetchColumn() === 25);
$ok('one sponsor per cup: someone else is refused, the sponsor adds to the end', $omkRefused(fn() => omkBuyCupSponsor($pdo, $omkR2, 'Mushroom', $omkT0)) && omkBuyCupSponsor($pdo, $omkR, 'Mushroom', $omkT0) === $omkT0 + 60 * 86400);
$ok('only cups the game has', $omkRefused(fn() => omkBuyCupSponsor($pdo, $omkR2, '"><script>', $omkT0)));
$ok('the live list and the map stop name the sponsor', (omkCupSponsors($pdo, $omkT0)['Mushroom']['racer_id'] ?? 0) === $omkR && !isset(omkCupSponsors($pdo, $omkT0)['Flower']));
$omkAt = fn(int $t) => omkCupSponsorAt($pdo, 'Mushroom', date('Y-m-d H:i:s', $t))['racer_id'] ?? null;
$ok('a GP page names the sponsor only for a GP raced inside the paid time', $omkAt($omkT0 - 86400) === null && $omkAt($omkT0 + 86400) === $omkR && $omkAt($omkT0 + 59 * 86400) === $omkR && $omkAt($omkT0 + 61 * 86400) === null);
$ok('cup sponsorships are a known kind on /admin/omk', !array_filter(omkSanity($pdo, omkEconomy($pdo), [$omkR => 'Hanna', $omkR2 => 'Tom']), fn($i) => str_contains($i[1], 'cup_sponsor')));
$pdo->exec("DELETE FROM omk_cosmetics WHERE kind = 'cup_sponsor'");
$ok('hype is 3 GPs, and more adds to it', omkBuyHype($pdo, $omkR) === 3 && omkBuyHype($pdo, $omkR) === 6);
$omkNames = [$omkR => 'Hanna', $omkR2 => 'Tom'];
$ok('a hype line names a hyped racer in the draw, and only then', str_contains((string)omkHypeLine(omkHyped($pdo), [$omkR, $omkR2], $omkNames), 'Hanna') && omkHypeLine(omkHyped($pdo), [$omkR2], $omkNames) === null);
$ok('every hype line names them', !array_filter(OMK_HYPE_LINES, fn($l) => !str_contains($l, '{n}')));
omkAfterGpSaved($pdo, $omkGp); omkAfterGpSaved($pdo, $omkGp);
$ok('each GP they race uses one up', (omkHyped($pdo)[$omkR] ?? 0) === 4);
if ($omkElse !== '') { omkAfterGpSaved($pdo, $omkElse); $ok('a GP they did not race does not', (omkHyped($pdo)[$omkR] ?? 0) === 4); }
for ($i = 0; $i < 4; $i++) omkAfterGpSaved($pdo, $omkGp);
$ok('and then it is over', !isset(omkHyped($pdo)[$omkR]) && (int)$pdo->query("SELECT MIN(serial) FROM omk_cosmetics WHERE kind = 'hype'")->fetchColumn() === 0);
$omkLol = (int)$pdo->query("SELECT id FROM results WHERE gpid LIKE 's%' AND racer_id = $omkR ORDER BY id LIMIT 1")->fetchColumn();
$omkLolWas = (int)$pdo->query("SELECT is_lol FROM results WHERE id = $omkLol")->fetchColumn();
$pdo->exec("UPDATE results SET is_lol = 1 WHERE id = $omkLol");
$omkOther = (int)$pdo->query("SELECT id FROM results WHERE gpid LIKE 's%' AND racer_id != $omkR ORDER BY id LIMIT 1")->fetchColumn();
$ok("you cannot offset someone else's LOL", $omkRefused(fn() => omkBuyOffset($pdo, $omkR, $omkOther)));
$omkLolGp = omkBuyOffset($pdo, $omkR, $omkLol)['gpid'];
$ok('an offset tags the LOL once, and it stays a LOL', isset(omkLolOffsets($pdo, $omkLolGp)[$omkLol]) && $omkRefused(fn() => omkBuyOffset($pdo, $omkR, $omkLol)) && !in_array($omkLol, array_map('intval', array_column(omkUnoffsetLols($pdo, $omkR), 'id')), true) && (int)$pdo->query("SELECT is_lol FROM results WHERE id = $omkLol")->fetchColumn() === 1);
$pdo->exec("UPDATE results SET is_lol = $omkLolWas WHERE id = $omkLol");
$ok('the first Founder is #001, once each', omkBuyFounder($pdo, $omkR) === 1 && $omkRefused(fn() => omkBuyFounder($pdo, $omkR)) && omkFounders($pdo)[$omkR] === 1);
$ok("the Founder's badge is bought, not in the earned catalogue, with a unique icon", omkFounderBadge(3)['title'] === 'Founder #003' && !in_array(omkFounderBadge(3)['icon'], array_column(badgeCatalog(), 'icon'), true) && !in_array('Founder #003', array_column(badgeCatalog(), 'title'), true));
$pdo->exec("INSERT INTO omk_cosmetics (racer_id, kind, serial) VALUES (901,'founder',2),(902,'founder',3),(903,'founder',4),(904,'founder',5),(905,'founder',6),(906,'founder',7),(907,'founder',8),(908,'founder',9),(909,'founder',10)");
$ok('Founders sell out at 10', $omkRefused(fn() => omkBuyFounder($pdo, $omkR2)));
$omkPacks = fn() => (int)$pdo->query("SELECT COUNT(*) FROM racer_packs WHERE racer_id = $omkR AND source = 'loot_box'")->fetchColumn();
$omkP0 = $omkPacks(); $omkBal0 = omkBalance($pdo, $omkR);
$ok('a loot box is one pack for 8', omkBuyLootBox($pdo, $omkR, 2)['golden'] === false && $omkPacks() === $omkP0 + 1 && omkBalance($pdo, $omkR) === $omkBal0 - 8);
$ok('and one in a million is golden', omkBuyLootBox($pdo, $omkR, 1)['golden'] === true && omkGoldenPulls($pdo) !== []);
$omkOdds = omkLootOdds();
$ok('the published odds are the real weights', abs(array_sum(array_column($omkOdds, 'card')) - 100) < 0.001 && abs($omkOdds[0]['card'] - 100 * STICKER_WEIGHTS['foil'] / array_sum(STICKER_WEIGHTS)) < 0.001 && abs($omkOdds[0]['pack'] - 100 * (1 - 0.98 ** STICKER_PACK_SIZE)) < 0.001);
$pdo->exec("DELETE FROM racer_packs WHERE source = 'loot_box'");
$pdo->exec("DELETE FROM omk_cosmetics");
$pdo->prepare("DELETE FROM racer_stickers WHERE racer_id = ? AND sticker_key = 'lore_kartificial'")->execute([$omkR]);
// Race weeks, on a clean ledger.
$pdo->exec("DELETE FROM omk_ledger");
$pdo->exec("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('omk_epoch', '" . date('Y-m-d', strtotime('-110 days')) . "')");
settingsMap($pdo, true);
$omkFirst = omkGrantRaceWeeks($pdo); $omkSecond = omkGrantRaceWeeks($pdo);
$omkMax = (int)$pdo->query("SELECT MAX(n) FROM (SELECT COUNT(*) AS n FROM omk_ledger WHERE kind = 'race_week' GROUP BY racer_id, ref)")->fetchColumn();
$ok('a race week pays 2, once, however many GPs', $omkFirst > 0 && $omkSecond === 0 && $omkMax === 1 && (int)$pdo->query("SELECT MIN(amount) FROM omk_ledger")->fetchColumn() === 2 && (int)$pdo->query("SELECT MAX(amount) FROM omk_ledger")->fetchColumn() === 2);
foreach (['omk_ledger', 'omk_bribes', 'omk_sponsorships'] as $omkT2) $pdo->exec("DELETE FROM $omkT2");
$pdo->prepare("DELETE FROM racer_stickers WHERE racer_id = ? AND sticker_key IN (?, ?)")->execute([$omkR, $omkPlain, $omkFoil]);
$pdo->exec("DELETE FROM settings WHERE setting_key = 'omk_epoch'");
settingsMap($pdo, true);
// OMK badges, on a clean slate: earned ones from the catalogue, bought ones built in omk.php.
$omkBought = omkBoughtBadgeDefs();
$omkIcons = array_merge(array_column($omkBought, 'icon'), [OMK_FOUNDER_ICON]);
$ok('bought badges have their own icons, none in the earned catalogue', count(array_unique($omkIcons)) === count($omkIcons) && !array_intersect($omkIcons, array_column(badgeCatalog(), 'icon')) && !array_filter($omkBought, fn($b) => empty($b['bought'])));
$ok('the earned OMK badges are in the catalogue', count(array_filter(badgeCatalog(), fn($b) => $b['category'] === 'omk')) === 8);
$omkHas = fn(array $f, int $rid, string $key) => isset($f['earned'][$rid]['omk_' . $key]);
$omkBuys = fn(array $f, int $rid, string $key) => in_array($omkBought[$key]['title'], array_column($f['bought'][$rid] ?? [], 'title'), true);
omkEntry($pdo, $omkR, 60, 'gift', 'x'); omkSpend($pdo, $omkR, 60, 'billboard', 'x');
omkEntry($pdo, $omkR2, 49, 'gift', 'x');
$ok('Piggy Bank at 50 held, not 49', $omkHas(omkBadgeFacts($pdo), $omkR, 'piggy_bank') && !$omkHas(omkBadgeFacts($pdo), $omkR2, 'piggy_bank'));
omkEntry($pdo, $omkR, 30, 'trade', 'Traded in 30 duplicates'); omkEntry($pdo, $omkR, 20, 'trade', 'Traded in 20 duplicates', '20');
omkEntry($pdo, $omkR2, 49, 'trade', 'Traded in 49 duplicates', '49');
$omkF = omkBadgeFacts($pdo);
$ok('spending down to exactly nothing is the grant badge, and it is bought', $omkBuys($omkF, $omkR, 'new_grant') && !$omkBuys($omkF, $omkR2, 'new_grant'));
$ok('Recycler at 50 duplicates, old trades counted from their wording', $omkHas($omkF, $omkR, 'recycler') && !$omkHas($omkF, $omkR2, 'recycler'));
$ok('Big Spender needs 150 spent', !$omkBuys($omkF, $omkR, 'big_spender'));
omkEntry($pdo, $omkR2, 200, 'gift', 'x'); omkSpend($pdo, $omkR2, 150, 'founder', 'x');
$ok('and 150 spent is Big Spender', $omkBuys(omkBadgeFacts($pdo), $omkR2, 'big_spender'));
$omkRow = $pdo->query("SELECT gpid, cup_name FROM results WHERE racer_id = $omkR AND gpid LIKE 's%' AND cup_name IS NOT NULL LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$pdo->prepare("INSERT INTO omk_bribes (racer_id, cup_name, status, settled_gpid) VALUES (?, ?, 'spent', ?), (?, 'Nowhere', 'spent', ?)")->execute([$omkR, $omkRow['cup_name'], $omkRow['gpid'], $omkR2, $omkRow['gpid']]);
$pdo->prepare("INSERT INTO omk_bribes (racer_id, cup_name, status, countered_by) VALUES (?, 'Nowhere', 'closed', ?)")->execute([$omkR2, $omkR]);
$pdo->exec("INSERT INTO recap_archive (season_id, recap_text, headline, status) VALUES ('s01', 'x', 'x', 'published')"); $omkRecap = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO omk_sponsorships (racer_id, recap_id) VALUES (?, ?), (?, NULL)")->execute([$omkR2, $omkRecap, $omkR]);
$pdo->prepare("INSERT INTO omk_cosmetics (racer_id, kind) VALUES (?, 'golden')")->execute([$omkR]);
foreach (array_keys(OMK_PLATES) as $i => $k) {
    $pdo->prepare("INSERT INTO omk_cosmetics (racer_id, kind, ref, until_ts) VALUES (?, 'gold_name', ?, 1)")->execute([$omkR2, $i === 0 ? null : $k]);   // no colour = gold
    if ($i) $pdo->prepare("INSERT INTO omk_cosmetics (racer_id, kind, ref, until_ts) VALUES (?, 'gold_name', ?, 1)")->execute([$omkR, $k]);
}
$omkF = omkBadgeFacts($pdo);
$ok('It Worked: the bribed cup was the cup they raced', $omkHas($omkF, $omkR, 'it_worked') && !$omkHas($omkF, $omkR2, 'it_worked'));
$ok('a counter-bribe is a Hostile Takeover for one and Outbid for the other', $omkHas($omkF, $omkR, 'hostile_takeover') && $omkHas($omkF, $omkR2, 'outbid') && !$omkHas($omkF, $omkR, 'outbid'));
$ok('On Air needs the sponsored newscast published', $omkHas($omkF, $omkR2, 'on_air') && !$omkHas($omkF, $omkR, 'on_air'));
$ok('One in a Million is the golden pull', $omkHas($omkF, $omkR, 'one_in_a_million') && !$omkHas($omkF, $omkR2, 'one_in_a_million'));
$ok('Full Spectrum is all six colours, an uncoloured plate counting as gold', $omkBuys($omkF, $omkR2, 'full_spectrum') && !$omkBuys($omkF, $omkR, 'full_spectrum'));
$omkLols = array_map('intval', $pdo->query("SELECT id FROM results WHERE racer_id = $omkR AND gpid LIKE 's%' ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN));
$omkLolWas = $pdo->query("SELECT id, is_lol FROM results WHERE racer_id = $omkR AND gpid LIKE 's%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$pdo->exec("UPDATE results SET is_lol = 0 WHERE racer_id = $omkR AND gpid LIKE 's%'");
$pdo->exec("UPDATE results SET is_lol = 1 WHERE id IN (" . implode(',', $omkLols) . ")");
$pdo->prepare("INSERT INTO omk_cosmetics (racer_id, kind, ref) VALUES (?, 'lol_offset', ?)")->execute([$omkR, (string)$omkLols[0]]);
$ok('one LOL still on the conscience is no Clean Conscience', !$omkHas(omkBadgeFacts($pdo), $omkR, 'clean_conscience'));
$pdo->prepare("INSERT INTO omk_cosmetics (racer_id, kind, ref) VALUES (?, 'lol_offset', ?)")->execute([$omkR, (string)$omkLols[1]]);
$ok('every LOL offset is', $omkHas(omkBadgeFacts($pdo), $omkR, 'clean_conscience'));
$omkSet = $pdo->prepare("UPDATE results SET is_lol = ? WHERE id = ?");
foreach ($omkLolWas as $omkId => $omkWas) $omkSet->execute([(int)$omkWas, (int)$omkId]);
$pdo->exec("DELETE FROM omk_sponsorships");
omkEntry($pdo, $omkR2, 100, 'gift', 'x');
omkBuyHype($pdo, $omkR2); omkBuyBillboard($pdo, $omkR2);
$ok('a hype package and a billboard are not yet a Media Empire', !$omkBuys(omkBadgeFacts($pdo), $omkR2, 'media_empire'));
omkBuySponsor($pdo, $omkR2);
$ok('the sponsorship on top makes one, recorded once, and the billboard still nests its transaction', $omkBuys(omkBadgeFacts($pdo), $omkR2, 'media_empire') && (int)$pdo->query("SELECT COUNT(*) FROM omk_cosmetics WHERE kind = 'media_empire'")->fetchColumn() === 1);
$ok('every earned key is a real badge', !array_diff(array_keys(array_merge(...array_values(omkBadgeFacts($pdo)['earned']))), array_keys(badgeCatalog())));
$pdo->exec("DELETE FROM recap_archive WHERE id = $omkRecap");
foreach (['omk_ledger', 'omk_bribes', 'omk_sponsorships', 'omk_cosmetics'] as $omkT2) $pdo->exec("DELETE FROM $omkT2");
// The admin overview's arithmetic (/admin/omk).
omkEntry($pdo, $omkR, 10, 'race_week', 'x', 'w1'); omkEntry($pdo, $omkR, 20, 'trade', 'Traded in 20 duplicates', '20');
omkSpend($pdo, $omkR, 15, 'gold', 'x'); omkSpend($pdo, $omkR, 10, 'bribe', 'x');
omkEntry($pdo, $omkR2, 5, 'gift', 'x'); omkEntry($pdo, $omkR2, -5, 'gift', 'taken back');
$omkE = omkEconomy($pdo);
$ok('the economy adds up: minted, spent, taken back, in circulation', $omkE['totals'] === ['minted' => 35, 'spent' => 25, 'taken' => 5, 'circulation' => 5]);
$ok('circulation at the end of the last week is the total, and every week is there', end($omkE['weeks'])['circ'] === 5 && array_key_last($omkE['weeks']) === omkWeekOf(time()));
$ok('accounts: balance, earned, spent and what they spend most on', $omkE['accounts'][$omkR]['balance'] === 5 && $omkE['accounts'][$omkR]['earned'] === 30 && $omkE['accounts'][$omkR]['spent'] === 25 && $omkE['accounts'][$omkR]['top'] === 'gold' && $omkE['accounts'][$omkR2]['spent'] === 0);
$ok('sales by item, and an admin take-back is not a sale', $omkE['sales']['gold']['units'] === 1 && $omkE['sales']['gold']['revenue'] === 15 && $omkE['sales']['bribe']['revenue'] === 10 && !isset($omkE['sales']['gift']));
$ok('sources of new money', $omkE['sources'] === ['trade' => 20, 'race_week' => 10, 'gift' => 5]);
$omkBank = omkCentralBankLines($omkE, [$omkR => 'Hanna', $omkR2 => 'Tom']);
$ok('the central bank report', str_contains($omkBank[0], 'Hanna holds 100%') && (bool)array_filter($omkBank, fn($l) => str_contains($l, 'Biggest single purchase: Hanna, 15')));
$ok('the sanity checks are clear on a clean ledger', omkSanity($pdo, $omkE, [$omkR => 'Hanna', $omkR2 => 'Tom']) === []);
omkEntry($pdo, $omkR2, -3, 'test', 'x');
$pdo->prepare("INSERT INTO omk_cosmetics (racer_id, kind, ref, until_ts) VALUES (?, 'gold_name', 'mauve', 1)")->execute([$omkR]);
$omkIss = omkSanity($pdo, omkEconomy($pdo), [$omkR => 'Hanna', $omkR2 => 'Tom']);
$ok('and catch a negative balance and a colour the shop does not sell', count($omkIss) === 2 && str_contains($omkIss[0][1], 'below zero') && str_contains($omkIss[1][1], 'mauve'));
foreach (['omk_ledger', 'omk_cosmetics'] as $omkT2) $pdo->exec("DELETE FROM $omkT2");

echo "anniversary and error log\n";
require_once "$root/private/includes/anniversary.php";
require_once "$root/private/includes/error_log.php";
$ok('the birthday is the date of the first race, from year one', leagueAnniversaryOn('2025-11-19', '2026-11-19') === 1 && leagueAnniversaryOn('2025-11-19', '2027-11-19') === 2 && leagueAnniversaryOn('2025-11-19', '2025-11-19') === null && leagueAnniversaryOn('2025-11-19', '2026-11-18') === null && leagueAnniversaryOn(null, '2026-11-19') === null);
$ok('a 29 February league has its birthday on 1 March, as Wrapped does', leagueAnniversaryOn('2024-02-29', '2025-03-01') === 1);
$annF = leagueAnniversaryFacts($pdo, 1);
$ok('the birthday facts: the founding GP, its winner first, and totals that add up', $annF !== null && $annF['gp']['rows'][0][1] === max(array_column($annF['gp']['rows'], 1)) && $annF['races'] === 4 * $annF['gps'] && $annF['first'] === wrappedFirstRace($pdo) && in_array($annF['gp']['rows'][0][0], $annF['night']['racers'], true));
$ok('birthday wording', leagueAnniversaryLabel(1) === 'first birthday' && leagueAnniversaryLabel(12) === '12th birthday');
$errLog = "[06-Nov-2026 10:01:02 UTC] omk gold: no such table: omk_cosmetics id 41\n[06-Nov-2026 10:01:09 UTC] omk gold: no such table: omk_cosmetics id 42\n"
        . "[07-Nov-2026 09:30:00 UTC] PHP Fatal error:  Uncaught Error: Call to undefined function foo() in /x/pick_cup.php:12\nStack trace:\n#0 {main}\n"
        . "[07-Nov-2026 09:31:00 UTC] PHP Warning:  Undefined array key \"plate\" in /x/index.php on line 356\n";
$errE = kartfolioParseErrorLog($errLog);
$ok('the error log parses: levels, messages, and a stack trace kept with its entry', count($errE) === 4 && $errE[2]['level'] === 'Fatal error' && $errE[2]['more'] === ['Stack trace:', '#0 {main}'] && $errE[3]['level'] === 'Warning' && $errE[0]['level'] === 'Logged' && $errE[0]['ts'] === strtotime('06-Nov-2026 10:01:02 UTC'));
$errG = kartfolioGroupErrors($errE);
$ok('and groups the same problem with different numbers, newest first', count($errG) === 3 && $errG[0]['level'] === 'Warning' && $errG[2]['count'] === 2 && str_contains($errG[2]['message'], 'id 42'));
$errTmp = tempnam(sys_get_temp_dir(), 'kfe'); file_put_contents($errTmp, $errLog);
$ok('read back from a file', count(kartfolioErrorEntries($errTmp)) === 4); unlink($errTmp);

echo "accessibility and home screen\n";
// The nameplates are large bold text, so every colour in them, highlight included,
// must clear 3:1 against every card it sits on (WCAG's floor for large text).
$lum = function (string $hex): float {
    $c = array_map(fn($i) => hexdec(substr($hex, $i, 2)) / 255, [1, 3, 5]);
    $c = array_map(fn($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$contrast = fn(string $a, string $b) => (max($lum($a), $lum($b)) + 0.05) / (min($lum($a), $lum($b)) + 0.05);
$css = file_get_contents("$root/public_html/assets/css/global.css");
$plateCss = substr($css, strpos($css, '.omk-plate, .omk-gold {'), strpos($css, '.omk-paid {') - strpos($css, '.omk-plate, .omk-gold {'));
preg_match_all('/#[0-9a-fA-F]{6}\b/', $plateCss, $m);
$weak = [];
foreach (array_unique($m[0]) as $hex) foreach (['#ffffff', '#fff6dc', '#f4f4f2', '#fdf0e8', '#fdf8ef'] as $bg) if ($contrast($hex, $bg) < 3.0) $weak[] = "$hex on $bg";
$ok('every nameplate colour is at least 3:1 on every card', count($m[0]) >= 12 && !$weak);
$manifest = kartfolioManifest($pdo);
$ok('the home-screen manifest is valid, named after the league, and its icons exist at their sizes', is_array($manifest) && str_starts_with($manifest['name'], getSetting($pdo, 'league_name', 'Kartfolio'))
    && !array_filter($manifest['icons'], fn($i) => !is_file("$root/public_html" . $i['src']) || getimagesize("$root/public_html" . $i['src'])[0] . 'x' . getimagesize("$root/public_html" . $i['src'])[1] !== $i['sizes'])
    && in_array('maskable', array_column($manifest['icons'], 'purpose'), true));
$ok('a home-screen label is whole words that fit, or the name as it is', leagueShortName('CDN Driftsmidler') === 'CDN' && leagueShortName('Kartfolio') === 'Kartfolio' && leagueShortName('Supercalifragilistic') === 'Supercalifragilistic' && leagueShortName('Mario Kart Friends') === 'Mario Kart');

echo "wrapped\n";
require_once "$root/private/includes/wrapped_personas.php";
$wp = wrappedPeriodFor('2025-11-19', 2026);
$ok('a Wrapped year runs anniversary to anniversary, and 2026 is Year 1', $wp['start'] === '2025-11-19' && $wp['end'] === '2026-11-19' && $wp['label'] === 'Year 1' && $wp['range'] === '19 Nov 2025 – 18 Nov 2026');
$ok('Wrapped opens on the anniversary and closes after six weeks', !wrappedIsOpenOn('2025-11-19', '2026-11-18') && wrappedIsOpenOn('2025-11-19', '2026-11-19') && wrappedIsOpenOn('2025-11-19', '2026-12-31') && !wrappedIsOpenOn('2025-11-19', '2027-01-01') && wrappedIsOpenOn('2025-11-19', '2027-11-19'));
$ok('Wrapped is shut on the day the league begins, and with no racing', !wrappedIsOpenOn('2025-11-19', '2025-11-19') && !wrappedIsOpenOn('2025-11-19', '2025-12-25') && !wrappedIsOpenOn(null, '2026-11-19'));
$ok('Wrapped says when it next opens', wrappedNextOpening('2025-11-19', '2026-11-05') === '2026-11-19' && wrappedNextOpening('2025-11-19', '2027-01-02') === '2027-11-19' && wrappedNextOpening('2025-11-19', '2025-12-01') === '2026-11-19' && wrappedNextOpening(null, '2026-11-05') === null);
echo "the computer\n";
$cpu = cpuAheadFromRows([
    ['gpid' => 's09gp01', 'racer_id' => 1, 'rank' => 1], ['gpid' => 's09gp01', 'racer_id' => 2, 'rank' => 4],   // 2 CPUs between them
    ['gpid' => 's09gp02', 'racer_id' => 1, 'rank' => 3], ['gpid' => 's09gp02', 'racer_id' => 2, 'rank' => 12],  // 2, then 10
]);
$ok('CPUs ahead is your place, minus 1, minus the humans ahead', $cpu['racers'][1] === ['gps' => 2, 'ahead' => 2, 'clean' => 1, 'worst' => 2] && $cpu['racers'][2] === ['gps' => 2, 'ahead' => 12, 'clean' => 0, 'worst' => 10]);
$cpuHuman = [];
for ($n = 1; $n <= 20; $n++) { $cpuHuman[] = ['gpid' => sprintf('s08gp%02d', $n), 'racer_id' => 1, 'rank' => 1]; $cpuHuman[] = ['gpid' => sprintf('s08gp%02d', $n), 'racer_id' => 2, 'rank' => 2]; }
$ok('a season that only ranked the humans is left out', cpuAheadFromRows($cpuHuman)['skipped'] === ['s08'] && !cpuAheadFromRows($cpuHuman)['racers']);
$ok('a young season counts, however clean its grids', cpuAheadFromRows(array_slice($cpuHuman, 0, 8))['skipped'] === []);
$ok('feed: valid RSS with only published broadcasts', (function () use ($pdo) { $pdo->beginTransaction(); $pdo->exec("INSERT INTO recap_archive (season_id, recap_text, headline, status) VALUES ('s01', 'Published & **bold** text', 'Public <one>', 'published'), ('s01', 'Secret', 'Draft one', 'draft')"); $x = @simplexml_load_string(rssFeedXml($pdo, 'League & co')); $pdo->rollBack(); $titles = $x ? array_map('strval', $x->xpath('//item/title')) : []; return in_array('Public <one>', $titles, true) && !in_array('Draft one', $titles, true); })());

// ── registry shape ──
echo "registry\n";
foreach (getScoringSystemRegistry() as $key => $def) {
    // breakdown/tooltip may be null (the dispatchers have safe fallbacks) but the keys must exist and non-null values must be callable
    $ok("$key has name/icon/calculate/breakdown/tooltip", !empty($def['name']) && !empty($def['icon']) && isset($def['calculate']) && is_callable($def['calculate']) && array_key_exists('breakdown', $def) && array_key_exists('tooltip', $def) && ($def['breakdown'] === null || is_callable($def['breakdown'])) && ($def['tooltip'] === null || is_callable($def['tooltip'])));
    if (!empty($def['tiebreak'])) $ok("$key tiebreak has metric/level/ahead/both", is_callable($def['tiebreak']['metric'] ?? null) && isset($def['tiebreak']['level'], $def['tiebreak']['ahead'], $def['tiebreak']['both']));
}

// ── badges ──
echo "badges\n";
$cat = badgeCatalog();
$icons = array_column($cat, 'icon');
$ok('every badge icon is unique (' . count($cat) . ' badges)', count($icons) === count(array_unique($icons)), implode(' ', array_keys(array_filter(array_count_values($icons), fn($n) => $n > 1))));
$ok('every catalogue category is in the category order', !array_diff(array_unique(array_column($cat, 'category')), badgeCategoryOrder()));

// /wrapped: light text on an aura's tint must stay readable, whatever colours
// an aura uses. Raw auras painted behind the text gave white on yellow at 1.5:1.
require_once "$root/private/includes/wrapped_personas.php";
$wrText = ['#ffffff', '#FFD700', '#bba6ff', '#e8e3ff', '#c4bbe6', '#b9aee0', '#cbb9ff', '#ffe9a8', '#4fd67a', '#ff9c9c'];
$wrWorst = 99.0; $wrAt = '';
foreach (wrappedAuras() as $a) foreach ($a['grad'] as $c) foreach ($wrText as $t) {
    $cr = (wrappedLuminance($t) + 0.05) / (wrappedLuminance(wrappedTint($c)) + 0.05);
    if ($cr < $wrWorst) { $wrWorst = $cr; $wrAt = "{$a['label']} $c with $t"; }
}
$ok('every /wrapped aura tint keeps slide text at 4.5:1 (worst ' . round($wrWorst, 2) . ')', $wrWorst >= 4.5, $wrAt);
$emitted = [];
foreach (['s01', 's02'] as $s) foreach (array_keys(getSeasonResultsByRacer($pdo, $s)) as $rid) foreach (getRacerBadges($pdo, (int)$rid, $s) as $b) $emitted[$b['title']] = true;
$ok('badge emitters produce catalogue titles only', !array_diff(array_keys($emitted), array_column($cat, 'title')), implode(', ', array_diff(array_keys($emitted), array_column($cat, 'title'))));

// ── replay helpers agree with live calculators ──
echo "scoring\n";
$bad = [];
foreach (['s01', 's02'] as $s) { $rules = getSeasonRules($pdo, $s); foreach (array_keys(getSeasonResultsByRacer($pdo, $s)) as $rid) { $rows = getRacerSeasonRows($pdo, (int)$rid, $s);
    foreach ([['average_attendance', 'calculateAverageAttendanceScore'], ['preseason', 'calculatePreSeasonScore'], ['positional_points', 'calculatePositionalScore'], ['median', 'calculateMedianScore'], ['form', 'calculateFormScore'],
              ['best_n_gps', 'calculateBestNGPsScore'], ['cup_based', 'calculateCupBasedScore'], ['drop_worst', 'calculateDropWorstScore'], ['perfect_hunt', 'calculatePerfectHuntScore'], ['top_12_unique', 'calculateTop12UniqueScore'],
              ['black_box', 'calculateBlackBoxScore'], ['random_cup_draw', 'calculateRandomCupDrawScore']] as [$sys, $fn]) {
        $live = $fn($pdo, (int)$rid, $s, $rules); if ($sys === 'average_attendance' && $live === 0) continue;   // threshold gate lives in the calculator
        $rep = progressiveRacerScore($pdo, $sys, $s, (array)$rules, (int)$rid, $rows);
        if (abs((float)$rep - (float)$live) > 1e-9) $bad[] = "$s/$rid/$sys $rep≠$live";
    } } }
$ok('progressiveRacerScore == live calculators (12 per-racer replays)', !$bad, implode(' ', array_slice($bad, 0, 5)));
// every system's calculator returns a number for every racer (the weird ones included)
$bad = [];
foreach (getScoringSystemRegistry() as $key => $def) foreach (array_keys(getSeasonResultsByRacer($pdo, 's02')) as $rid) { $v = ($def['calculate'])($pdo, (int)$rid, 's02', getSeasonRules($pdo, 's02')); if (!is_numeric($v)) $bad[] = "$key/$rid"; }
$ok('every registry calculate() returns a number on s02 (' . count(getScoringSystemRegistry()) . ' systems)', !$bad, implode(' ', array_slice($bad, 0, 5)));
foreach (['s01', 's02'] as $s) { $sp = seasonPlacements($pdo, $s); $ok("seasonPlacements($s) ranks the qualifiers 1..n", array_values($sp['place']) === range(1, $sp['field'])); }
$t = territorySeason($pdo, 's02');
$ok('territorySeason: every held cup has a holder who is a racer', !array_diff(array_column($t['hold'], 'racer_id'), array_map('intval', $pdo->query("SELECT id FROM racers")->fetchAll(PDO::FETCH_COLUMN))));
$ok('territory events only claim/beat/tie/decay', !array_diff(array_unique(array_column($t['events'], 'type')), ['claim', 'beat', 'tie', 'decay']));
$payload = territoryMapPayload($pdo, 's02');
$ok('territoryMapPayload has one entry per cup (' . count(getMKAllCups()) . ')', count($payload['cups']) === count(getMKAllCups()));

// ── db.php per-request cost ──
echo "database\n";
$dbSrc = file_get_contents("$root/private/includes/db.php");
$counting = 'class CPDO extends PDO { public $n=0; #[\ReturnTypeWillChange] function prepare($q,$o=[]){$this->n++;return parent::prepare($q,$o);} #[\ReturnTypeWillChange] function query($q,...$a){$this->n++;return parent::query($q,...$a);} #[\ReturnTypeWillChange] function exec($q){$this->n++;return parent::exec($q);} }';
$src = str_replace(['new PDO(', '__DIR__', '__FILE__'], ['new CPDO(', var_export("$root/private/includes", true), var_export("$root/private/includes/db.php", true)], $dbSrc);
$probe = "<?php $counting ?>$src<?php echo \$pdo->n;";
$tmp = tempnam(sys_get_temp_dir(), 'dbprobe'); file_put_contents($tmp, $probe);
$runDb = fn() => (int)trim((string)shell_exec('KARTFOLIO_DB=' . escapeshellarg($db) . ' php ' . escapeshellarg($tmp) . ' 2>/dev/null'));
// The settling window: for a few minutes after a schema change the block keeps
// running, because the host's opcache can still be serving the old db.php.
$winPdo = new PDO('sqlite:' . $db); $winPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$winPdo->exec('PRAGMA application_id = ' . time());
$winPdo->exec('DROP TABLE IF EXISTS result_flags');
$runDb();
$ok('inside the settling window, migrations still run and a missing table comes back', (bool)$winPdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='result_flags'")->fetchColumn());
$provisional = (int)$winPdo->query('PRAGMA user_version')->fetchColumn();
$winPdo->exec('PRAGMA application_id = 1');   // the window has passed
$runDb();
$ok('after the window, the signature goes final', (int)$winPdo->query('PRAGMA user_version')->fetchColumn() === ($provisional ^ 1));
$n = $runDb(); unlink($tmp);
$ok("db.php steady state is ≤ 6 statements per request (got $n)", $n > 0 && $n <= 6);

// ── render every public page, warnings are failures ──
echo "pages\n";
$pages = [];
foreach (glob("$root/public_html/*.php") as $f) $pages[basename($f, '.php')] = [];
unset($pages['login'], $pages['logout']);
$variants = ['teams' => ['', 'season=s04'], 'index' => ['', 'season=s01', 'season=s02', 'season=s03', 'season=s04', 'season=s05', 'season=s06', 'anniversary=1'], 'vertical' => ['', 'anniversary=1'], 'racer' => ['id=1', 'id=2'], 'scoring' => ['season=s01', 'season=s02', 'season=s03', 'season=s04', 'season=s05', 'season=s06'], 'secret_santa' => ['', 'season=s06'], 'ceremony' => ['season=s06'], 'notifications' => [''], 'omracer' => ['', 'r=1'], 'badges_overview' => ['season=s02', 'season=s05', 'season=s06'], 'stats' => ['', 'season=s01', 'season=s02', 'season=all'], 'timeline_gp' => ['gp=s02gp01', 'gp=s05gp03', 'gp=s06gp01'], 'cup_detail' => ['cup=mushroom'], 'view_season_report' => ['season=s01', 'season=s02'], 'animate_season' => ['season=s02'], 'wrapped' => ['racer=1'], 'season_chart' => ['season=s02', 'season=s05'], 'mh_dashboard' => ['season=s02'], 'rank_graphic' => ['season=s02'], 'yearbook' => ['', 'season=s01', 'season=s02'], 'cup_mastery' => ['season=s02'], 'territory' => ['', 'season=s01', 'season=s02', 'season=zz'], 'predictions' => [''], 'season' => null];
$racerIds = $pdo->query("SELECT id FROM racers ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
$renderer = tempnam(sys_get_temp_dir(), 'render'); file_put_contents($renderer, '<?php
// Renders one page from the CLI. A page may exit() (a redirect, a "not found"),
// so the verdict is delivered from a shutdown function. No session: pages that
// need an admin redirect and exit, which counts as rendering cleanly.
error_reporting(E_ALL); ini_set("display_errors", "1");
[$_, $file, $qs] = $argv; parse_str($qs, $_GET);
$_SERVER["REQUEST_URI"] = "/" . basename($file, ".php") . ($qs !== "" ? "?$qs" : ""); $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["HTTP_HOST"] = "localhost"; $_SERVER["SERVER_NAME"] = "localhost"; $_SERVER["REMOTE_ADDR"] = "127.0.0.1";
ob_start();
register_shutdown_function(function () {
    $o = (string)ob_get_clean();
    $e = error_get_last();
    if ($e && in_array($e["type"], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) { echo "PROBLEM fatal: " . $e["message"] . " @" . basename($e["file"]) . ":" . $e["line"]; return; }
    if (preg_match_all("/(?:Fatal error|Parse error|Warning|Notice|Deprecated): [^\\n]{0,180}/", $o, $m)) { echo "PROBLEM " . implode(" | ", array_slice(array_unique($m[0]), 0, 3)); return; }
    echo "ok";
});
require $file;');
foreach ($pages as $name => $_) {
    $qsList = $variants[$name] ?? [''];
    foreach ($qsList as $qs) {
        $qs = str_replace('id=1', 'id=' . ($racerIds[0] ?? 1), str_replace('id=2', 'id=' . ($racerIds[1] ?? 1), $qs));
        $out = trim((string)shell_exec('cd ' . escapeshellarg("$root/public_html") . ' && KARTFOLIO_DB=' . escapeshellarg($db) . ' php ' . escapeshellarg($renderer) . ' ' . escapeshellarg("$root/public_html/$name.php") . ' ' . escapeshellarg($qs) . ' 2>&1 | tail -1'));
        $ok("$name.php" . ($qs !== '' ? "?$qs" : ''), $out === 'ok', $out);
    }
}
unlink($renderer);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
