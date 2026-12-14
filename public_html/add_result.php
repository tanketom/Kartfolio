<?php
/**
 * Add Result - The Complete Edition
 * Features: Split Cup List, Auto-GPID, Smart Auto-Fill
 * Path: /cdnmk/public_html/add_result.php
 */
require_once __DIR__ . '/../private/includes/db.php';
require_once __DIR__ . '/../private/includes/gp_logic.php';
require_once __DIR__ . '/../private/includes/settings.php';
require_once __DIR__ . '/../private/includes/csrf.php';
require_once __DIR__ . '/../private/includes/mk_data.php';

// (is_monster is created by db.php's versioned migration block.)

// 1. Fetch Racers (with favorites for auto-fill)
$racerQuery = $pdo->query("
    SELECT r.id, r.name, r.nickname,
    (SELECT character_used FROM results WHERE racer_id = r.id ORDER BY race_date DESC, id DESC LIMIT 1) as fav_char,
    (SELECT kart_setup FROM results WHERE racer_id = r.id ORDER BY race_date DESC, id DESC LIMIT 1) as fav_kart
    FROM racers r ORDER BY r.name ASC
")->fetchAll();

// 2. Cups grouped by source for the dropdown, with emoji prefixes.
$mk8Cups = [];
foreach (getMKCupsByGroup() as $group => $cups) {
    $labelled = [];
    foreach ($cups as $cup) {
        $labelled[$cup] = getMKCupEmoji($cup) . ' ' . $cup;
    }
    ksort($labelled);
    $mk8Cups[$group] = $labelled;
}

$mk8Characters = getMKCharacters();

// Pre-fill from the What Cup? modal: ?cup=X&r1=ID&r2=ID&…&rN=ID&monster=ID
// (N = MK_MAX_HUMAN_PLAYERS)
$prefillCup = trim($_GET['cup'] ?? '');
$prefillRacers = [];
for ($i = 1; $i <= MK_MAX_HUMAN_PLAYERS; $i++) {
    $val = (int)($_GET["r$i"] ?? 0);
    $prefillRacers[$i] = $val > 0 ? $val : null;
}
$prefillMonsterId = (int)($_GET['monster'] ?? 0) ?: null;

// 3. Auto-Increment GPID Logic (sXXgpXX)
$currentSeason = getCurrentSeasonNumber();
$gpidStmt = $pdo->prepare("SELECT gpid FROM results WHERE gpid LIKE ? ORDER BY LENGTH(gpid) DESC, gpid DESC LIMIT 1");
$gpidStmt->execute([$currentSeason . "%"]);
$lastGPID = $gpidStmt->fetchColumn();

if ($lastGPID && preg_match('/gp(\d+)$/', $lastGPID, $matches)) {
    $nextNum = intval($matches[1]) + 1;
    $nextGPID = $currentSeason . 'gp' . str_pad($nextNum, 2, '0', STR_PAD_LEFT);
} else {
    $nextGPID = $currentSeason . 'gp01';
}

$message = "";

// A rendered POST is always a FAILED POST — a good one redirects — so these
// are the values to hand back. A wrong wall code used to blank the whole
// form, and eight racers had to be typed in again. The wall code itself is
// deliberately never repopulated.
$isFailedPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
$old = function (string $key, $default = '') use ($isFailedPost) {
    return $isFailedPost ? ($_POST[$key] ?? $default) : $default;
};

// 4. Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    // Verify wall code — throttled to 10 wrong codes per IP per 10 minutes
    // so the 4-digit space can't be brute-forced by a script.
    $expectedCode = trim((string)getSetting($pdo, 'wall_code', ''));   // empty = entry locked until an admin sets one
    $submittedCode = trim($_POST['wall_code'] ?? '');
    $submitterIp = clientIp();

    $wcCount = $pdo->prepare("
        SELECT COUNT(*) FROM auth_throttle
        WHERE ip = ? AND action = 'wall_code' AND attempted_at > datetime('now', '-10 minutes')
    ");
    $wcCount->execute([$submitterIp]);
    $wallCodeLocked = (int)$wcCount->fetchColumn() >= 10;
    $wallCodeOk = $expectedCode !== '' && !$wallCodeLocked && hash_equals($expectedCode, $submittedCode);

    // Count how many racer slots are actually filled in. A GP needs at
    // least 3 racers — anything less isn't really a Grand Prix.
    $filledRacers = 0;
    for ($i = 1; $i <= MK_MAX_HUMAN_PLAYERS; $i++) {
        if (!empty($_POST["racer_$i"])) $filledRacers++;
    }

    // GPIDs are lowercase by construction and every season filter is
    // `gpid LIKE 's04%'` against a case-sensitive LIKE (db.php), so a typed
    // or autocapitalised "S04gp23" saves fine and then appears on no page at
    // all. Normalise, then insist on the shape the /timeline route accepts.
    $gpid = strtolower(trim((string)($_POST['gpid'] ?? '')));

    // The same racer in two rows, and a GP submitted twice (double-tap, or
    // back-then-resubmit), both silently double someone's points and GP
    // count. /admin/audit exists to find these after the fact; better not to
    // make them. Only the racers on THIS form are checked, so adding a
    // late-arriving racer to an existing GP still works.
    $chosen = []; $dupRacer = false;
    for ($i = 1; $i <= MK_MAX_HUMAN_PLAYERS; $i++) {
        $rid = (int)($_POST["racer_$i"] ?? 0);
        if ($rid <= 0) continue;
        if (isset($chosen[$rid])) $dupRacer = true;
        $chosen[$rid] = true;
    }
    $alreadyIn = [];
    if ($chosen && $gpid !== '') {
        $ph = implode(',', array_fill(0, count($chosen), '?'));
        $dupStmt = $pdo->prepare("SELECT r.name FROM results res JOIN racers r ON r.id = res.racer_id WHERE res.gpid = ? AND res.racer_id IN ($ph) ORDER BY r.name");
        $dupStmt->execute(array_merge([$gpid], array_keys($chosen)));
        $alreadyIn = $dupStmt->fetchAll(PDO::FETCH_COLUMN);
    }

    if ($expectedCode === '') {
        $message = "Result entry is locked until an admin sets the wall code (Admin → Settings).";
    } elseif ($wallCodeLocked) {
        $message = "Too many wrong codes. Wait 10 minutes and try again.";
    } elseif (!$wallCodeOk) {
        $pdo->prepare("INSERT INTO auth_throttle (ip, action) VALUES (?, 'wall_code')")->execute([$submitterIp]);
        $message = "Wrong wall code. Check the Gameslab wall and try again.";
    } elseif ($filledRacers < 3) {
        $message = "A Grand Prix needs at least 3 racers. You filled in $filledRacers.";
    } elseif (!preg_match('/^s[0-9]+gp[0-9]+$/', $gpid)) {
        $message = "GPID must look like {$nextGPID} — season, then 'gp', then the GP number.";
    } elseif ($dupRacer) {
        $message = "The same racer is in two rows. Each racer races once per GP.";
    } elseif ($alreadyIn) {
        $message = "Already saved: " . implode(', ', $alreadyIn) . " " . (count($alreadyIn) === 1 ? "is" : "are")
                 . " in {$gpid} already. Use a new GPID for a new GP, or Admin → Manage Results to correct this one.";
    } else {
    $pdo->beginTransaction();
    try {
        $packRacers = [];
        for ($i = 1; $i <= MK_MAX_HUMAN_PLAYERS; $i++) {
            if (!empty($_POST["racer_$i"])) {
                $stmt = $pdo->prepare("INSERT INTO results (gpid, racer_id, gp_points, rank, character_used, kart_setup, cup_name, is_lol, is_monster, race_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([
                    $gpid,
                    $_POST["racer_$i"],
                    $_POST["points_$i"],
                    $_POST["rank_$i"],
                    $_POST["char_$i"],
                    $_POST["kart_$i"],
                    $_POST['cup_name'],
                    isset($_POST["lol_$i"])     ? 1 : 0,
                    isset($_POST["monster_$i"]) ? 1 : 0,
                    $_POST['race_date']
                ]);
                $packRacers[] = (int)$_POST["racer_$i"];
            }
        }
        // Sticker packs: one per racer per GP (no-op before the stickers epoch).
        require_once __DIR__ . '/../private/includes/stickers.php';
        grantGpPacks($pdo, $gpid, $packRacers);
        $pdo->commit();
        // The Real Monster Was Yourself: a bonus pack for everyone who beat
        // their ghost in this GP (no-op on any other system).
        try {
            hauntedGrantPacks($pdo, $gpid);
        } catch (Throwable $e) { error_log('haunted packs: ' . $e->getMessage()); }
        // Team seasons: anyone new joins a team on their first race, and the
        // halfway swap happens with the first GP after its date (no-op otherwise).
        try {
            require_once __DIR__ . '/../private/includes/team_season.php';
            teamSeasonSync($pdo, preg_replace('/gp\d+$/', '', $gpid));
        } catch (Throwable $e) { error_log('team season: ' . $e->getMessage()); }
        // Secret Santa: a present is sealed at each racer's first race (no-op otherwise).
        try {
            santaSync($pdo, preg_replace('/gp\d+$/', '', $gpid));
        } catch (Throwable $e) { error_log('secret santa: ' . $e->getMessage()); }
        // Push notifications: the result, and any Secret Santa present it sealed.
        // Sent after the redirect has gone, so saving never waits on a push service.
        try {
            require_once __DIR__ . '/../private/includes/webpush.php';
            pushAfterGpSaved($pdo, $gpid);
        } catch (Throwable $e) { error_log('push: ' . $e->getMessage()); }
        // OMKredits: pay the race weeks and settle any bribes this GP used up.
        try {
            require_once __DIR__ . '/../private/includes/settings.php';
            if (moduleEnabled($pdo, 'omk')) {
                require_once __DIR__ . '/../private/includes/omk.php';
                omkAfterGpSaved($pdo, $gpid);
            }
        } catch (Throwable $e) { error_log('omk: ' . $e->getMessage()); }
        // Badge sightings for "new this week" on the homepage — never lets a
        // badge hiccup break result entry.
        try {
            require_once __DIR__ . '/../private/includes/badges.php';
            recordBadgeSightings($pdo, preg_replace('/gp\d+$/', '', $gpid), $gpid, substr((string)$_POST['race_date'], 0, 10));
        } catch (Throwable $e) { error_log('badge sightings: ' . $e->getMessage()); }
        // Land on the GP's own page rather than the homepage with a
        // ?success=1 that nothing has ever read: /timeline/<gpid> is already
        // a full single-GP recap, so "did that save?" answers itself.
        header("Location: /timeline/" . rawurlencode($gpid));
        exit;
    } catch (Exception $e) {
        $pdo->rollBack();
        $message = "Error: " . $e->getMessage();
    }
    } // end wall code check
}

$pageTitle = "Log Results - Kartfolio";
$extraCss = '<link rel="stylesheet" href="/assets/css/pages.css">';
include __DIR__ . '/../private/templates/header.php';
?>

<div class="stats-container">
    <h1 class="add-result-title">Log Grand Prix</h1>

    <?php if($message): ?><div class="badge add-result-error"><?= htmlspecialchars($message) ?></div><?php endif; ?>

    <form method="POST" id="gp-form">
        <?= csrf_field() ?>
        <div class="gp-meta-grid">
            <div class="meta-item">
                <label>GPID (Auto-filled)</label>
                <input type="text" name="gpid" value="<?= htmlspecialchars((string)$old('gpid', $nextGPID)) ?>"
                       required pattern="[sS][0-9]+[gG][pP][0-9]+" title="Season and GP, e.g. <?= htmlspecialchars($nextGPID) ?>"
                       class="add-result-gpid-input">
            </div>
            
            <div class="meta-item">
                <label for="ar-cup">Cup Selection</label>
                <select name="cup_name" id="ar-cup" required class="add-result-cup-select">
                    <option value="">- Select Cup -</option>
                    <?php foreach($mk8Cups as $group => $cups): ?>
                        <optgroup label="<?= $group ?>">
                            <?php foreach($cups as $val => $label): ?>
                                <option value="<?= $val ?>" <?= (string)$old('cup_name', $prefillCup) === (string)$val ? 'selected' : '' ?>><?= $label ?> Cup</option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="meta-item">
                <label for="ar-date">Race Date</label>
                <input type="date" name="race_date" id="ar-date" value="<?= htmlspecialchars((string)$old('race_date', date('Y-m-d'))) ?>" required>
            </div>
        </div>

        <div class="add-result-table-wrap">
            <!-- The width lives in pages.css so the ≤768px card layout can
                 drop it; as an inline style it beat the media query and every
                 "card" stayed 800px wide inside a sideways-scrolling box. -->
            <table class="admin-table add-result-table">
                <thead>
                    <tr>
                        <th style="width: 25%;">Racer</th>
                        <th style="width: 90px;">Pts</th>
                        <th style="width: 70px;">Rank</th>
                        <th style="width: 25%;">Character</th>
                        <th>Kart Setup</th>
                        <th width="50">LOL</th>
                        <th width="60">👹 Monster</th>
                    </tr>
                </thead>
                <tbody>
                    <?php for($i=1;$i<=MK_MAX_HUMAN_PLAYERS;$i++):
                        $prefRid = $prefillRacers[$i] ?? null;
                        $rowRid  = (string)$old("racer_$i", $prefRid === null ? '' : (string)$prefRid);
                        $rowClass = $rowRid !== '' ? 'active-row' : 'inactive-row';
                    ?>
                    <tr id="row_<?= $i ?>" class="input-row <?= $rowClass ?>">
                        <td data-label="Racer">
                            <select name="racer_<?= $i ?>" id="r_<?= $i ?>" aria-label="Racer, row <?= $i ?>" onchange="activateRow(<?= $i ?>); autoFill(<?= $i ?>)" class="racer-select">
                                <option value="">- Empty Slot -</option>
                                <?php foreach($racerQuery as $r): ?>
                                    <option value="<?= $r['id'] ?>"
                                            data-name="<?= htmlspecialchars($r['name']) ?>"
                                            data-nick="<?= htmlspecialchars((string)($r['nickname'] ?? '')) ?>"
                                            data-char="<?= htmlspecialchars((string)($r['fav_char'] ?? '')) ?>"
                                            data-kart="<?= htmlspecialchars((string)($r['fav_kart'] ?? '')) ?>"
                                            <?= $rowRid !== '' && (string)$r['id'] === $rowRid ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($r['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td data-label="Points">
                            <input type="number" name="points_<?= $i ?>" id="pts_<?= $i ?>" aria-label="Points, row <?= $i ?>" class="pts-input" min="0" max="60" placeholder="0" value="<?= htmlspecialchars((string)$old("points_$i")) ?>">
                        </td>
                        <td data-label="Rank">
                            <input type="number" name="rank_<?= $i ?>" id="rank_<?= $i ?>" aria-label="Place, row <?= $i ?>" min="1" max="12" placeholder="-" class="add-result-rank-input" value="<?= htmlspecialchars((string)$old("rank_$i")) ?>">
                        </td>
                        <td data-label="Character">
                            <div class="char-input-group">
                                <div class="portrait-preview">
                                    <img id="p_<?= $i ?>" src="" alt="" style="display:none;" class="portrait-img">
                                </div>
                                <select name="char_<?= $i ?>" id="c_<?= $i ?>" aria-label="Character, row <?= $i ?>" onchange="updatePortrait(<?= $i ?>)">
                                    <option value="">- Char -</option>
                                    <?php foreach($mk8Characters as $char): ?>
                                        <option value="<?= $char ?>" <?= (string)$old("char_$i") === (string)$char ? 'selected' : '' ?>><?= $char ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </td>
                        <td data-label="Kart Setup"><input type="text" name="kart_<?= $i ?>" id="k_<?= $i ?>" aria-label="Kart setup, row <?= $i ?>" placeholder="Kart Setup" value="<?= htmlspecialchars((string)$old("kart_$i")) ?>"></td>
                        <td data-label="Ludwig Obstruction Law" class="add-result-lol-cell"><input type="checkbox" name="lol_<?= $i ?>" aria-label="Ludwig Obstruction, row <?= $i ?>" class="add-result-lol-checkbox" <?= $old("lol_$i") ? 'checked' : '' ?>></td>
                        <td data-label="Monster" class="add-result-lol-cell"><input type="checkbox" name="monster_<?= $i ?>" aria-label="Monster, row <?= $i ?>" class="add-result-monster-checkbox" onchange="setMonster(<?= $i ?>)" <?= $old("monster_$i", ($prefillMonsterId !== null && $prefRid === $prefillMonsterId) ? '1' : '') ? 'checked' : '' ?>></td>
                    </tr>
                    <?php endfor; ?>
                </tbody>
            </table>
        </div>

        <div class="wall-code-group">
            <label class="wall-code-label" for="ar-wall-code">Gameslab wall code</label>
            <input type="text" name="wall_code" id="ar-wall-code" inputmode="numeric" pattern="\d{4}" maxlength="4" placeholder="····" required class="wall-code-input" autocomplete="off">
        </div>

        <button type="submit" class="btn-generate" id="gp-submit-btn" disabled>🚀 Submit Race Results</button>
        <p id="gp-submit-hint" class="add-result-submit-hint" style="margin-top:8px; font-size:0.85rem; color:#888;">
            Fill in at least 3 racers to submit.
        </p>
    </form>
</div>


<script>
// --- CORE FORM LOGIC ---

// Number of racer rows the form renders (MK_MAX_HUMAN_PLAYERS, server-side).
const MAX_PLAYERS = <?= MK_MAX_HUMAN_PLAYERS ?>;

// 1. Highlight Row Logic
function activateRow(id) {
    const row = document.getElementById('row_' + id);
    const val = document.getElementById('r_' + id).value;
    if (val) {
        row.classList.remove('inactive-row');
        row.classList.add('active-row');
    } else {
        row.classList.add('inactive-row');
        row.classList.remove('active-row');
    }
    refreshSubmitGate();
}

// Enable/disable the submit button based on how many racers are filled in.
// A GP requires at least 3 racers — this mirrors the server-side check so
// the user gets immediate feedback.
function refreshSubmitGate() {
    let filled = 0;
    for (let i = 1; i <= MAX_PLAYERS; i++) {
        const sel = document.getElementById('r_' + i);
        if (sel && sel.value) filled++;
    }
    const btn  = document.getElementById('gp-submit-btn');
    const hint = document.getElementById('gp-submit-hint');
    if (!btn) return;
    if (filled >= 3) {
        btn.disabled = false;
        if (hint) { hint.textContent = filled + ' racers ready. Submit when scores are in.'; hint.style.color = '#2EBD59'; }
    } else {
        btn.disabled = true;
        const needed = 3 - filled;
        if (hint) {
            hint.textContent = 'Fill in at least ' + needed + ' more racer' + (needed !== 1 ? 's' : '') + ' to submit.';
            hint.style.color = '#888';
        }
    }
}

// 2. Auto-Fill Character/Kart from Data Attributes
function autoFill(rowId) {
    const racerSelect = document.getElementById('r_' + rowId);
    const selectedOption = racerSelect.options[racerSelect.selectedIndex];
    const charField = document.getElementById('c_' + rowId);
    const kartField = document.getElementById('k_' + rowId);

    if (selectedOption.dataset.char) {
        charField.value = selectedOption.dataset.char;
        updatePortrait(rowId);
    }
    if (selectedOption.dataset.kart) {
        kartField.value = selectedOption.dataset.kart;
    }
}

// 3. Monster checkbox — only one racer can be the Monster per GP
function setMonster(rowId) {
    for (let i = 1; i <= MAX_PLAYERS; i++) {
        if (i !== rowId) {
            const cb = document.querySelector('input[name="monster_' + i + '"]');
            if (cb) cb.checked = false;
        }
    }
}

// 4. Update Portrait Image — swap character portrait on select
function updatePortrait(rowId) {
    const charSelect = document.getElementById('c_' + rowId);
    const img = document.getElementById('p_' + rowId);
    if (charSelect.value) {
        img.src = '/assets/img/' + charSelect.value + '.png';
        img.style.display = 'block';
    } else {
        img.style.display = 'none';
    }
}

// On page load: if a row was server-side pre-filled (from the What Cup?
// shortcut), trigger the same autoFill chain that runs when a user picks
// a racer manually. That populates character + kart from the data
// attributes and renders the portrait.
document.addEventListener('DOMContentLoaded', function () {
    for (let i = 1; i <= MAX_PLAYERS; i++) {
        const sel = document.getElementById('r_' + i);
        if (sel && sel.value) {
            activateRow(i);
            autoFill(i);
        }
    }
    // Always evaluate the gate on load — covers both prefill and empty form.
    refreshSubmitGate();
});

</script>

<?php include __DIR__ . '/../private/templates/footer.php'; ?>