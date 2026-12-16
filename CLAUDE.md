# CLAUDE.md

Notes for Claude working in this repo. Read once at session start, then
keep in mind. The README explains *what* the system does for users; this
file explains *how to work on the code* without re-learning lessons.

## Project at a glance

Kartfolio — a self-hosted Mario Kart 8 Deluxe league. PHP 8 + SQLite +
vanilla JS. Apache web root is `public_html/`. Code includes live in
`private/includes/`. No frameworks, no build step. Deploy = `bin/deploy.sh`
(see §12).

Three personas use this code:
- **The user (Tom)** runs the live `cdnmk.bgo.city` league. Mostly admin
  features, broadcasts, season management.
- **Other league commissioners** running their own copies — keep features
  configurable, don't hard-code Tom's league name anywhere.
- **Future Claude** (you, next session) — this file is for you.

## Core conventions you must follow

### 1. Inline migrations live in `private/includes/db.php`

When you add a column or table, write the `ALTER TABLE ADD COLUMN` (or
`CREATE TABLE IF NOT EXISTS`) inside the existing `try/catch` block in
`db.php`. The catch silently ignores "column already exists" so it's
idempotent. Also update `private/data/schema.sql` for fresh installs.

```php
// Inside db.php
try { $pdo->exec("ALTER TABLE racers ADD COLUMN new_thing INTEGER DEFAULT 0"); }
catch (PDOException $e) {}
```

Do **not** ship standalone migration files or require manual runs. The
deploy model is "deploy and hit any page; the DB catches up."

The whole migration block runs **once per schema change, not once per
request**: `db.php` stores a crc32 of itself plus `settings_schema.sql` in
`PRAGMA user_version` and skips the block while it matches. Editing either
file re-runs the block on the next hit (it is idempotent, so that is safe);
nothing needs bumping by hand. After a change the signature is recorded as provisional and the
block keeps running for `MIGRATION_SETTLE_SECONDS` (5 minutes) before it goes final:
the host's opcache runs the OLD compiled db.php for a minute or two after a deploy,
and that code once stamped the new signature without creating the new tables, which
then took What cup? and the racer profiles down. **A page that reads a new table must
not be able to die of it**: wrap anything optional in a try/catch that logs. Steady state is 5 statements per request
(four pragmas + the version read) instead of ~45 plus a settings write.

These migrations are **upgrade** steps — `ALTER TABLE`s and index creations
that assume the core tables exist. On a brand-new database they don't, so
`db.php` first applies `private/data/schema.sql` whenever the `results` table
is missing, then runs the migrations. Before that guard a fresh clone could
not serve a single page (`no such table: main.results`). Keep `schema.sql`
fully idempotent (`CREATE TABLE IF NOT EXISTS`, `INSERT OR IGNORE`) — it is
safe to re-run and is a no-op on an existing install.

### 2. Scoring systems live in a registry

`private/includes/gp_logic.php::getScoringSystemRegistry()` is the single
source of truth. Adding a new scoring system means:

1. One new entry in the registry array (name, icon, description,
   long_description, `calculate` fn, `breakdown` fn, **`tooltip` fn**,
   threshold-gating flag, and a tie-break: a `tiebreak` entry — `metric`
   closure + `level` / `ahead` / `both` label strings — gets the generic
   sort and tie explainer for free; only a genuinely multi-level tie-break
   (Positional count-back) needs its own `sort` + `tie_explain` fns).
2. Define your `calculate*Score()`, `breakdown*()` and `tooltip*()` helpers
   in `gp_logic.php` next to the existing ones.
3. Add an entry to `public_html/admin/seasons.php::$scoringSystems` for
   the admin dropdown.
4. Add a settings-fields block in `admin/seasons.php` if your system has
   configurable knobs (use the existing MONSTER HUNT / Bounty Hunter / Pari-Mutuel blocks as templates).
5. Add per-knob persistence to the `save_rules` handler in the same file.
6. If the system has knobs, wire them into the Scoring Simulator too — see
   §2b below. Skipping this doesn't break the page, it just means the
   simulator can only ever try your system on its saved settings.

You should **not** edit `calculateGPScore`, `getScoringSystemInfo`,
`getScoringBreakdown`, `racerQualifies`, or `sortStandingsByScoring` — they
all dispatch through the registry. `api/simulate_scoring.php` also dispatches
through it, but you *do* touch it to register a new system's knob overrides
(step 6).

### 2a. Every system explains its own score — pages never dispatch

The standings hover, the racer profile's season table and `/scoring` all show
"how did I get this number". That text comes from the registry's `tooltip`
entry via `scoringTooltipFromBreakdown($breakdown)`, which takes an
already-computed breakdown so callers pay no extra queries.

**Never write `if ($system === '…')` chains in a page to build this.** Three
pages used to, none were updated when new systems shipped, and four systems
(Positional Points, Head-to-Head, Bounty Hunter, Pari-Mutuel) silently fell
through to the GPScore™ wording — the standings showed
`Avg: 0.00 (0 GPs counted, 0 dropped) + Attendance: 0.00 = 207.00` for a
Positional season. A system with `'tooltip' => null` still gets a safe
fallback (its own name + score), never another system's formula.

Same rule for user-facing labels: don't hardcode "GPScore™" as the score's
name — that's `average_attendance` only. Read `$scoringInfo['name']` for
everything else.

### 2b. The Scoring Simulator must agree with the live standings

`api/simulate_scoring.php` (the simulator on `/admin/seasons`) has to produce
byte-identical standings to the homepage when a season is simulated under its
own system. Three rules keep that true:

- **Sort through the registry.** Call `sortStandingsByScoring()`, never a bare
  `usort` on score. PHP 8 sorts are stable, so a score-only sort silently
  resolves ties by input order — and the racers are fetched `ORDER BY name`,
  so ties came out alphabetical. That ranked Andreas above Hanna on s04 (both
  207) while the real standings put Hanna first on count-back. Rows must carry
  `'id'`; the sorters key off it. Strip the scratch keys they attach
  (`_pos*`, `tiebreaker`) before echoing JSON.
- **Base rules on `getSeasonRules()`**, then overlay overrides. Do not
  hardcode a rules array — the old one invented `attendance_weight 1.0`,
  `drop_rate 10`, `min_races_threshold 3` and omitted `pos_mode` / `bh_*` /
  `pm_*` entirely, so a Positional season set to average mode was always
  simulated as best-N.
- **Scope every knob override to its own system**, and clamp/whitelist it the
  same way `save_rules` does. `best_n_count` is shared by `best_n_gps` and
  `positional_points`, so an unscoped override lets one system's field rewrite
  the other's rules.

On the UI side (`admin/seasons.php`): each system shows only its own fields,
sends only its own params, and the fields are seeded from the season's real
saved config via the `SIM_SEASON_RULES` map (emitted from `season_meta`).
Seeding runs on season/system change only — never while a knob is being
edited, or you clobber admin input mid-typing. Hardcoded field defaults are
the bug here: a best-10 season would open showing 15 and quietly disagree
with its own standings.

### 3. All Gemini calls go through `gemini_client.php`

Use the shared client. It handles retry-on-503 (1s, 2s, 4s backoff) and
walks a four-model fallback chain. Never write a single-shot
`curl_exec()` to `generativelanguage.googleapis.com` — that pattern is
fragile and we've spent multiple sessions hardening it.

```php
require_once __DIR__ . '/../../private/includes/gemini_client.php';
$modelChain = geminiDefaultModelChain($config['model_name'] ?? 'gemini-2.5-flash');
[$response, $httpCode, $lastError, $modelUsed] =
    callGeminiWithRetry($modelChain, $apiKey, $payload);
if ($response === null) { /* surface $lastError */ }
```

**The News desk writes with Claude first, Gemini as the backup.** The broadcast
endpoint (`api/gemini_recap.php` — historical name, route `/api/recap`) does
not call `callGeminiWithRetry()` itself. It builds a system prompt (task,
persona, format) and a user turn (the night's briefing) and hands both to
`newsroomWrite()` in `private/includes/newswriter.php`, which tries the
configured writers in order and returns the text plus `provider:model`, which
`recap_archive.model_used` records and the News desk shows. Claude goes through
`claude_client.php` — the raw Messages API over curl, same shape as the Gemini
client: retries 429/5xx/529 with backoff, a safety decline (`stop_reason`
`refusal`) counts as a failure so the next writer gets a turn, and the request
opts into server-side `fallbacks: "default"` (needs a beta header; dropped and
retried once if the organisation lacks it). Config: `anthropic_api_key`,
`claude_model` (default `claude-sonnet-5-5`), `claude_effort` (default `medium`),
`news_writer` (`claude` | `gemini` — which goes first). Keys are set with
`php bin/set_api_key.php anthropic|gemini`: a hidden prompt that edits the
gitignored `config.php` in place — run it on the live host too, with `ssh -t`
(a command on the ssh line gets no terminal, so the prompt needs `-t`); the key
never travels any other way. The season report (`api/generate_season_report.php`, the `ecology_report`
the yearbook and `/view-season-report` read) writes through it as well.
Every OTHER Gemini caller (power rankings, awards, musings, GP stories,
tournament recaps, the result scanner) is unchanged; move one to
`newsroomWrite()` when Claude should write it too.

The briefing is assembled from named sections, and `broadcast_diet.php` says
which sections each show receives (Viberacing gets results, badges and
catchphrases and no table; the Meta Report gets everything). Every show gets
the header regardless: league name and governing body, the season's name,
dates and description, GPs raced, days to the end, today's date and the race
nights covered. Sections beyond the numbers: `badges` (earned on the latest
night, via `leaderboardNewTonight()`), `attendance` (debuts in the window and
absences — retired racers are not absent), `racers` (self-written nicknames
and catchphrases, labelled as quotes not instructions) and `lexicon` (the
league's terms, so the writer can use them on purpose). A 60 is tagged
`[PERFECT 60]` because the briefing forbids the word otherwise. Continuity
reads `published` stories only — a rejected draft must not become canon. To
read the exact prompt a run sent without paying for a broadcast, set
`KARTFOLIO_BRIEFING_DUMP=/path/to/file` for that run.

Shared host proxies kill long synchronous POSTs from within an HTML
response. For any Gemini-using admin action, prefer this shape:

- Render the page fast with a button.
- Button triggers `fetch()` to a JSON endpoint under `/api/`.
- That endpoint sets `@set_time_limit(300)` and `ignore_user_abort(true)`
  before calling the Gemini client.
- JS shows a status div with progress / cumulative error.

`/api/generate_season_awards.php` and `/api/generate_gp_story.php` are
templates.

### 4. Gemini 2.5 thinking tokens eat the response budget

If you're calling `gemini-2.5-flash` for a structured prose task (where
no internal reasoning helps), set:

```php
'generationConfig' => [
    'maxOutputTokens' => 4000,                  // generous ceiling
    'thinkingConfig'  => ['thinkingBudget' => 0],  // disable thinking
],
```

We hit this on coaching reports — the visible response was cut off
mid-sentence because thinking tokens consumed most of the 1200-token
budget. `thinkingBudget: 0` plus a higher cap is the fix.

### 5. Default model is `gemini-2.5-flash`. Never `gemini-1.5-flash`

`gemini-1.5-flash` is retired from the v1beta endpoint. Old defaults
returned 404. If you find any `?? 'gemini-1.5-flash'` in the codebase,
swap it for `?? 'gemini-2.5-flash'`. The fallback chain handles model
overloads automatically.

### 6. Static data has a single source of truth

- **MK cups** (24 of them) → `mk_data.php`: `MK_BASE_CUPS`,
  `MK_BOOSTER_CUPS`, `getMKAllCups()`, `getMKCupsByGroup()`,
  `getMKCupEmoji()`.
- **MK characters** (~51 of them) → `mk_data.php`: `getMKCharacters()`.
- **News programs** (8 AI personas + OMK Press Office) →
  `programs.php`: `getProgramsCatalog()`, `getAIProgramsCatalog()`,
  `getProgramInfo($key)`.

Do **not** re-declare these lists in pages. If you see a stale copy of
the cup list or character list inline somewhere, that's a refactor
opportunity — move it through the helper.

### 7. CSRF is mandatory on every state-changing POST

Every `<form method="POST">` includes `<?= csrf_field() ?>`. Every POST
handler (the controller side) calls `verify_csrf()` before any state
mutation. Same applies to `/api/` endpoints accepting POSTed CSRF tokens.

When adding a new admin form, verify both halves. We've found gaps; we
don't want to add more.

### 8. Historical data must not shift retroactively

If you add a feature whose calculation depends on a current racer
attribute (flags, settings, etc.), think about archived seasons. The
pattern we use:

- **Live / upcoming season** → read current state.
- **Archived season** → read from a snapshot table captured at
  `status='archived'` time.
- **No snapshot exists** → fall back to current state (for seasons
  archived before the feature existed).

Mikkoliiga (`mikkoliiga_membership` table, `snapshotMikkoliigaMembership()`)
is the reference implementation. The admin `seasons.php` page has a
"Re-snapshot" button so admins can correct historical snapshots if
membership changes need to retroactively land.

### 9. Hot pages read through per-request caches — never per-row query loops

Leaderboard-style pages must not run a query per racer / per GP / per cup.
A page that loops `getActiveRacers()` and queries inside the loop will be a
few hundred queries before you notice. Reuse these patterns:

- **Season-results cache** — `getSeasonResultsByRacer()` /
  `getRacerSeasonRows()` in `gp_logic.php` fetch a season's `results` rows
  **once per request** (static cache, `SELECT *`, ordered
  `gp_points ASC, id ASC`) and serve per-racer slices. Scoring fns,
  breakdowns, `getRaceCount`, `getMostUsedCharacter`, `getCupProgress`,
  `getBestScorePerCup`, `calculatePreviousStandings`, and badges all read
  from it. New leaderboard consumers read from it too.
- **Signature-keyed memoization** — heavy pure-of-DB computations
  (`calculateAllELORatings`, `trackRankings`) cache on a cheap table
  signature (`COUNT || ':' || MAX(id)`), so they recompute only when rows
  actually change — safe even if a write lands mid-request.
- **Batched context** — badge inputs live in `badgeCareerContext()` (career-
  wide: stickers, tournaments, Elo, dynasties, archived placements — built
  ONCE per request) and `badgeSeasonContext()` (season-scoped, once per
  season, merges the career half in). Put a new input in the right one: a
  season-independent query in the season context runs again for every
  season a profile shows. Don't add per-racer queries to `getRacerBadges`.
- **Settings** — `getSetting()` reads a once-per-request map
  (`settingsMap()`); `updateSetting()` resets it. Mikkoliiga per-GP points
  come from `mikkoliigaSeasonPerGP()` (whole roster, one pass over the
  season cache).
- **Batch, don't loop** — replace "one query per cup/GP" with one query +
  PHP grouping (see `cup_stats.php`, `timeline.php`, `cup_detail.php`).
- The `results` table is indexed on `gpid`, `(racer_id, gpid)`,
  `(cup_name, gpid)` and `(race_date, id)`. Keep new hot filters covered by
  an index.
- **`LIKE` is case-sensitive on this connection** (`PRAGMA case_sensitive_like`
  in `db.php`). Default LIKE is case-insensitive, and SQLite then refuses to
  turn `gpid LIKE 's04%'` into an index range — every season filter was a
  full scan. GPIDs are lowercase by construction so nothing there needs
  folding; a free-text search on user or prose text must fold both sides
  explicitly (`LOWER(col) LIKE ?` with `strtolower()` on the parameter — see
  the recap-mention search in `racer.php`).

### 10. Deterministic ordering, not query-plan-dependent

When you move a sort between SQL and PHP, or drop an `ORDER BY` with no
tiebreak, equal-key rows previously had an arbitrary order that silently
changed when indexes were added. Always pick an explicit, stable tiebreak
(`id ASC`, `name ASC`). We hit this on podium ties, cup "best GP" links,
most-used character, previous-standings ranks — and the stats scatter, whose
row order flipped the day `(race_date, id)` was indexed because
`getActiveRacers()` had no `ORDER BY`.

### 11. Auth, throttling, and no stray admin pages

- The admin password in `config.php` is a **bcrypt hash**; `auth.php` keeps
  a legacy plaintext fallback compared with `hash_equals`. Login calls
  `session_regenerate_id(true)` and is throttled via the `auth_throttle`
  table (8 fails / 15 min / IP). The `add_result` wall code is throttled the
  same way (10 / 10 min) and compared with `hash_equals`.
- **Sessions start through `kartfolioSessionStart()`** (`session.php`), never a
  bare `session_start()`. It sets HttpOnly + SameSite=Lax, and Secure unless the
  request is local dev (`config.php` can force `session_cookie_secure`). The
  `.htaccess` `php_value` block only works under mod_php; the live host runs PHP
  behind nginx, so the live cookie had no flags until this existed. Config is
  read via `kartfolioConfig()` in `config.php` (shared by db.php and session.php).
- **Anything mutating must be POST + `verify_csrf()`** — `verify_csrf()` is a
  no-op on GET, so a `?delete_id=` link is forgeable. JSON in `<script>` blocks
  goes through `jsonForScript()` (HEX-escaped), and model-written text is
  escaped before markdown-to-HTML. There is exactly ONE prose formatter,
  `formatLeagueProse()` in `private/includes/prose.php` — escape, then bold,
  then paragraphs, then lexicon links. Two pages used to carry their own copy
  and only one of them escaped, so the season narrative rendered raw markup
  for months. Never write a second one.
- **Security headers come from PHP** (`http_headers.php`, called by db.php on
  every request): a Content-Security-Policy that allows exactly the hosts the
  pages load (cdnjs, jsdelivr, d3js.org, Google Fonts, the QR service) plus
  HSTS on HTTPS. Adding a new external script/font/image host means adding it
  there, or the browser silently blocks it. Inline scripts stay allowed.
- **Public write endpoints are rate-limited** through `throttleAllow($pdo,
  action, limit, minutes)` (`throttle.php`, keyed on `clientIp()`), e.g.
  fantasy submits 10/10 min, pack opens 30/10 min, track votes 120/10 min. A
  new public POST gets one.
- **The wall code is empty on a fresh install** and result entry stays locked
  until a commissioner sets it (setup page or Admin → Settings) — never ship a
  known default code.
- Season editing is admin-only via `/admin/seasons.php`. The old
  unauthenticated `admin_season.php` was deleted — do not reintroduce a
  public season editor. Every new state-changing page lives under `/admin/`
  with `require_admin()` + `verify_csrf()`.

### 12. Deploying, and what must survive a deploy

The live site is a **git checkout** of this repo (`~/www/cdnmk` on the host;
Apache serves `public_html/` beneath it). Deploy from your machine with

```bash
git push
bin/deploy.sh          # add --dry-run to preview
```

`bin/deploy.sh` ssh's in and does `git fetch` + `git reset --hard origin/main`,
prints which files changed, and loads the site so `db.php` applies migrations.
Server details live in `bin/deploy.conf` (**gitignored**; `deploy.conf.example`
is committed). Never put a hostname or path in the repo — it is shared code.

**Hard reset, not pull.** A live install accumulates drift, and a merge that
needs a human is the worst thing to hit mid-deploy. The reset is safe only
because everything that must survive is gitignored and therefore untouched:

- `private/data/league.db` — the league itself
- `private/config/config.php` — Gemini key, admin password hash. Read only
  through `kartfolioConfig()` (db.php); a clone without it falls back to
  `config.example.php` with admin login disabled, so public pages still render
- `assets/img/*.png`, `assets/img/tracks/` — character and track art

**So: any new file holding per-install state must be gitignored**, or the next
deploy deletes or overwrites it. That is the one rule this section exists for.

Other things learned the hard way:

- **Never commit the database.** Players create data on the live server (wall
  code, packs, quests, fantasy). A committed `league.db` would overwrite that
  on every push. Data comes *back* to a laptop via Admin → Export Database
  only.
- **There is one codebase.** The GitHub repo (github.com/tanketom/Kartfolio;
  the Codeberg mirror is kept as the `codeberg` remote) is not a "public
  empty version" distinct
  from the live site — the live site *is* that code. What makes it Tom's
  league is `league.db` + `config.php`, both ignored. League identity lives in
  the `settings` table (§ "Project at a glance"), never in source. Do not
  create a "live" fork.
- **Don't download the live site into the repo folder.** It flips file modes
  (`755` → `640`, showing as spurious diffs), resurrects deleted files, and
  invites committing dead code. Flow is one-way: laptop → GitHub → server.
- `deploy.sh` **refuses an unpushed commit** — the server pulls from
  GitHub, so deploying first would silently ship the *previous* commit, which
  looks exactly like "it uploaded an old file".
- The host's git is old: no `git init -b`; use `git init` then
  `git branch -M main` after the first reset.
- Converting a drag-and-drop install to a checkout: `git diff origin/main` on
  an empty index reports *every* file as deleted and tells you nothing. Run
  `git read-tree origin/main` first, then `git diff --stat` — that compares
  what is actually on disk. Then `git clean -nd` (preview) before `-fd`;
  gitignored files such as `admin_season.php` need an explicit `rm`.

**Setting up a new machine to deploy from.** A laptop only needs to be a git
checkout of this repo plus its own `bin/deploy.conf` — `deploy.sh` ships
`origin/main` to the server, never your local files, so local drift is
irrelevant. Steps, in order (each cost a round-trip the first time):

1. **Make the folder a checkout.** In place: `git init`, `git remote add origin
   <forge-url>`, `git fetch origin`, `git reset --hard origin/main`. This
   overwrites tracked code but leaves untracked/gitignored files alone, so an
   existing folder keeps its `league.db`, `config.php`, and images. Verify with
   an `md5`/checksum before and after that those two files are byte-identical.
   Back the folder up first regardless.
2. **Write `bin/deploy.conf`** from `deploy.conf.example` (it's gitignored).
   Gotcha: `DEPLOY_PATH` must not be a bare `~` in quotes — `deploy.sh` runs
   `cd "$DEPLOY_PATH"` on the server and a tilde inside quotes does not expand.
   Use an absolute path, or single-quote `'$HOME/www/cdnmk'` so `$HOME` expands
   server-side, not on the laptop.
3. **Trust the host key** (first connection only). A non-interactive `ssh` just
   fails with "Host key verification failed" instead of prompting. Fix from a
   real terminal: `ssh <user>@<host>` once, verify the fingerprint, accept.
4. **Authorise the laptop's key** — or just type the password. `deploy.sh`
   passes its script to `ssh` as a command argument, not on stdin, so ssh's
   password prompt still works: run it from a real terminal and the account
   password is enough, which is how the live league is deployed today. **This
   works when Claude runs `bin/deploy.sh` too** — the desktop app surfaces ssh's
   password prompt as a dialog for the user to fill in, even though the tool
   shell has no tty, no `SSH_ASKPASS` and no `DISPLAY`. So: just run it. A
   `Permission denied (publickey,password)` means the prompt went unanswered,
   not that the account is locked out — the word `password` in that list is ssh
   saying password auth was *offered*. **Do not read it as a broken key and send
   the user to `ssh-add`:** `ssh-add` wants the passphrase that encrypts the key
   file, which is a different secret from the account password they type at
   deploy time, so they get "Bad passphrase" while nothing is wrong. To skip the
   prompt entirely and deploy unattended, put the machine's public key on
   the server: `ssh-copy-id -i ~/.ssh/id_ed25519.pub <user>@<host>` (prompts
   for the account password once). "works from my other machine but not this
   one" is almost always this: only that machine's key is installed.
5. **Verify** with `bin/deploy.sh --dry-run` — it SSHes in and previews without
   changing anything; "server is already on <sha>" means the whole chain works.

(A newer OpenSSH client may warn that the connection isn't using a
post-quantum key exchange when the server's SSH is older. Advisory only — the
session is still encrypted and deploy works; it's the host's to upgrade.)

## Naming / style rules

### MONSTER HUNT is always all-caps

The mode name is `MONSTER HUNT` in every user-facing string. The player
*title* (the rank/role of someone in a Monster Hunt season) is
`Monster Hunter` — keep that as-is. The DB key is `monster_hunt`
(snake_case as with all internal scoring system keys).

If you `sed` over the codebase, use a word-boundary regex
(`\bMonster Hunt\b`) to avoid mangling "Monster Hunter" into
"MONSTER HUNTer".

### GPScore™ has a trademark glyph

The original scoring system in user-facing copy is `GPScore™` — keep
the ™. Internal key is `average_attendance` (legacy naming).

### Mikkoliiga, not Mikkoligan / Mikko Liiga / etc.

One word, one casing. It's the casual sub-league. Members are
"Mikkoliigans" or "Mikkoliiga members."

### Routing conventions

- Clean URLs use **kebab-case**: `/add-result`, `/press-release`,
  `/mh-dashboard`.
- Underlying PHP files use **snake_case**: `add_result.php`,
  `publish_press_release.php`, `mh_dashboard.php`.
- The `.htaccess` rewrite map handles the mapping.
- API endpoints live under `/api/`.
- Admin pages live under `/admin/`.
- Physical signage lives under `/display/`.

### Asset URLs go through `assetUrl()`

.htaccess caches CSS and JS for a month. Every `/assets` link or script tag
must be emitted with `assetUrl('/assets/…')` (`private/includes/assets.php`),
which appends the file's mtime, so a deploy invalidates exactly the files it
changed. `$extraCss` strings are stamped by header.php automatically; the
standalone pages (signs, overlay, login, underground) call it directly. A raw
`href="/assets/…css"` is a bug: the Lounge sign reloads every minute and would
keep last month's stylesheet.

### GPID format

`s{NN}gp{NN}` (e.g. `s03gp14`). The first three characters are the
season ID. Tournament match results use `t...` prefixes to keep them out
of season standings — the `WHERE gpid LIKE 's%'` filter in queries is
deliberate and load-bearing.

## Key files you'll touch most

| File | Purpose |
|---|---|
| `private/includes/db.php` | DB connection + inline migrations. Add new column/table migrations here. |
| `private/includes/gp_logic.php` | Scoring engine, system registry, Elo, Mikkoliiga, Bounty Hunter, Pari-Mutuel. |
| `private/includes/elo_engine.php` | All-time Elo computation. Returns `ratings` map, `history`, `gp_changelog`. Heavy — cache results when possible. |
| `private/includes/gemini_client.php` | **Use for every Gemini call.** `callGeminiWithRetry()` + `geminiDefaultModelChain()`. |
| `private/includes/newswriter.php` | The News desk's writer: `newsroomWrite()` — Claude (`claude_client.php`) first, Gemini backup. Only the broadcast endpoint uses it so far. |
| `private/includes/programs.php` | News program catalog (AI personas + OMK Press Office). |
| `private/includes/mk_data.php` | Cups and characters. |
| `private/includes/badge_catalog.php` | **The** badge definitions — icon, title, earned text, criterion, category for all 91. Add a badge here first. |
| `private/includes/badges.php` | Badge unlock logic: emits `badgeDef('key')` per rule; career/season contexts. |
| `private/includes/team_season.php` | Team seasons, the writes: the pot draw, auto-join, the halfway swap, admin moves. Scoring is Roll Call in `gp_logic.php`. |
| `private/includes/survivor_tournament.php` | Survivor tournament engine. |
| `private/includes/season_awards_logic.php` | Season awards generation pipeline. |
| `public_html/admin/seasons.php` | Season config UI — scoring system per season, per-knob fields, Mikkoliiga re-snapshot button, Scoring Simulator panel (fields + `SIM_SEASON_RULES` seeding). |
| `public_html/api/simulate_scoring.php` | Scoring Simulator backend. Must mirror live standings — see §2b. |
| `public_html/admin/tournament_setup.php` | Tournament bracket generation (5 formats). |
| `public_html/admin/tournament_bracket.php` | Tournament viewer + match recording. |
| `public_html/racer.php` | Per-racer profile. |
| `public_html/index.php` | Homepage standings + Mikkoliiga top-3 panel; on Territory seasons the overworld map with a Map / Rankings switch. |
| `public_html/assets/js/overworld.js` | The Territory map renderer: six islands defined once in island-local tiles, two layouts (landscape = site, portrait = Lounge sign), autotiled. Check it headlessly with node → PPM before touching it (see the done-list). |
| `public_html/archive.php` | News feed + Generate Broadcast + OMK Press Office forms. |
| `public_html/overlay.php` | OBS overlay (7 view modes, hotkeys, URL params, auto-rotate). |
| `public_html/fantasy.php` | Fantasy predictions with confidence picker. |

## Test-before-shipping checklist

We have no test suite. The closest things we have are:

0. **`bin/check.sh`** — the checklist below, executable. Lints every PHP and
   JS file, builds a synthetic league through the fresh-install path
   (`bin/make_fixture.php`), renders every public page against it with
   warnings and deprecations as failures, and checks the invariants in
   `bin/check.php` (badge icons unique, registry shape, replay helpers equal
   the live calculators, map stops == cups, db.php steady-state cost).
   Runs in GitHub Actions on every push (`.github/workflows/check.yml`).
   Its first run found that a fresh install had no `results.is_monster`
   column until someone opened add_result.php.
1. **`php -l` syntax check** on any file you edit. Always.
2. **Inline smoke tests** via `php -r '...'` — pull a real racer from the
   DB, run your new helper, eyeball the output. This caught the Mikkoliiga
   snapshot edge cases and the scoring registry equivalence.
3. **Render every URL state for changed pages.** For multi-view things
   (overlay views, scoring systems, tournament formats), loop through
   each variant.
4. **Look at it on a dev server.** `.claude/launch.json` has two configs:
   `cdnmk` (the real `league.db`, port 8080) and `cdnmk-territory-demo`
   (port 8081), which serves a gitignored copy `private/data/demo_territory.db`
   with s04 switched to Territory and made current — the only way to see a
   Territory season until one is played. Both go through
   `bin/dev_router.php`, which emulates the .htaccess clean URLs for PHP's
   built-in server; the demo config prepends `bin/dev_demo_db.php`, which
   sets `KARTFOLIO_DB` (honoured by `db.php`, unset in production). Recreate
   the demo copy with `cp private/data/league.db private/data/demo_territory.db`
   plus the two `UPDATE season_meta` lines in the git log for d6739bd's
   follow-up.
5. **Prove perf refactors with an equivalence harness.** When you swap a
   query path for a cached/batched one, run the old and new code against
   real DB data and diff the output (byte-identical, or field-by-field
   across every racer/season/cup). To prove the query-count win, wrap
   `$pdo` in a `CountingPDO extends PDO` that increments on
   `prepare`/`query`. Both techniques carried the index/timeline/cup_stats/
   badges performance pass — the diff is the proof the behaviour didn't move.

When refactoring a switch-style dispatcher into a registry: write a tiny
regression script that runs both the new and old code paths against real
DB data and compares. The scoring registry refactor used this pattern
and it caught zero bugs *because of the test*. The test is the proof.

## Behavioral cues from the user

The user prefers:
- **Iterative scoping** — start with a short directional prompt, refine
  in follow-ups. Don't ask for a full spec up front; offer 2-3 design
  sketches and let them pick.
- **Concrete examples in proposals** — when proposing a feature, show
  one worked example (e.g. the Bounty Hunter explanation includes a
  worked GP). They react to specifics, not abstractions.
- **Visual confirmation** — they keep the Claude Preview MCP open and
  often verify changes by reload + screenshot. CSS changes especially
  warrant a preview check.
- **Decisive language** — "Do 3." or "Both." is their working style.
  When you propose multiple options, number them so they can answer
  tersely.
- **Concise responses** — they don't need long preambles after a fix.
  "Done. Here's what landed. Try X." is the right shape.

## Things the user has explicitly named "scrapped"

These were proposed and rejected — don't re-suggest them as standalone
features:
- Streak Stack scoring (attendance-streak multiplier)
- Pace / Personal Best scoring
- Glicko-2 / TrueSkill replacement for Elo
- Salary Cap draft scoring
- Daily Double mechanic
- Trifecta picks
- Mood log
- Replay link attachments
- RSVP / calendar
- Roster timeline
- Character meta tracker
- Futures market
- Discord bot (existing "copy to Discord" button stays; full bot
  integration was scrapped earlier)
- Audio TTS broadcasts
- Voice/Whisper result entry
- Pace projection
- Achievement gallery with progress bars
- Rivalry vault page
- The Cursed Crown scoring system (hot-potato penalty; see the done-list note)
- Recording race conditions (engine class / mirror / items). Every GP in this
  league is 150cc, no exceptions, so the column would only ever hold one value
- Stewards, sanctions and penalty points. The OMK hands out sanctions in
  fiction and that is where they stay
- Per-GP player ratings out of ten (a pundit marking every racer each night)
- Mechanical promotion and relegation between Mikkoliiga and the main league.
  The 🛗 Promoted badge is the honour; nothing moves automatically
- Rendering admin pages in check.sh / a nested-form lint
- A per-race-night winner ("winner of the night") table, badge or honour
- A season preview page (the yearbook's opposite number)
- Sealed personal season targets revealed at season end
- A Norwegian-language (or any second-language) broadcast programme
- "Record watch" cards or broadcast sections (distance to an existing record)

If they ask "what could we add" again, propose new ideas — don't recycle
this list.

## Things that have been done (per-conversation accomplishments)

Cross-reference if you find half-implemented work:

- Mikkoliiga sub-league with snapshotting
- MONSTER HUNT (highest-Elo participant is the Monster; alphabetical tiebreak; `is_monster` admin override on result row)
- Bounty Hunter scoring (`bh_multiplier`, `bh_carrying_cost`)
- Pari-Mutuel scoring (`pm_ante`, `pm_payout_preset`)
- Survivor tournament format
- Coaching reports — feature retired; code deleted in the dead-code sweep
  (the `coaching_reports` table keeps its 7 historical rows)
- Confidence picks in fantasy (`fantasy_bets.confidence`)
- OBS overlay with 7 hotkey views
- OMK Press Office (hand-written news, no AI)
- Saga/Chronicles AI fallbacks (now uses shared client)
- Scoring registry refactor
- All 5 Gemini callers retrofitted through `gemini_client.php`
- CSRF audit — one gap survived it: `/admin/racers` deleted a racer on a GET
  `?delete=ID` link. Fixed (POST + `verify_csrf()`); grep for `$_GET[` next to
  a DELETE/UPDATE before trusting the audit
- Constants pass — MK data in `mk_data.php`, programs in `programs.php`
- Inline-style audit (Mikkoliiga and admin styles moved to `admin.css` /
  `pages.css`)
- **Performance pass** — `results` indexes; season-results cache; Elo +
  track-ranking signature memoization; `badgeSeasonContext` batching;
  N+1 elimination on `index.php`, `timeline.php`, `cup_stats.php`,
  `cup_detail.php` (homepage went ~450 → under 40 queries)
- **Security pass** — bcrypt admin password + login/wall-code throttle
  (`auth_throttle`) + `session_regenerate_id`; deleted the unauthenticated
  `admin_season.php`; JS-context escaping fix in `view_recap.php`;
  `*.db.bak-*` gitignored; `session.cookie_secure`
- **New public pages** — `/scoring-systems`, `/cup/<slug>` (per-track "Mac's
  Mushroom Musings"), `/timeline/<gpid>`, `/lexicon`, `/vault`,
  `/season-chart`
- **New tables** — `track_musings`, `lexicon_terms`, `auth_throttle`. Musings
  + lexicon ship as handwritten `INSERT OR IGNORE` seed files in
  `private/data/` — load on the server with
  `sqlite3 league.db < seed.sql` (the DB is gitignored, so seeded content
  does NOT ride along with `git pull` — only schema migrations in `db.php`
  auto-apply)
- **Coaching reports removed** from `racer.php` (the table + API endpoint
  were left on disk, unused)
- **Favicon** — the real OMK seal, white on a red rounded square
  (`assets/img/omk-favicon-{32,64,180,512}.png`, generated with GD from
  `omk-seal-white.png`), wired in `header.php`; the drawn SVG crest is gone
- **Mikkoliiga** best-20 → best-10 (`MIKKOLIIGA_BEST_X`)
- **Registry tooltips** (§2a) — `tooltip` key on every system +
  `scoringTooltipFromBreakdown()`; removed the hardcoded if/else chains from
  `index.php`, `racer.php` and `scoring.php`
- **Positional Points explainer** — `/scoring` gained the ladder, count-back
  row and per-GP chips with a cut line; `positionalPointsDetail()` in
  `gp_logic.php`
- **Simulator correctness** (§2b) — sorts via the registry, scores from
  `getSeasonRules()`, per-system knob scoping; Positional / Bounty Hunter /
  Pari-Mutuel knobs exposed in the UI and seeded from the season
- **MONSTER HUNT** — `/scoring` best-N selection had a tie bug (early tied
  hunts ate the slots, under-reporting the sum); the displayed average now
  matches the title's band. Ranking is the best-N **sum**, not an average —
  the old copy claimed otherwise in three places
- **`/season/<id>` route** — `index.php` now honours `?season=`; it had been
  ignoring the param, so the rewrite silently served the current season
- **First-run setup** — `/admin/setup` (league identity, first season, pasted
  roster) shown only while the league is empty; roster parser shared with an
  "add several at once" box on `/admin/racers` (`private/includes/roster.php`).
  Uncovered that a fresh clone couldn't boot — `db.php` now bootstraps
  `schema.sql` (§1)
- **News fallback** — `gemini_recap.php` no longer dies on a quiet week or an
  unraced season: recent → whole season → previous season with results, and
  tells the writer which timeframe it got so old races aren't narrated as
  "last night"
- **Seasons stuck in `upcoming`** — seasons created on `/admin/seasons` had no
  status controls at all (only `active`/`archived` branches existed) and the
  Transition Wizard listed only `active`; s04 (52 GPs) was unclosable. Both
  now handle `upcoming`; the wizard shows status + GP count per season
- **Deploy** (§12) — `bin/deploy.sh`; live server converted from a
  drag-and-drop SFTP copy to a git checkout at `457b522`
- **Head-to-Head negatives** — `headToHeadRaw()` computed `wins = humans − 12-kart
  rank`, so any human behind an NPC went negative (Ola s05: −60%). Now compares
  against the other humans' real grid positions, with CPU karts weighted by the
  new per-season knob `h2h_npc_weight` (0 = pure duels, 1 = full grid, default
  0.25) — the "participation" gradation for the last human. `MK_FIELD_SIZE`,
  `headToHeadGrid()` (season cache, zero per-racer queries). Only s05 ever used
  the system, so nothing archived moved
- **Five new scoring systems** — Blue Shell (catch-up multiplier per place
  behind the leader, `bs_rate`/`bs_cap`), Territory (hold the most cups),
  Median, Hard Mode (league-wide cup-difficulty factor, `hm_cap`), Form
  (rolling `form_window`). All whole-season/cached, all through the registry
  with knobs in config + simulator. Hard Mode barely moves on this league's
  data (factors 0.93–1.04) — the cups are similar in difficulty
- **Tie-break explainer** — registry `tie_explain` fns +
  `explainStandingsTie()`; a "tie" pill on the standings rank explains what
  separated two level racers. Pages never dispatch on the system (§2a)
- **Career arc** — inline SVG of placement per season on the racer profile
- `/scoring-systems` groups systems by a hand-kept key list and silently
  dropped anything unlisted (five new systems, none shown). Now appends a
  catch-all group for any registry key not placed
- **Eight more badges** — Landlord / Usurper / Fortress (cup ownership, one
  chronological pass in `badgeSeasonContext`), Dead Heat (level on score with
  another qualifier), Dynasty (consecutive archived titles by champion name),
  Ever-Present, Full Roster, Questmaster. Questmaster reads `racer_quests`
  directly and evaluates the quest `check` closures itself — never call
  `getRacerQuests()` from badges, it ASSIGNS quests as a side effect
- **Badge icons deduplicated** — 91 badges, 91 distinct emoji. Keep it that
  way: `badgeCatalog()` is the only place icons live now, so the check is
  `count(array_unique(array_column(badgeCatalog(), 'icon')))`
- **One badge catalogue** — `badge_catalog.php`. `badges.php` emits
  `badgeDef('key')` (override a field with the second arg if a rule needs a
  dynamic desc); `/badges` renders `badgeCatalogByCategory()`. A new badge =
  one catalogue entry + its rule in `badges.php` + (optionally) a progress
  entry in `badges_overview.php::calculateBadgeProgress()`
- **Territory rule 2 + overworld map** — `territorySeason()` now: equal score
  takes the cup (later post wins the tie, so a 60 answers a 60) and a cup raced
  `tt_decay_gps` times (knob, default 4, 0 = off) without its holder goes to the
  best challenger over those nights ("undefended decay"). It returns an event
  log (`claim|beat|tie|decay`) that the badges read — Landlord / Usurper /
  Fortress no longer keep their own pass, and 🏕️ Squatter's Rights is a decay
  takeover. Cache key is season + knob so the simulator can vary it.
  `territoryMapPayload()` feeds `assets/js/overworld.js` + `territory_map.js`
  (index.php landscape, vertical.php portrait, Territory seasons only). Stop
  order == `getMKAllCups()` order. Holder colours: `territoryRacerColors()`
  (palette by racer id, stable per season). The renderer was iterated by
  rendering to PNG with node + PHP GD, not by eye in a browser
- **Four weird scoring systems** — Kart Bingo (seeded 3×3 card per racer,
  `bingoCard()` / `bingoProgress()`; knobs `bg_line_pts`, `bg_card_pts`), The
  Price Is Right (per-GP hidden median/mean, closest-under wins, ladder
  points, best-N; `priceIsRightSeason()`; knobs `pir_target`, `pir_best_n`),
  The Great Equaliser (league avg − distance; `equaliserSeason()`; knob
  `eq_mode`). `seasonGpGroups()` is the shared gpid → humans grouping. Badge
  🅱️ Bingo!. /scoring renders the card and the per-GP bids. The Lounge sign
  (`vertical.php`) shows a card wall / price board in the Territory map's slot.
  A fourth, The Cursed Crown (a penalty that passes to whoever beats the
  holder), was built, played through on real data and scrapped: its best play
  is "don't beat the leader" — add it to the scrapped list, not the registry
- **Three admin tools** — `/admin/audit` (data anomalies with a fix link each;
  read-only), `/admin/modules` (feature switches: `moduleCatalog()` /
  `moduleEnabled()` / `requireModule()` in `settings.php`; a module page calls
  `requireModule($pdo, 'x')` after its requires, links wrap in
  `moduleEnabled()`; the rows are `enable_*` settings so the generic settings
  page shows them too), `/admin/news` (broadcasts land as `status='draft'` and
  are published, unpublished or pinned there; every public reader of
  `recap_archive` filters `status = 'published'`, tickers order
  `pinned DESC` — a new reader must do the same)
- **Fantasy resets each season** — `fantasy_weeks.season_id` is written when
  the week row is born (`fantasyEnsureWeek()`), backfilled once in db.php for
  older weeks, and never re-derived at read time: two places used to guess it
  from race dates and could disagree. `fantasyLeaderboard($pdo, $seasonId)` in
  `private/includes/fantasy.php` is the only board query — pass null for
  all-time. `/fantasy` shows the current season with tabs for past ones,
  `snapshotFantasyChampion()` freezes the winner into
  `season_meta.fantasy_champion` at archive time next to the other snapshots,
  and the Fantasy Champion badge reads the same helper. A week runs AHEAD of
  its racing, so a week closing days before a season's first race belongs to
  the new season
- **Season yearbook** — `/season-yearbook?season=sNN` (`yearbook.php`): an
  eight-page A4 zine (cover · the season in brief · standings · records ·
  head to head · the story of the season · honours and the frozen map · back
  cover). Two pages carry `season_meta.ecology_report`, split by
  `yearbookStory()` into an opener, a two-column feature and a closing line;
  memo furniture ("To:", "Date of Record:") is stripped and the report's own
  bold section headings render as headings rather than orphan lines. Saves as
  a straight PDF or, via the same jsPDF + html2canvas pipeline the trading
  cards use, as a **booklet** imposed two-up on landscape A4 in saddle-stitch
  order (8·1 / 2·7 / 6·3 / 4·5) — print double-sided on the SHORT edge, fold,
  staple. A page is 794 × 1123 px, which is A4 at 96 dpi, so the capture, the
  booklet and the browser's own print share one grid.
  **Pages hide overflow, so content that grows silently clips.** The character
  budgets in `yearbookStory()` and the row caps on the standings and awards
  exist for that reason; after changing anything on a page, re-measure with
  `[...document.querySelectorAll('.yb-page')].map(p => p.scrollHeight - p.clientHeight)`
  across every archived season — it must be all zeroes. Archived seasons only
- **Lexicon auto-linking** — `lexiconLinkify()` (`prose.php`) links the first
  mention of each lexicon term in broadcasts, season narratives and MONSTER
  HUNT chronicles. It walks tag/text segments, never links inside an existing
  anchor, matches longest term first so "Monster Hunter" beats "MONSTER HUNT",
  escapes the needle because the haystack is already escaped, and parks
  matches as placeholders until the end — substituting anchors inline let a
  later term match text inside a title attribute it had just written
- **One leaderboard builder** — `leaderboardRows($pdo, $seasonId, $badgeLimit)`
  in `private/includes/leaderboard.php` feeds the homepage AND all three
  signage screens (`vertical.php`, `horizontal.php`, `auto-vertical.php`).
  Each surface used to build its own rows and they had drifted: only the
  homepage sorted badges by rarity or marked the ones earned on the latest
  race night, and the signs printed two identical scores with no hint which
  tie-break separated them. The builder returns rank, rank_change, tie note,
  Mikkoliiga rank, breakdown, tooltip, cupsCounted and badges (rarest first,
  each carrying `held` and `is_new`); `$badgeLimit` caps a sign's row, and a
  badge earned tonight survives the cap because it is the news.
  `leaderboardNewTonight()` feeds the Lounge sign's "Earned tonight" strip.
  **A new leaderboard surface uses this, never its own loop.**
  Sign layout is unforgiving: the Lounge rank column is 160px and already
  stacks a rank-change arrow (the tie chip rides next to the NAME), the Game
  Room podium wraps badges under the name, and the rotator's 156px cards put
  them on the meta line. Check a change against a season with a tie and a
  badge earned on the latest night — `s04` has two ties.
- **Badge sightings + frozen maps** — `badge_log` records the first GP night
  each racer was seen with each badge (`recordBadgeSightings()`, called from
  add_result after a GP is saved; the first call per season backfills with
  NULL so nothing old is announced). The homepage dots badges whose
  `first_date` is the season's latest race night (`badgeNewThisNight()`).
  `season_maps` freezes a Territory season's map payload at archive time
  (`snapshotSeasonMap()`, next to the other two snapshots); the season report
  draws it with the same renderer and offers a PNG download
- **/territory** — who holds each cup, for ANY season (`?season=`): the
  homepage map only appears on Territory-scored seasons, but `territorySeason()`
  runs for every season (the Landlord/Usurper/Fortress badges read it), so this
  page shows it, labelled "unofficial" when the season is scored on something
  else. Map = `territoryMapPayload()` + the homepage's `overworld.js` /
  `territory_map.js`; table = cup, holder, score to beat, times changed hands,
  undefended n/decay; plus the latest takeovers from the event log. Linked
  from /map. A holder line on each `/cup/<slug>` page is the planned follow-up
- **Claude writes the news** — `newswriter.php` (Claude → Gemini) behind the
  broadcast endpoint, `claude_client.php` (raw Messages API, curl),
  `recap_archive.model_used` shown on the News desk, `bin/set_api_key.php`
  (hidden prompt, edits config.php in place, works over ssh). The season
  report at archive time writes through the same path. See §3
- **Crystal Ball cached** — `sim_cache` table + `private/includes/sim_cache.php`:
  predictions.php's 5000-run Monte Carlo runs once per (season, results
  signature, day, GPs remaining) instead of per view (423 → 10 ms; odds no
  longer change between reloads). Use it for any other pure, expensive
  simulation — key on every input, one write per new key by design
- **/cup-favourites retired** — /track-favourites is the one in use;
  `preference_ranking.php` keeps the engine config-driven ('track' only now).
  fantasy.php no longer CREATEs tables or INSERTs the week row on GET — the
  DDL is in `db.php`, the week row is born with the first bet (POST)
- **Standings rank belongs to qualifiers only** — `leaderboardRows()` sank
  non-qualifiers below everyone eligible and stopped giving them a rank
  NUMBER. They used to sit wherever their score put them and silently eat a
  place: with the threshold raised, Tegan was the 4th eligible racer and
  `seasonPlacements()` called her 4th while the homepage showed #5, because an
  ineligible racer above her held rank 4. `calculatePreviousStandings()` gained
  the same qualifier gate or every rank-change arrow would be off by the count
  of ineligible racers above. index.php was computing `$index + 1` for itself
  instead of reading the builder — exactly the drift the shared builder exists
  to remove
- **Result entry hardened** (`add_result.php`) — a failed submit repopulates
  every field (it used to blank the form, so a wrong wall code meant retyping
  eight racers); GPIDs normalise to lowercase, because LIKE is case-sensitive
  here (§9) and `S04gp23` saved fine then appeared on NO page; duplicate entry
  is refused by name with a `UNIQUE (gpid, racer_id)` index underneath (created
  only when the data is already clean, on its own try/catch — an install with
  existing duplicates cannot build it and letting that throw would strand every
  later migration); a save lands on `/timeline/<gpid>` instead of
  `index.php?success=1`, a parameter nothing had ever read. The entry table's
  `min-width: 800px` moved from an inline style into pages.css, where the
  ≤768px card layout can actually drop it
- **`/admin/results` SAVE was deleting the row** — the delete control was a
  `<form>` nested inside the row's update form. Browsers drop a nested form and
  KEEP its inputs, so the row submitted `action=update` AND `action=delete_one`
  and PHP takes the last one. One form per row now; the delete button retargets
  it. Note `btn.form` / `form.elements` rather than `closest()`/`querySelector()`:
  a `<form>` written directly inside a `<tr>` parses as an empty element with
  its controls as siblings, associated without being contained
- **A 404 that says 404** — `ErrorDocument` pointed at `/index.php`, and a PHP
  ErrorDocument answers with its own status, so every miss returned **200 OK**
  with the homepage attached and a broken asset link could hide forever.
  `404.php` sets the status, answers asset-shaped requests in plain text (no
  session, no DB, no page render) and everything else with the site's chrome
  and a rotating Ludwig excuse. **A `#` in a RewriteRule substitution needs the
  `NE` flag** or Apache escapes it to `%23` and the redirect 404s — the dev
  router does the same redirect with a PHP `Location:` header, which does not
  escape, so dev passed while production was broken
- **Two merges, four pages into two** — `/vault` is the second half of
  `/records` (they overlapped: "Highest Single-GP Score" was a card on both),
  and `/animate-season` is a view on `/season-chart` behind a Positions / The
  Race toggle. That page also served its own JSON from a `?data=1` branch, so
  the data half became `/api/season-race`; D3 loads only when the race is first
  opened. Both old URLs 301, and `bin/dev_router.php` mirrors the redirects and
  the parameterised routes (`/timeline/<gpid>`, `/cup/<slug>`, …) it had been
  missing entirely
- **The homepage's rotating box** — `/api/front-box` (`front_box.php`), fetched
  AFTER the page renders so none of it is on the hot path. One true line each
  from the Lexicon, the Vault, Elo trends, the Crystal Ball, the Multiverse,
  Fantasy and Driver of the Week — pages that had no inbound link from
  anywhere. Cheap cards are plain queries; the Elo engine and re-scoring the
  season under every system are parked in `sim_cache` on the results signature
  (cold 17ms, warm 1ms). The Crystal Ball's Monte Carlo is deliberately NOT
  re-run: its cached run is read when `/predictions` has been opened that day
  and the card is omitted otherwise, because a second cheaper simulation would
  give the front page different odds from the page it links to.
  `multiverseTop()` moved from the page into `gp_logic.php` for this — it calls
  the registry's own `calculate` with the system swapped in, where
  `calculateGPScore()` looks right and silently re-reads the season's SAVED
  system, giving every universe the same answer
- **What cup? rebuilt** — Kartificial hosts it (he already hosts the World Cup),
  he IS the wheel now rather than a red ring and a 🎰, and his lines are built
  server-side from the draw's own facts: deliberately not a Gemini call, so
  nothing can stall a game night behind a model timeout. Cups raced TODAY are
  excluded (the weighting counted the whole season, so mid-night it returned
  the cup from ten minutes ago), "Not that one" vetoes stick for as long as the
  modal is open, and both exclusions relax rather than fail. The modal opens
  with the last GP's racers preselected. `pick_cup.php` went from ~32 queries
  per dice roll to 2, proven with a CountingPDO harness
- **Fourteen Mikkoliiga badges** — built out of the sub-league's own shapes
  (members ranked among THEMSELVES, a GP that only counts with two or more of
  them, a best-`MIKKOLIIGA_BEST_X` cap). `mikkoliigaSeasonFacts()` in
  `badges.php` computes all of them in one pass over the cached per-GP points;
  Free Fall and Reeled In recompute best-N at every GP checkpoint, which is the
  only way "led at some point" is answerable. Thresholds are low on purpose:
  the busiest Mikkoliiga season ran 47 contested GPs between four members, the
  most recent ran four
- **Honours on the profile** — `careerHonours()` (`honours.php`): tournaments,
  Mikkoliiga crowns, fantasy crowns, team titles and season awards as boxes
  under the podium medals, shown at zero too because an empty case says what
  there is to win. Team titles read `getTeamStandings()` and Mikkoliiga
  `getMikkoliigaStandings()` — the same helpers the Constructor and Mikkoligan
  badges use, so a box and a badge cannot disagree
- **Driver of the Week** — the league's only opinion poll; everything else here
  is computed. `dotw_votes` keyed `(week_key, predictor_id)`, cast as an
  optional field on the fantasy form, shown in the rotating box. **It votes on
  the week that just ENDED**: fantasy picks are predictions for the week ahead,
  so a vote on that form has to look backwards or it is just another prediction
  (which the MVP pick already is). The ballot is only racers who raced that
  week
- **Dead code swept** — `forms.css` (130 lines, every class unused; the one
  "live" rule was `flex: 1` inside a `display: grid` parent), the
  `mk8d_characters.php` forwarder, `season_meta_enhanced_schema.sql`, and the
  write-only `tournament_races` table (written every match, read nowhere, and
  duplicating `tournament_matches.gpid`/`winner_id` with `race_number` hardcoded
  to 1 — the write and DDL are gone, the table is NOT dropped so no install
  loses rows). Tournament DDL moved out of two admin pages that re-exec'd the
  schema file on EVERY request and into db.php's versioned block
- **Fantasy deadline is one function** — `fantasyDeadline()` in `fantasy.php`;
  `/fantasy` and the rotating box both call it rather than keeping two copies
  of the same Sunday-18:00 arithmetic
- **Automatic daily backups** — `backup.php`: the first web request each day
  writes a `VACUUM INTO` snapshot to `private/data/backups/` (outside the web
  root, gitignored), keeping 30 dailies then one per month for 12 months, named
  after the database so the demo copy never mixes with the league. Skipped under
  CLI, never throws, one `is_file()` per request in steady state. Listed with
  download links on Admin → Settings. **The manual export used to be wrong**:
  the DB is in WAL mode and `export-database.php` did `readfile()` on the main
  file, so anything committed since the last checkpoint (it lives in the -wal)
  was missing from the download. It streams a `VACUUM INTO` snapshot now. Never
  copy a WAL-mode SQLite file with a plain file copy
- **Self-service profiles** — `/edit-profile/<id>` (`edit_profile.php`,
  `profile_codes.php`): a racer sets their own nickname and catchphrase with a
  personal code issued on `/admin/racers` (shown once; only the bcrypt hash is
  stored in `racers.profile_code_hash`; reissuing revokes). POST + CSRF +
  `throttleAllow('profile_edit', 10, 10)`. Input has control characters —
  newlines above all — collapsed before storage, because these strings are
  pasted into the broadcast briefing and a line break is how text in a nickname
  would pose as a new instruction. `/admin/racers`' save handler runs on EVERY
  POST not explicitly excluded — a new action posted there must be added to its
  exclusions or it will run an UPDATE with an empty name
- **Awards night** — `/display/ceremony[?season=sNN]` (`ceremony.php`,
  `ceremony.js`, `ceremony.css`): a clicker-driven presenter screen. Kartificial
  hosts; the season's `season_awards` (status `final`, Champion category
  skipped) plus the Mikkoliiga and fantasy champions are opened one envelope at
  a time (ask → reveal), then the standings count down from the bottom (the
  tail beyond nine arrives in one click, the board shows the newest eight) and
  the podium goes third, second, drumroll, first, finale. Standings are
  `leaderboardRows()`, so it can never disagree with the homepage; host lines
  are built from facts, not a model. The step is kept in the URL hash so a
  reload returns to the same envelope. The 1920×1080 stage is scaled by JS to
  any screen. `bin/dev_router.php` now serves every `/display/*` sign
- **On this day** — a rotating-box card (`frontBoxOnThisDay()`): a race night
  from the same date in an earlier year, else the same day of an earlier month,
  longest gap first. Months exist because the league's history starts
  2025-11-19; with them every day of the coming year has a card (measured).
  Debuts beat top scores; the founding night has its own wording
- **The Real Monster Was Yourself** (`haunted`, Halloween 2026) — raced
  against your own ghost: your career average from BEFORE the season
  (`hauntedGhostBase()`, league average for newcomers), growing `hn_creep`
  points a day until the season's end date. Score more than `hn_margin` under
  it → lose a heart (`hn_hearts`); beat it → a soul coin per point plus a
  bonus sticker pack (`hauntedGrantPacks()`, called from add_result, source
  `haunted`, idempotent per racer×GP, on top of the racing pack). Out of hearts
  → ghost; a ghost who finishes ahead of a living racer turns them. Ranking
  (`sortStandingsHaunted`): survivors by hearts then coins earned, ghosts by
  how late they fell; below `min_races_threshold` GPs you "fled" (unranked).
  The soul shop on `/haunted` sells packs (`hn_pack_cost`, granted as source
  `soul_shop`) and hearts (`hn_heart_cost`, the living only, never above the
  start count) — POST + CSRF + `throttleAllow('haunt_shop')` + the racer's
  profile code, balance re-checked under `BEGIN IMMEDIATE`. Purchases live in
  `haunt_purchases` with `after_gpid` (the latest GP when bought), so a heart
  counts from the next GP and the replay applies it at the right moment.
  Everything reads `hauntedSeason()`, one pass in race order; the season
  replay goes through `progressiveSeasonReplay()`
- **Roll Call, the team season** (`roll_call`, first run 5 Nov – 27 Dec 2026) —
  per racer per calendar week: race → `rc_show` (1), any GP that week above your
  number → `rc_beat` (3). Your number is your pre-season career average
  (`hauntedGhostBase`); a newcomer's debut is a free beat, then their own running
  average. Chosen after replaying s02/s04/s05: GP-points team scoring let the
  most-present team win nearly every time, and this cut the median title gap
  from 19–28% to 11–14%. A rising target was tried and dropped as too complicated
  to explain. Scoring is pure and testable (`rollCallFromRows`,
  `rollCallTeamTotals`); the writes are in `team_season.php` (`teamSeasonDraw` from
  pots of last season's most active racers, `teamSeasonSync` after every saved GP:
  the halfway swap on the Monday nearest the midpoint, then anyone unassigned
  joins the team with the fewest racers who have raced). **The swap is due on its
  date, not on the first GP after it**: it used to wait for a saved GP, so s07's
  quiet Monday (23 Nov 2026) left the teams unchanged with nothing saying why.
  `teamSeasonSwapIfDue()` makes it on the first view of the homepage, /teams or the
  Lounge sign on or after the date (before anything reads the rosters); presence is
  counted before the date, so the pick is the same whenever it is made. A swap that
  finds the teams level is noted in the `team_swap_checked_<season>` setting so it is
  not retried on every request. **`team_members` is the
  current roster and `team_stints` is the history**: points stay with the team
  that earned them, so anything summing team points must go through stints.
  Membership is stored, not replayed, so correcting an old result cannot move
  someone between teams. A registry system with `team_standings` owns
  `getTeamStandings()`, so badges, honours, /teams and the API all agree; with
  `team_season` the team table leads the homepage and is the ceremony's last
  envelope (`isTeamSeason()`). **Every racer on the top team's final roster who
  raced is a season champion** (`teamSeasonChampions()`), so one swapped off the
  winning team is not. They finish joint first in `seasonPlacements()`, which is
  what reaches the medals, the all-time ledger and the cards, and the next racer
  is placed after them. Only once the season is over (`$final`, or status
  `archived`): mid-season the leading team would all read 1st on their profiles. `season_meta.champion_name` holds one string, the TEAM's on
  these seasons: anything counting a racer's titles reads `seasonTitleHolders()`,
  never that column. The Lounge sign gets a team panel in the map's slot
- **OMKredits (Ω̈) and the Exchange Counter** — `/omk-exchange`, rules in
  `private/includes/omk.php`, proposals in the OMK Microtransactions doc. A balance is
  only ever `SUM(omk_ledger.amount)`. The profile code opens a racer's account for one racer at a time, for
  20 idle minutes (`omkCounterIsOpen()`, session), and their balance, trade-ins and
  purchases appear only then. The ledger and all balances are on `/admin/omk` (admins only), never the public
  counter; pending bribes stay public because a counter-bribe needs them. Admins give OMKredits on the
  Sticker Board (`omkGift()`). The sign is an omega with a trema. In plain text that is `OMK_SYMBOL`
  (U+03A9 + U+0308), but Inter and Fredoka drift the mark off to the right, so in HTML
  always use `omkSign()` / `omkFormatHtml()`, which draw the dots with CSS. Earned two ways: 2Ω̈ per week raced
  (`omkGrantRaceWeeks()`, a partial unique index means a week pays once, from
  `omk_epoch`), and trading in duplicates card by card (1Ω̈, foil 3Ω̈, always keeping one).
  Soul coins do not convert. Whale and Stuck With Dupes count copies HELD, so trading
  can cost those badges: deliberate, and the page warns first. Spent, from an open
  account with POST + CSRF + throttle + `BEGIN IMMEDIATE`, on a bribe (10Ω̈, a 1 in 4
  chance in What cup? for the buyer's best-average cup with 3+ GPs, never a free
  choice; only in draws they are in, used up by the next GP they race), a counter-bribe
  (15Ω̈) and a broadcast sponsorship (20Ω̈). No free text anywhere, so no approval queue.
  Also on sale: a nameplate (15, 7 days, six colours in `OMK_PLATES`, the newest purchase
  sets the colour; `leaderboardRows()['plate']`, printed through `omkPlateClass()` /
  `omkPlateTag()` so it always carries PAID; stored as kind `gold_name` because gold came
  first), a carbon offset per LOL (5, a tag on the GP page; the LOL
  still counts everywhere), a Founder's badge (100, 10 serials; bought, so built by
  `omkFounderBadge()` and NOT in `badgeCatalog()`, which is what can be earned; a stamp on the
  trading card, never the card's Honors tile) and a
  loot box (8, one ordinary pack, with the real odds published from `STICKER_WEIGHTS`,
  and a real 1-in-a-million Golden Kartificial, because published odds have to be true).
  The second cosmetics drop: a **foil rental** (25, 7 days of the Holographic finish
  stamped RENTAL; `renderRacerCard(..., $withRental)` is true on the profile and the
  billboard and false on `/cards`, so a printed tier is always earned; refused if already
  holo, via `racerCardTier()`), a **hype package** (10, a paid compliment from
  `OMK_HYPE_LINES` in every What cup? draw the buyer is in for their next 3 GPs: counted in
  GPs in `omk_cosmetics.serial`, ticked down by `omkAfterGpSaved()`, never in draws,
  because a draw is a GET anyone can respin) and a **billboard** (30, 24 hours: the buyer's
  card gets its own SPONSORED slide on `/display/auto-vertical`) and a **cup sponsorship** (25,
30 days, one sponsor per cup, the sponsor buying again adds to the end, anyone else is refused
until it runs out; kind `cup_sponsor`, cup in `ref`): "presented by" with PAID on `/cup/<slug>`,
a line in the map stop's tooltip (`territoryMapPayload()['cups'][]['sponsor']`), a Kartificial
line in What cup? when the draw lands on it (`cupSponsor` in pick_cup's JSON), and on the GP page
of any GP raced inside the paid time (`omkCupSponsorAt()`, so it stays there). Timed cosmetics share
  `omkBuyTimed()` / `omkUntil()` / `omkActive()`: buying more adds to the end.
  **OMK badges** come in two kinds. Eight things DONE at the counter are earned and live
  in `badgeCatalog()` under category `omk` (Piggy Bank 50 held, Recycler 50 dupes, It
  Worked, Hostile Takeover, Outbid, On Air, Clean Conscience, One in a Million). Four
  things merely SPENT towards (Big Spender 150, Full Spectrum, "Time to apply for a new
  grant!" at exactly 0, Media Empire) are built by `omkBoughtBadgeDefs()` outside the
  catalogue like the Founder's, carry `'bought' => true`, and never reach the card's
  Honors tile. All from `omkBadgeFacts()`, once per request in `badgeCareerContext()`.
  Media Empire is recorded when it happens (`omkNoteMediaEmpire()`), because when a hype
  package ran out is stored nowhere. `omkTxn()` nests by running inner calls in the
  outer transaction. Plain badge text says "OMKredits" in words: the Ω̈ drifts there
  **`/admin/omk`** is the admin overview: totals, circulation and weekly in/out drawn as
  inline SVG, sources, a central bank report, sanity checks, sortable balances with
  give/take per row, shop sales, what is running now, and the full ledger (filters, paging,
  CSV). All arithmetic is in `omkEconomy()` / `omkLiveNow()` / `omkCentralBankLines()` /
  `omkSanity()`, tested in check.php. There is no refund: the OMK has a no-returns policy
  A sponsorship goes through the briefing, `omkEnsureAdRead()` appends the line if the
  writer dropped it, and it is attached rather than spent: deleting a rejected draft
  frees it. Test the broadcast path without paying by running with
  `KARTFOLIO_BRIEFING_DUMP` and `-d disable_functions=curl_exec,curl_multi_exec`. A
  wrong require path inside its try/catch failed silently here until an end-to-end run
  caught it, so check.php now verifies every `require __DIR__` target exists
- **Wrapped runs anniversary to anniversary** — `wrappedPeriodFor()` in
  `wrapped_personas.php`: `?year=2026` is 19 Nov 2025 to 18 Nov 2026, "Year 1", worked
  out from the league's first race, never hard-coded. Public from the anniversary for
  `WRAPPED_WINDOW_DAYS` (to 31 December here); admins preview any time. A race on the
  anniversary itself belongs to the next year. The estimated hours played were removed
  on purpose: the page gets shown to outsiders, so do not bring them back
- **Eight team-season badges** (`team_season` category) — `rollCallBadgeFacts()`,
  pure, emitted before the racing gate because 🎟️ Cameo may be a single GP. 🔀 Traded
  and 🙌 Full House land mid-season, Full House once the week has ended so a late
  miss cannot take it back. 🎟️ Cameo, 🚌 Walk-On, 🧮 By the Numbers, 📣 Present,
  🛟 The Decider and 🏟️ Top Scorer describe a whole season and wait until it is over.
  Present counts the weeks anyone raced, so a week the whole league skipped costs
  nobody the badge
- **This looks wrong** — a box on every GP page writes to `result_flags` (POST +
  CSRF + `throttleAllow('result_flag', 5, 10)`, no name or IP stored). Open flags
  lead `/admin/audit`, count beside it in the Admin menu, and are closed there. The
  note is never shown publicly and never reaches a writer
- **Link previews** — `header.php` prints Open Graph tags on every page; a page can
  set `$ogTitle`, `$ogDescription`, `$ogImage` (a site path) before including it.
  `siteUrl()` makes URLs absolute from the request host, never from source. A page
  that includes the header before its data is ready has to compute the preview
  above the include, as index.php and racer.php do
- **RSS** — `/feed` (`feed.php`, `rssFeedXml()` in `includes/feed.php`). Published
  broadcasts only, newest first and not pinned first. No lexicon links: they are
  relative
- **Beaten by the computer** — `cpuAheadStats()` (place − 1 − humans ahead), a table
  on /stats and a line on the profile. **s00 stored ranks among the humans only**, so
  a season with 20+ GPs where 75%+ read exactly 1..n has no CPUs to count and is left
  out; real seasons here top out at 38%. Anything reading `results.rank` as a grid
  place across all seasons has the same trap
- **League in numbers** — `/league-in-numbers`: totals, a calendar of race days, GPs
  and racers per month, weekdays. One pass over `results`. Blue and orange are the
  dataviz reference palette, checked with its validator
- **`/admin/teams` had no `.htaccess` rule for its whole life**, because
  `bin/dev_router.php` falls back to any matching file: a page that works on the dev
  server proves nothing about its route. A new page needs its RewriteRule
- **Seven more badges** — On the Up / From the Back (from the new
  `seasonPlacements()` in `gp_logic.php`: registry-sorted, qualifier-gated,
  cached — the one ranking pages should use for "where did X finish"),
  Purple Patch, Constructor, Fantasy Champion, Bracket Buster, Snake Bitten
  (`snlReplay()` now returns `snakeHits`). The last four are empty until
  teams/fantasy/tournaments have data

- **The league's birthday** — `anniversary.php`: on the anniversary of the first race
  (`leagueAnniversaryOn()`, the same date Wrapped opens, never hard-coded) the homepage
  leads with a 🎂 card and the Lounge sign's panel slot shows the birthday every other
  minute (every minute when the season has no panel of its own; the sign reloads each
  minute). The panel is sized like the team panel, 1120px with four standings rows: at
  1380px the five rows below were squeezed and clipped. `?anniversary=1` on either page
  shows it on any day
- **New here?** — `/new-here` (`new_here.php`), the page for a visitor: what the league
  is, this season and its scoring in one sentence, a race night in four steps, a few
  lexicon words (a fixed player-facing list, not developer terms like "LOL flag"), how
  to join (setting `new_here_join`, blank = a sensible default), and links. Linked from
  the footer and /about
- **The site's own error log** — `error_log.php` points PHP's log at
  `private/data/logs/php-errors.log` (gitignored, two files of 2 MB) on every web request,
  never under the CLI because check.sh reads warnings off stderr. `/admin/errors` groups it
  (numbers and quoted values folded) with a count in the Admin menu. Every try/catch that
  logs and carries on now lands somewhere someone reads. `KARTFOLIO_ERROR_LOG` overrides
  the path for a dev run
- **Profiles on phones** — the season table turns into a card per season below 640px
  (`data-label` on each cell), recent results drop the season column and use short dates
  and headings, and the card takes `--s: 1.3` below 420px. The page used to be 637px
  wide on a 375px phone, and an ancestor clipped the overflow so the last column was
  silently cut rather than scrollable: measure with a script, not by eye

- **Add to home screen** — `/manifest.webmanifest` (`manifest.php`, contents from
  `kartfolioManifest()` in settings.php so check.php can test them): league name, primary
  colour, the OMK seal at 192/512 plus a full-bleed maskable 512. The label under the icon
  is `leagueShortName()`: the `app_short_name` setting, else whole words that fit 12
  characters ("CDN Driftsmidler" → "CDN"). No service worker on purpose: an offline copy
  would show last week's table on race night
- **Racers who have stopped racing** — a section on `/admin/audit`: not retired, no GP in
  180 days (or never raced), each with a one-click Retire (POST + CSRF; it only sets
  `is_retired`, every result stays)
- **Accessibility** — every `[data-tooltip]` element gets keyboard focus and an accessible
  name (an emoji-only one becomes `role="img"` named by its tooltip) or a description, in
  ONE place: the tooltip system in footer.php, with a MutationObserver for cards fetched
  later. Focus shows the tooltip, Escape hides it. Pages never add this themselves.
  Images carry `alt` (`alt=""` where a name sits beside a portrait), form labels are tied
  to their fields with `for`/`id`, and the result-entry rows have `aria-label`s. A "Skip to
  content" link jumps to `#main-content`. Every nameplate colour is at least 3:1 on every
  card, checked in check.php: a new colour that is too light fails the build
- **♾️ Lifer** — raced in every ARCHIVED season that had racing, once there are three
  of them (`everySeason` in `badgeCareerContext()`). Archived only, so the start of a
  new season does not strip it from someone who has not raced yet; skipping a season
  loses it for good once that season is archived
- **Slipstream** (`slipstream`) — 1 point per racer you finish ahead of in a GP (level on GP
  points is half each; humans only), plus `ss_bonus` (the one knob, default 1, 0–5) when that
  racer was above you in the table **on Monday**. The table is frozen for the week: a live
  table was tried first and the order one night's GPs were entered in moved totals by up to
  9 points and flipped a title. Week 1's table is last season's final places
  (`slipstreamSeed()`: the placement snapshot when archived, `seasonPlacements()` otherwise).
  Best `SLIPSTREAM_GPS_PER_WEEK` (3) GPs of a week count, and the best
  `SLIPSTREAM_WEEK_SHARE` (three quarters, rounded up) of the weeks **the league has raced so
  far**, so a week nobody raced costs nobody. Pure engine `slipstreamFromRows()`, cached
  wrapper `slipstreamSeason()` keyed on season + bonus, replay via its `frames`. Tie-break is
  two levels, so it has its own `sort` + `tie_explain`: the head-to-head record **inside the
  group of level racers**, then `plain` (the score with no bonus at all). `trim_zeros` on the
  registry entry prints 53 and 52.5 through `scoreText()`; half points exist, so
  `whole_points` would round them away. Replayed before it was built (s01, s02, s04): Tom or
  Dom finish ahead of everyone else in 70–98% of shared GPs, so every system that adds up
  points is theirs, but the best racer in the room wins only 56–67% of single GPs. At +1 it
  opens s01 and tightens every table; s04 stays Tom's at any setting. **Known and accepted:**
  a strong racer who arrives late finds everyone above them, so every win counts double until
  they catch up (Dom tied s01 from 4 of 8 weeks). The GP page shows what each racer took
  from that GP through the registry's optional `gp_notes` fn and `scoringGpNotes()`, so
  the page does not ask which system is running; a new system that wants a line there adds
  the key. The Lounge sign's panel is `slipstreamWeekBoard()`: the table as it froze on
  Monday, with each racer's week so far. Replayed and dropped along the way: a
  handicap from past averages (Tom improves every season), weekly fixtures (half were
  walkovers), a grand final (Tom 59–77% on s04 form). Proposed alongside it and not built: a
  rung ladder (you can only climb when the people above you are in the room, and the top rung
  has no reason to race) and pairs drawn from the table each GP
- **The GP page on phones** — `/timeline/<gpid>` was about 100px wider than a 375px screen
  (the results table is 460px and its section does not scroll). Below 640px each result is a
  card: rank, racer and points on one line, character and Elo change under it, flags on
  their own line and allowed to wrap. Measured at 375 and 320 on GPs with and without flags
- **Secret Santa** (`secret_santa`, holiday 2026: 16 Dec – 3 Jan) — a casual season: your best
  `sn_best_n` (4) GPs plus one present. All of it is in `private/includes/secret_santa.php`,
  required at the end of gp_logic.php. **The draw** (`santa_draw`, made on `/admin/santa`
  before the first race) is one loop through last season's racers (`santaDefaultPool()`,
  tick in or out), so nobody draws themselves and no two give to each other
  (`santaLoopValid()`; fewer than three is refused). It can be redrawn until the first
  present is sealed. **A present** (`santa_presents`) is sealed at the giftee's first race by
  `santaSync()` (after every saved GP, and `santaSyncIfNeeded()` on the homepage, the Lounge
  sign, /secret-santa and the profile): one GP score from the Santa, their best GP of the
  season up to and including that race or their career average rounded, whichever is higher
  (`santaPresentValue()`), so opening early is never worse than their usual. Someone outside
  the draw gets an OMK present worth the league average and gives none. **A present counts
  only once opened** on /secret-santa with the racer's profile code (POST + CSRF +
  `throttleAllow('santa')`), which plays an unwrapping once (session flash). Each present
  under the tree is a button: a wrapped one opens a `<dialog>` code prompt for that racer
  (a wrong code brings the prompt back with the reason, and `#present-N`, which the profile
  card links to, opens it); an opened or unearned one opens an info box with a profile link.
  **Santa hats**: `santaHats($pdo, $season)` (true on a Secret Santa season) puts
  `assets/img/santa-hat.svg` on each homepage standings portrait (`.racer-portrait--hat`,
  sitting on the circle's top edge) and on the character of every trading card ASKED FOR
  in that season (`.tc-art-hat` wraps the art), even one that falls back to an older
  season's numbers. html2canvas draws the SVG, so downloaded cards keep the hat. Unopened ones
  count once the season is over and are marked `opened_by = 'omk'`: kind gifts only. The value
  is sealed at the first race, not at the click, or the best play would be never to open it.
  A Santa can look up their giftee and what the present is worth on the same page; the
  answer is shown to them and stored nowhere. Givers are revealed only when the season is
  ARCHIVED (/secret-santa lists them, the ceremony opens "The Most Generous Secret Santa"),
  because the ceremony and the page are public. In the replay frames a present counts from
  the first GP at or after its opening, and always in the last frame, so the chart ends on
  the table. Standings print "104 🎁" while a present is wrapped (`displaySanta`), the
  homepage and sign banner announce openings (`bannerSanta`), the GP page marks where a
  present was earned (`santaGpNotes`), the Lounge sign shows the tree, the profile a card.
  Replayed before it was built: one present per season against weekly presents and "best
  night above your number"; the user chose best 4 + one present because the regulars would be
  away. The check suite's counter-bribe test was measuring an absolute OMK balance and broke
  once the fixture's running season had weeks after the OMK epoch; it measures the change now
- **Push notifications** — `private/includes/webpush.php`, plain PHP + openssl + curl, no
  Composer. VAPID (ES256 JWT) with the site key pair in the gitignored config.php
  (`vapid_public`, `vapid_private`: raw P-256 point and scalar, base64url; `vapid_subject`),
  made ON THE HOST with `php bin/vapid_keys.php --subject=https://…` (refuses to replace an
  existing pair without `--force`: new keys orphan every subscription). Payload encryption is
  RFC 8291 aes128gcm, one record; `pushEncrypt()` takes the salt and server key as parameters
  so check.php reproduces the RFC's worked example byte for byte. `/notifications` is the
  opt-in (the browser prompts only after a tap; on an iPhone only in the home-screen app,
  iOS 16.4+, and the page says so in Safari); `/api/push` subscribes, unsubscribes and sends
  a test (POST + CSRF + `throttleAllow('push')`; naming a racer needs their profile code).
  **Only push-service hosts are accepted** (`pushEndpointAllowed`), because the server POSTs
  to the endpoint and an arbitrary URL would be an SSRF. `public_html/sw.js` is push-only:
  no fetch handler, no cache. Triggers: a saved GP (`pushAfterGpSaved`, from add_result; a
  linked racer's copy says where they finished) plus any Secret Santa present that GP sealed,
  and a broadcast's first publication (`pushAfterPublish`, from the News desk's publish/pin
  of a DRAFT, and from the two APIs that publish straight away; `recap_archive.pushed_at`
  makes it once, and the migration marks everything published before it as announced so
  pinning an old story never pushes). Sending runs after the response via `pushLater()`
  (`fastcgi_finish_request`). A 404/410 deletes the subscription. Tested against the real FCM
  and Mozilla services with made-up subscriptions (both answered "unknown subscription", not a
  signature or encryption error); delivery to a real phone and the code slips were confirmed
  by the user on the live site, 14 Dec 2026
- **OMRacer** — `/omracer` (`omracer.php`, `private/includes/racer_session.php`): a racer logs
  in once with their profile code and every page that asks for it knows them
  (`omracerCurrent()` / `omracerIs()`): Secret Santa (own present opens with one tap, giftee
  without a code), the OMK Exchange (their account opens by itself; `omkCounterIsOpen()` is
  unchanged and still covers a typed code), edit-profile, the soul shop and `/api/push`
  (notifications link to them). Acting for ANOTHER racer still needs that racer's code. A
  plain login is the browser session and ends after `OMRACER_IDLE_SECONDS` (2 h) unused, so
  the Gameslab tablet does not stay logged in; "remember me on this phone" sets the
  `omracer` cookie (`<login id>.<random token>`, HttpOnly, Secure, SameSite=Lax, 30 days) and
  only `sha256(token)` is stored in `racer_logins`. `racers.session_gen` is copied into each
  session and login; bumping it ("Log out everywhere", or `profileCodeIssue()`) ends them all.
  The page holds six boxes: Secret Santa, OMKredits (balance, last five ledger lines),
  profile, notifications (devices linked), stickers and card, the season so far. The nav shows
  "🪪 Name" or "🪪 Log in"; header.php reads the login before any output because a
  remember-me cookie may be refreshed. The code slips' QR now opens `/omracer?r=<id>` with the
  name chosen, never the code
- **Profile-code slips** — `/admin/code-slips`: issue codes to every active racer without one
  (or reissue chosen ones) and print them as slips with a QR code to the OMRacer login. The codes exist only in that POST
  response; the QR carries the page address, never the code
- **Slipstream and Secret Santa badges** — `slipstreamBadgeFacts()` (gp_logic.php) and
  `santaBadgeFacts()` (secret_santa.php), merged into `badgeSeasonContext()['seasonFacts']`
  and emitted before the racing gate. Slipstream: 🪝 Tow (beat the Monday leader 3+ times),
  🧲 Marked (led the Monday table 3+ weeks; the seeded first week does not count), 🚛 Full Tow
  (15+ in a week), and once the season is over 🛻 Tow Truck (gave away the most bonuses) and
  🏎️ Late Braker (first raced after halfway, finished top 3). Secret Santa: ⛄ Home for
  Christmas (raced 24–26 Dec), 🥂 Auld Lang Syne (31 Dec / 1 Jan), 🔔 Christmas Eve (opened it
  on the 24th), once over 🍪 Milk and Cookies (present beat your own best GP) and 🎄 Left Under
  the Tree (never opened), and once ARCHIVED 🎅 Most Generous Santa and 🦌 Made It Count. The
  giving badges wait for archive because a badge is public and would give the draw away
- **Guest racers were proposed and dropped** by the user (14 Dec 2026): guests stay ordinary
  racers. If it comes back, a separate `guest_results` table keeps every existing results
  query (234 of them) blind to guests without touching them

## Parked work — pick up from here

### Results-screen scanner (photo → add-result form)

Approved by the user, waiting on the go/no-go test. The earlier attempt
(`api/ocr_gemini.php`, deleted in d20447a) was never trusted enough to use.

**What exists** (commit 93ed568, not wired into any page):
`private/includes/result_scan.php` — `resultScanRead()` (one structured-output
Gemini call: per visible row the character name as printed, the bar colour
`none|red|blue|green|yellow`, the total, a `readable` flag, plus `cut_off`) and
`resultScanCheck()` (arithmetic + rank derivation + problems list).
`scanCanonicalCharacter()` maps screen names to stored ones ("Orange Yoshi" →
"Yoshi (Orange)", "Birdo (Black)" → "Birdo", "Villager" → "Villager").
`bin/scan_eval.php` scores a model against `private/data/scan_fixtures/`
(gitignored: 20 photos of real GPs + `expected.json`, hand-checked against the
DB — s03gp07/08/17/22/26/27, s02gp232–236, 262, 266–267, 272–276, 282).

**Facts established on those 20 photos** (do not re-derive):
- The screen shows only character names. Humans = rows with a solid coloured
  bar; CPU rows are dark/grey/see-through (scenery can tint them blue).
- A four-race GP's twelve totals always sum to **328** (82 per race). 18/18
  complete photos did. 246 = photo taken after race 3.
- **Never read the position column.** A photo taken while totals animate shows
  that race's finishing order beside the GP totals (s03gp22). Rank from points,
  ties sharing a place, matched the stored rank for **74/74** human rows.
- **Colour does not identify a racer** — it changes within a night when
  controllers reconnect (five racers did). **Character does**, usually: match
  each human row to the GP's line-up by character history → 70/74 right; the
  rest were two humans on the same character (s02gp236, two Baby Rosalinas —
  leave blank or break the tie with that night's earlier colour) and a real
  data-entry error. Racers rarely switch character; when they do (Dom → King
  Boo, Dino → Link) elimination solves it if one racer and one row are left.
- Stored characters are partly the form's autofill, not what was played: the
  scanner should save what is on screen.
- The photos found a wrong result: s02gp274 had Tom and Tegan's points the
  wrong way round. Fixed on the live DB 2026-09-27 (snapshot
  `backups/league-pre-s02gp274-swap.db` on the server).

**Model results so far:** gemini-2.5-flash read 182/182 totals right on 8
photos (6 pass, 2 caught, 0 silently wrong); its one slip — a CPU row with a
blue position arrow taken for a human — is addressed in the prompt (untested).
gemini-2.5-flash-lite read 117/117 totals right but marked 6–12 rows per photo
as human: unusable. **Use gemini-2.5-flash only, never a lighter fallback.**

**User decisions:** stay on the **free tier** (20 requests/day per model, 5/min,
shared with the newscasts; normal days are 1–3 GPs). **One read per photo.**
**Photos are thrown away** after the scan. The manual form stays as is.

**Next steps:**
1. Finish the test: `php bin/scan_eval.php --limit=10` on two days (reads are
   cached under `scan_fixtures/reads/`, a run stops at the daily quota). Gate:
   0 SILENTLY WRONG and ≥18/20 read right (PASS or PASS, flagged).
2. If it passes, build: a scan button on add_result.php → POST `/api/scan-result`
   (wall code + `verify_csrf()` + `throttleAllow`, `@set_time_limit`, image
   shrunk in the browser to ~1600px JPEG, never stored). Prefill rows from the
   GP's line-up (start from the last GP's racers, as What cup? does); match by
   character history, tie-break by tonight's earlier colour, else leave the
   racer blank. Points and derived rank fill in; cup from tonight's What cup?
   draw. Show every problem beside the form: checksum, cut-off rows, more
   players than the line-up, a character nobody racing has played. On a quota
   error say "enter it by hand today" — no fallback model.

## When in doubt

- Read the `README.md` for what the system does.
- Read this file (`CLAUDE.md`) for how to work on it.
- Grep `gp_logic.php` if you're touching anything scoring-related.
- Use `php -l` and inline smoke tests before claiming a feature works.
- If the user says "do X," do X concisely — don't ask for clarification
  unless you genuinely cannot proceed.
