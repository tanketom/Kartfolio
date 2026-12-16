<?php
/**
 * Secret Santa (`secret_santa`), the casual holiday season: your best
 * SANTA_DEFAULT_BEST_N (`sn_best_n`) GPs, plus one present from your Secret Santa.
 *
 * The draw is one loop through everyone who raced last season (the commissioner
 * can tick people in or out on Admin → Secret Santa): A gives to B, B to C, and
 * the last back to A. So nobody draws themselves and no two people give to each
 * other; a draw of fewer than three is refused.
 *
 * A present is sealed at the giftee's first race of the season, with a value
 * inside: one GP score from their Santa, the Santa's best GP of the season so far
 * or their career average (rounded) if that is higher, so opening early is never
 * worse than the Santa's usual. Someone outside the draw (a newcomer) gets a
 * present from the OMK worth the league average, and gives none.
 *
 * A sealed present counts only once its owner has opened it (a click, with their
 * profile code, on /secret-santa). One nobody opened opens itself when the season
 * is over: kind gifts only. Who gave what is revealed when the season is archived
 * (the awards night).
 *
 * Draws and presents are stored, not replayed, like team memberships: a present
 * is a social fact once it is sealed, and correcting an old result must not
 * quietly change what someone unwrapped.
 */
require_once __DIR__ . '/gp_logic.php';

const SANTA_DEFAULT_BEST_N = 4;

function santaKnobs(array $rules): array {
    return ['best_n' => max(1, min(20, (int)($rules['sn_best_n'] ?? SANTA_DEFAULT_BEST_N)))];
}

// ── The draw (pure) ──────────────────────────────────────────────────────

/** [giver => giftee] for an order: each gives to the next, the last to the first. */
function santaLoopFromOrder(array $order): array {
    $order = array_values(array_map('intval', $order));
    $n = count($order);
    $loop = [];
    for ($i = 0; $i < $n; $i++) $loop[$order[$i]] = $order[($i + 1) % $n];
    return $loop;
}

/** A fair shuffle (random_int), then one loop. */
function santaDrawLoop(array $ids): array {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    for ($i = count($ids) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    }
    return santaLoopFromOrder($ids);
}

/**
 * True when $loop is a proper Secret Santa draw: three or more people, each
 * gives once and gets once, nobody gives to themselves, no two give to each
 * other, and it is a single loop through everyone.
 */
function santaLoopValid(array $loop): bool {
    $n = count($loop);
    if ($n < 3) return false;
    $givers = array_map('intval', array_keys($loop));
    $giftees = array_map('intval', array_values($loop));
    sort($givers); sort($giftees);
    if ($givers !== $giftees) return false;
    foreach ($loop as $g => $t) {
        if ((int)$g === (int)$t) return false;
        if ((int)($loop[$t] ?? -1) === (int)$g) return false;
    }
    $start = array_key_first($loop); $at = $start; $steps = 0;
    do { $at = $loop[$at]; $steps++; } while ($at !== $start && $steps <= $n);
    return $steps === $n;
}

/**
 * What a present is worth when it is sealed. $giverPoints: the Santa's GP points
 * this season up to the giftee's first race; $giverAvg: the Santa's career
 * average before the season (null if they have none). An OMK present ($omk) is
 * the league average. Always a whole number.
 */
function santaPresentValue(array $giverPoints, ?float $giverAvg, float $leagueAvg, bool $omk = false): int {
    if ($omk) return (int)round($leagueAvg);
    $best = $giverPoints ? max(array_map('intval', $giverPoints)) : 0;
    return max($best, (int)round($giverAvg ?? $leagueAvg));
}

/** Sum of the best $n of a list of GP points. */
function santaBestN(array $points, int $n): int {
    rsort($points);
    return (int)array_sum(array_slice(array_map('intval', $points), 0, $n));
}

// ── The season (pure) ────────────────────────────────────────────────────

/**
 * The whole season, pure, so bin/check.php can test it on rows it made up.
 *
 * $rows: racer_id, gpid, gp_points, race_date. $presents: [giftee => ['value',
 * 'giver' (id or null for the OMK), 'sealed_gpid', 'opened_at' (Y-m-d H:i:s or
 * null), 'opened_by']]. $over: the season has ended, so every sealed present counts.
 *
 * Returns 'racers' => [rid => score, best (best-N sum), top (best single GP),
 * gps, counted (gpids of the best N), present (null, or the row plus 'counts')],
 * 'frames' => [gpid => [rid => ['score', 'gps']]], 'knobs'.
 * In the frames a present counts from the first GP at or after its opening, and
 * always in the last frame once it counts at all, so the last frame is the table.
 */
function santaFromRows(array $rows, array $presents, array $k, bool $over): array {
    usort($rows, fn($a, $b) => strcmp((string)$a['race_date'], (string)$b['race_date']) ?: strnatcmp((string)$a['gpid'], (string)$b['gpid']) ?: ((int)$a['racer_id'] <=> (int)$b['racer_id']));
    $n = $k['best_n'];
    $counts = function (?array $p) use ($over): bool {
        return $p !== null && ($over || !empty($p['opened_at']));
    };

    $pts = []; $byGp = []; $gpDate = [];
    foreach ($rows as $r) {
        $g = (string)$r['gpid'];
        $byGp[$g][] = $r;
        if (!isset($gpDate[$g])) $gpDate[$g] = (string)$r['race_date'];
    }
    $last = $byGp ? array_key_last($byGp) : null;

    $frames = []; $soFar = []; $gpsSoFar = [];
    foreach ($byGp as $g => $list) {
        foreach ($list as $r) {
            $rid = (int)$r['racer_id'];
            $soFar[$rid][] = (int)$r['gp_points'];
            $gpsSoFar[$rid] = ($gpsSoFar[$rid] ?? 0) + 1;
        }
        $frames[$g] = [];
        foreach ($soFar as $rid => $list2) {
            $p = $presents[$rid] ?? null;
            $add = 0;
            if ($counts($p)) {
                $openedBy = (string)($p['opened_at'] ?? '');
                if ($g === $last || ($openedBy !== '' && strcmp($openedBy, $gpDate[$g]) <= 0)) $add = (int)$p['value'];
            }
            $frames[$g][$rid] = ['score' => (float)(santaBestN($list2, $n) + $add), 'gps' => $gpsSoFar[$rid]];
        }
    }

    $racers = [];
    foreach ($rows as $r) $pts[(int)$r['racer_id']][(string)$r['gpid']] = (int)$r['gp_points'];
    foreach ($pts as $rid => $byG) {
        arsort($byG);
        $best = santaBestN(array_values($byG), $n);
        $p = $presents[$rid] ?? null;
        $c = $counts($p);
        $racers[$rid] = [
            'score' => $best + ($c ? (int)$p['value'] : 0), 'best' => $best, 'top' => (int)max($byG),
            'gps' => count($byG), 'counted' => array_slice(array_keys($byG), 0, $n),
            'present' => $p === null ? null : $p + ['counts' => $c],
        ];
    }
    return ['racers' => $racers, 'frames' => $frames, 'knobs' => $k];
}

// ── The season (database) ────────────────────────────────────────────────

function santaDraw(PDO $pdo, string $season_id): array {
    try {
        $st = $pdo->prepare("SELECT giver_id, giftee_id FROM santa_draw WHERE season_id = ?");
        $st->execute([$season_id]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['giver_id']] = (int)$r['giftee_id'];
        return $out;
    } catch (PDOException $e) { return []; }
}

function santaPresents(PDO $pdo, string $season_id): array {
    try {
        $st = $pdo->prepare("SELECT * FROM santa_presents WHERE season_id = ?");
        $st->execute([$season_id]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['giftee_id']] = ['value' => (int)$r['value'], 'giver' => $r['giver_id'] === null ? null : (int)$r['giver_id'],
                'sealed_gpid' => (string)$r['sealed_gpid'], 'opened_at' => $r['opened_at'], 'opened_by' => $r['opened_by']];
        }
        return $out;
    } catch (PDOException $e) { return []; }
}

/** The season is over: archived, or past its end date. Every sealed present then counts. */
function santaSeasonOver(array $rules, ?string $today = null): bool {
    $today ??= date('Y-m-d');
    $end = substr((string)($rules['end_date'] ?? ''), 0, 10);
    return ($rules['status'] ?? '') === 'archived' || ($end !== '' && $today > $end);
}

/** Who gave what is public once the season is archived, the awards night. */
function santaRevealed(array $rules): bool {
    return ($rules['status'] ?? '') === 'archived';
}

/** The whole season, once per request and setting. */
function santaSeason(PDO $pdo, string $season_id, array $rules, ?string $today = null): array {
    static $cache = [];
    $k = santaKnobs($rules);
    $over = santaSeasonOver($rules, $today);
    $key = $season_id . '|' . $k['best_n'] . '|' . (int)$over;
    if (isset($cache[$key])) return $cache[$key];
    $rows = [];
    foreach (getSeasonResultsByRacer($pdo, $season_id) as $list) foreach ($list as $r) $rows[] = $r;
    return $cache[$key] = santaFromRows($rows, santaPresents($pdo, $season_id), $k, $over)
        + ['draw' => santaDraw($pdo, $season_id), 'over' => $over];
}

/**
 * Seal a present for everyone who has raced and has none, and once the season
 * is over mark the unopened ones as opened by the OMK. Called after every saved
 * GP and by santaSyncIfNeeded(); safe any time. Returns the number sealed.
 * The value depends only on results up to the giftee's first race, so sealing
 * late gives the same number as sealing on the night.
 */
function santaSync(PDO $pdo, string $season_id, ?string $today = null): int {
    $rules = getSeasonRules($pdo, $season_id);
    if (($rules['scoring_system'] ?? '') !== 'secret_santa') return 0;
    $st = $pdo->prepare("SELECT racer_id, gpid, gp_points, race_date FROM results WHERE gpid LIKE ?");
    $st->execute([$season_id . '%']);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    usort($rows, fn($a, $b) => strcmp((string)$a['race_date'], (string)$b['race_date']) ?: strnatcmp((string)$a['gpid'], (string)$b['gpid']));

    $first = [];
    foreach ($rows as $r) { $rid = (int)$r['racer_id']; if (!isset($first[$rid])) $first[$rid] = $r; }
    $have = santaPresents($pdo, $season_id);
    $santaOf = array_flip(santaDraw($pdo, $season_id));   // giftee => giver
    $base = hauntedGhostBase($pdo, $season_id);

    $sealed = 0;
    $ins = $pdo->prepare("INSERT OR IGNORE INTO santa_presents (season_id, giftee_id, giver_id, value, sealed_gpid) VALUES (?, ?, ?, ?, ?)");
    foreach ($first as $rid => $f) {
        if (isset($have[$rid])) continue;
        $giver = $santaOf[$rid] ?? null;
        $points = [];
        if ($giver !== null) {
            foreach ($rows as $r) {
                if ((int)$r['racer_id'] !== $giver) continue;
                if (strcmp((string)$r['race_date'], (string)$f['race_date']) > 0 && $r['gpid'] !== $f['gpid']) continue;
                $points[] = (int)$r['gp_points'];
            }
        }
        $value = santaPresentValue($points, $giver !== null ? ($base['per'][$giver] ?? null) : null, (float)$base['league'], $giver === null);
        $ins->execute([$season_id, $rid, $giver, $value, $f['gpid']]);
        $sealed += $ins->rowCount();
    }
    if (santaSeasonOver($rules, $today)) {
        $end = substr((string)($rules['end_date'] ?? ''), 0, 10) ?: date('Y-m-d');
        $pdo->prepare("UPDATE santa_presents SET opened_at = ?, opened_by = 'omk' WHERE season_id = ? AND opened_at IS NULL")
            ->execute([$end . ' 23:59:59', $season_id]);
    }
    return $sealed;
}

/**
 * santaSync() when there is something to do: a racer with no present yet, or an
 * unopened present after the season. Two cheap queries, at most once a request,
 * never throws. The pages that show the season call it first.
 */
function santaSyncIfNeeded(PDO $pdo, string $season_id): void {
    static $done = [];
    if (isset($done[$season_id])) return;
    $done[$season_id] = true;
    try {
        $rules = getSeasonRules($pdo, $season_id);
        if (($rules['scoring_system'] ?? '') !== 'secret_santa') return;
        $st = $pdo->prepare("SELECT COUNT(DISTINCT racer_id) FROM results WHERE gpid LIKE ?");
        $st->execute([$season_id . '%']);
        $raced = (int)$st->fetchColumn();
        $st = $pdo->prepare("SELECT COUNT(*), SUM(opened_at IS NULL) FROM santa_presents WHERE season_id = ?");
        $st->execute([$season_id]);
        [$have, $unopened] = $st->fetch(PDO::FETCH_NUM);
        if ($raced > (int)$have || (santaSeasonOver($rules) && (int)$unopened > 0)) santaSync($pdo, $season_id);
    } catch (Throwable $e) {
        error_log('secret santa sync: ' . $e->getMessage());
    }
}

/** Open a racer's present. True when it was wrapped and is now open. */
function santaOpenPresent(PDO $pdo, string $season_id, int $racer_id, ?string $now = null): bool {
    $st = $pdo->prepare("UPDATE santa_presents SET opened_at = ?, opened_by = 'racer' WHERE season_id = ? AND giftee_id = ? AND opened_at IS NULL");
    $st->execute([$now ?? date('Y-m-d H:i:s'), $season_id, $racer_id]);
    return $st->rowCount() === 1;
}

/** Racers who raced in the season before this one (the default draw), not retired. */
function santaDefaultPool(PDO $pdo, string $season_id): array {
    $st = $pdo->prepare("SELECT season_id FROM season_meta WHERE season_id < ? ORDER BY season_id DESC");
    $st->execute([$season_id]);
    $has = $pdo->prepare("SELECT DISTINCT x.racer_id FROM results x JOIN racers r ON r.id = x.racer_id WHERE x.gpid LIKE ? AND COALESCE(r.is_retired, 0) = 0");
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $prev) {
        $has->execute([$prev . '%']);
        $ids = array_map('intval', $has->fetchAll(PDO::FETCH_COLUMN));
        if ($ids) { sort($ids); return $ids; }
    }
    return [];
}

/**
 * Make (or remake) the draw. Refused with fewer than three, and once any present
 * has been sealed, because then someone's present already came from this draw.
 */
function santaMakeDraw(PDO $pdo, string $season_id, array $ids): array {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (count($ids) < 3) throw new RuntimeException('A Secret Santa draw needs at least three racers.');
    if (santaPresents($pdo, $season_id)) throw new RuntimeException('Presents have already been sealed from this draw, so it can no longer be redrawn.');
    $loop = santaDrawLoop($ids);
    if (!santaLoopValid($loop)) throw new RuntimeException('The draw did not make one loop. Try again.');
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM santa_draw WHERE season_id = ?")->execute([$season_id]);
        $ins = $pdo->prepare("INSERT INTO santa_draw (season_id, giver_id, giftee_id) VALUES (?, ?, ?)");
        foreach ($loop as $g => $t) $ins->execute([$season_id, $g, $t]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $loop;
}

/**
 * What a Santa's present for their giftee is worth right now: sealed (fixed), or
 * what it would be if the giftee raced today. ['giftee', 'value', 'sealed', 'opened'].
 */
function santaGiverView(PDO $pdo, string $season_id, int $giver): ?array {
    $draw = santaDraw($pdo, $season_id);
    if (!isset($draw[$giver])) return null;
    $giftee = $draw[$giver];
    $p = santaPresents($pdo, $season_id)[$giftee] ?? null;
    if ($p) return ['giftee' => $giftee, 'value' => (int)$p['value'], 'sealed' => true, 'opened' => !empty($p['opened_at'])];
    $points = array_map(fn($r) => (int)$r['gp_points'], getRacerSeasonRows($pdo, $giver, $season_id));
    $base = hauntedGhostBase($pdo, $season_id);
    return ['giftee' => $giftee, 'value' => santaPresentValue($points, $base['per'][$giver] ?? null, (float)$base['league']), 'sealed' => false, 'opened' => false];
}

/** Santa hats on the portraits and trading cards of a Secret Santa season. */
function santaHats(PDO $pdo, string $season_id): bool {
    return (getSeasonRules($pdo, $season_id)['scoring_system'] ?? '') === 'secret_santa';
}

// ── Badges ───────────────────────────────────────────────────────────────

/**
 * The Secret Santa badges for one season: [rid => [catalogue key => true]], or
 * [] off a Secret Santa season. The dates land as soon as they happen; Milk and
 * Cookies and Left Under the Tree wait for the season to end; the two about
 * GIVING wait until it is archived, because a badge on a profile is public and
 * would give the draw away.
 */
function santaBadgeFacts(PDO $pdo, string $season_id, ?string $today = null): array {
    $rules = getSeasonRules($pdo, $season_id);
    if (($rules['scoring_system'] ?? '') !== 'secret_santa') return [];
    $over = santaSeasonOver($rules, $today);
    $presents = santaPresents($pdo, $season_id);
    $out = []; $top = [];
    foreach (getSeasonResultsByRacer($pdo, $season_id) as $rid => $rows) {
        foreach ($rows as $r) {
            $md = substr((string)$r['race_date'], 5, 5);
            if (in_array($md, ['12-24', '12-25', '12-26'], true)) $out[$rid]['santa_home'] = true;
            if (in_array($md, ['12-31', '01-01'], true)) $out[$rid]['santa_new_year'] = true;
            $top[$rid] = max($top[$rid] ?? 0, (int)$r['gp_points']);
        }
    }
    foreach ($presents as $rid => $p) {
        if ($p['opened_by'] === 'racer' && substr((string)$p['opened_at'], 5, 5) === '12-24') $out[$rid]['santa_eve'] = true;
        if ($over && (int)$p['value'] > ($top[$rid] ?? 0)) $out[$rid]['santa_cookies'] = true;
        if ($over && $p['opened_by'] === 'omk') $out[$rid]['santa_under_tree'] = true;
    }
    if (santaRevealed($rules)) {
        $given = array_filter($presents, fn($p) => $p['giver'] !== null);
        if ($given) {
            $best = max(array_map(fn($p) => (int)$p['value'], $given));
            $avg = hauntedGhostBase($pdo, $season_id)['per'];
            foreach ($given as $p) {
                if ((int)$p['value'] === $best) $out[$p['giver']]['santa_generous'] = true;
                if (isset($avg[$p['giver']]) && (int)$p['value'] > (int)round($avg[$p['giver']])) $out[$p['giver']]['santa_made_it_count'] = true;
            }
        }
    }
    return $out;
}

// ── Registry hooks ───────────────────────────────────────────────────────

function calculateSantaScore($pdo, $racer_id, $season_id, $rules) {
    return santaSeason($pdo, $season_id, (array)$rules)['racers'][(int)$racer_id]['score'] ?? 0;
}

function breakdownSanta($pdo, $racer_id, $season_id, $rules) {
    $s = santaSeason($pdo, $season_id, (array)$rules);
    $x = $s['racers'][(int)$racer_id] ?? null;
    $p = $x['present'] ?? null;
    return [
        'best' => $x['best'] ?? 0, 'best_n' => $s['knobs']['best_n'], 'gps' => $x['gps'] ?? 0, 'top' => $x['top'] ?? 0,
        'counted' => $x['counted'] ?? [],
        'present' => $p === null ? 'none' : ($p['counts'] ? 'open' : 'wrapped'),
        'present_value' => $p !== null && $p['counts'] ? (int)$p['value'] : null,
        'omk' => $p !== null && $p['giver'] === null,
    ];
}

function tooltipSanta(array $c, $score): string {
    $n = (int)($c['best_n'] ?? SANTA_DEFAULT_BEST_N);
    $gps = (int)($c['gps'] ?? 0);
    if ($gps === 0) return 'Not raced yet · the first race earns a present';
    $own = sprintf('Best %d GP%s: %d', min($n, $gps), min($n, $gps) === 1 ? '' : 's', (int)($c['best'] ?? 0));
    if (($c['present'] ?? 'none') === 'wrapped') return $own . ' · 🎁 a present is waiting, still wrapped';
    if (($c['present'] ?? 'none') === 'open') return $own . ' + present ' . (int)$c['present_value'] . (!empty($c['omk']) ? ' from the OMK' : ' from a Secret Santa');
    return $own;
}

/** The standings print "207 🎁" while a present is waiting; the number alone once it is open. */
function displaySanta(array $c, $score): ?string {
    return ($c['present'] ?? '') === 'wrapped' ? scoreNum($score) . ' 🎁' : null;
}

/** Presents opened in the last three days, newest first; otherwise how many are waiting. */
function bannerSanta(PDO $pdo, string $season_id): ?array {
    $rules = getSeasonRules($pdo, $season_id);
    if (santaRevealed($rules)) return null;
    $names = racerNamesMap($pdo);
    $recent = [];
    $wrapped = 0;
    $since = date('Y-m-d H:i:s', strtotime('-3 days'));
    foreach (santaPresents($pdo, $season_id) as $rid => $p) {
        if (empty($p['opened_at'])) { $wrapped++; continue; }
        if ($p['opened_by'] === 'racer' && strcmp((string)$p['opened_at'], $since) >= 0) $recent[(string)$p['opened_at'] . '|' . $rid] = [$rid, $p['value']];
    }
    krsort($recent);
    if ($recent) {
        $bits = array_map(fn($x) => ($names[$x[0]] ?? '?') . ' ' . $x[1], array_slice(array_values($recent), 0, 5));
        return ['icon' => '🎁', 'title' => count($recent) === 1 ? 'A present has been opened' : 'Presents have been opened',
                'text' => implode(' · ', $bits) . ($wrapped ? '. ' . $wrapped . ' still wrapped.' : '.'), 'link' => '/secret-santa'];
    }
    if ($wrapped && !santaSeasonOver($rules)) {
        return ['icon' => '🎁', 'title' => $wrapped . ($wrapped === 1 ? ' present is' : ' presents are') . ' waiting to be opened',
                'text' => 'Race once and your present from your Secret Santa is sealed. Open it on the Secret Santa page and it counts.', 'link' => '/secret-santa'];
    }
    return null;
}

/** On the GP page: the racers whose first race this was earned their present here. */
function santaGpNotes(PDO $pdo, string $season_id, string $gpid): array {
    $out = [];
    foreach (santaPresents($pdo, $season_id) as $rid => $p) {
        if ($p['sealed_gpid'] !== $gpid) continue;
        $out[(int)$rid] = empty($p['opened_at'])
            ? ['plain', '🎁 earned a present here, still wrapped']
            : ['bonus', '🎁 earned a present here: ' . (int)$p['value'] . ($p['giver'] === null ? ' from the OMK' : ' from a Secret Santa')];
    }
    return $out;
}
