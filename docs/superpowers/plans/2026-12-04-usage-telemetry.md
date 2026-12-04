# Usage telemetry implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Count daily and weekly Coilbox users per version with no identifiers, and chart them on `/ops` beside the existing download counts.

**Architecture:** Coilbox posts `{version, first_this_week}` to `POST /api/v1/usage`. The hub adds 1 to counter rows in a new `app_usage` table. A `Usage` domain class does the writes and the chart reads, including weekly totals of the existing `download_day` rows. `/ops` gets a "Usage" section of server-rendered SVG line charts.

**Tech stack:** Laravel, MariaDB in production, SQLite in memory and MariaDB in tests, Blade, Tailwind, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-04-usage-telemetry-design.md`. The Coilbox app side is tomjn/coilbox#5606 and is not part of this plan.

## Global constraints

- Read `hub-php/AGENTS.md` first. All paths below are relative to `hub-php/`.
- Never store, log, or hash the request IP. The rate limiter keys on it in the cache, like the existing limiters, and that's the only place the IP is used.
- Version format: `^\d+\.\d+\.\d+$`, at most 20 characters.
- Rate limit: `Limit::perMinutes(5, 30)` per IP, the owner's choice.
- Windows: 30 days for daily charts, 26 weeks for weekly charts. The five versions with most users get their own line, and the rest go into "other".
- Days are UTC dates. Weeks are ISO weeks, keyed by their Monday.
- Queries must run on SQLite and MariaDB. Do the week bucketing for downloads in PHP, not with SQL date functions.
- No new Composer or npm packages. No model classes, matching `download_day`.
- The comment and Markdown hook rejects semicolons and em dashes.
- Run tests with `php artisan test --filter <name>` from `hub-php/`. CI also runs them on MariaDB.

## Review focus

1. A version string that's valid but odd, like `10.200.3000`. It's accepted and stored as it is. Covered by Task 2's validation test.
2. `first_this_week` sent as the string `"true"` or `1` by a client. Laravel's `boolean` rule accepts `true`, `false`, `1`, `0`, `"1"` and `"0"`. Anything else gets `422`. Pinned in Task 2.
3. A window where some days have no rows. Those days must show as zero in the series, not be skipped, or the lines would join the wrong dates. Pinned in Task 3.
4. A brand new hub with no usage or download rows. `/ops` must still render, with an empty-state line instead of charts. Pinned in Task 4.
5. More than five versions in a window. The sixth and later must add into "other", and the "other" line must equal their sum. Pinned in Task 3.

---

### Task 1: The `app_usage` table and recording a report

**Files:**
- Create: `database/migrations/2026_12_30_120000_create_app_usage_table.php`
- Create: `app/Domain/Usage/Usage.php`
- Test: `tests/Unit/Usage/UsageTest.php`

**Interfaces:**
- Produces: `Usage::record(string $version, bool $firstThisWeek): void`. Table `app_usage(period string(4), period_start date, version string(20), count unsigned int)`, primary key (`period`, `period_start`, `version`).

- [ ] **Step 1: Write the failing tests** in `UsageTest` (uses `RefreshDatabase`, freeze time with `$this->travelTo('2026-12-03 15:00:00')`, a Thursday whose ISO week starts `2026-11-30`):
  - `test_a_report_counts_one_for_today`: `Usage::record('1.35.0', false)` gives a `day` row for `2026-12-03`, `1.35.0`, count 1, and no `week` row.
  - `test_a_first_report_of_the_week_also_counts_for_the_week`: `record('1.35.0', true)` gives the `day` row and a `week` row for `2026-11-30`, count 1.
  - `test_two_reports_on_one_day_add_up`: two `record('1.35.0', false)` give a count of 2 on one row.
  - `test_versions_count_separately`: `1.35.0` and `1.34.0` give two rows.
  - `test_a_database_failure_is_logged_without_throwing`: drop the table with `Schema::drop('app_usage')`, call `record`, assert no exception and `Log::shouldReceive('error')` once, with a context that has no `ip` key.
- [ ] **Step 2: Run** `php artisan test --filter UsageTest`. Expected: FAIL, class not found.
- [ ] **Step 3: Write the migration**, then implement `Usage::record`. Use one `DB::table('app_usage')->upsert([...rows], ['period', 'period_start', 'version'], ['count' => DB::raw('app_usage.count + 1')])`, copying `Downloads::record`. Day is `now()->toDateString()`, week start is `now()->startOfWeek(Carbon::MONDAY)->toDateString()`. Catch `QueryException` and `Log::error('A usage report could not be counted', ['error' => ...])`. The class docblock says no IP or identifier is kept and points to the spec.
- [ ] **Step 4: Run** `php artisan test --filter UsageTest`. Expected: PASS.
- [ ] **Step 5: Commit** with message `Count usage reports per version by day and week`.

### Task 2: `POST /api/v1/usage`

**Files:**
- Create: `routes/api/usage.php`
- Create: `app/Http/Controllers/Usage/UsageApiController.php`
- Modify: `app/Providers/AppServiceProvider.php`, adding a limiter after `link-image`
- Test: `tests/Feature/Usage/UsageApiTest.php`

**Interfaces:**
- Consumes: `Usage::record` from Task 1.
- Produces: the route `POST usage` with `->middleware('throttle:usage')`, plus `Route::options('usage', ...)` returning `Api::preflight()`. This matches `routes/api/games.php`.

- [ ] **Step 1: Write the failing tests:**
  - `test_a_report_returns_204_and_counts`: post `{"version":"1.35.0","first_this_week":true}`, assert 204 and empty body, `day` and `week` rows with count 1.
  - `test_first_this_week_defaults_to_false`: post `{"version":"1.35.0"}`, assert 204 and no `week` row.
  - `test_a_bad_version_is_refused` with a data provider: missing, `""`, `"1.35"`, `"v1.35.0"`, `"1.35.0-beta"`, `"1.35.0\n"`, a 21 character digits string `"1234567.1234567.12345"`, and the number `135`. Each gets 422, and `app_usage` stays empty. Also post `"10.200.3000"` and assert 204.
  - `test_first_this_week_must_be_a_boolean`: `"yes"` gets 422, `1` and `"1"` get 204 and a `week` row.
  - `test_the_31st_report_in_five_minutes_is_refused`: 30 posts get 204, the 31st gets 429.
  - `test_no_table_holds_the_address`: post with `REMOTE_ADDR` `203.0.113.7`. For every table from `Schema::getTableListing()`, assert no row contains that string, by serialising each row with `json_encode`.
- [ ] **Step 2: Run** `php artisan test --filter UsageApiTest`. Expected: FAIL with 404.
- [ ] **Step 3: Implement.** Write the controller's `store(Request $request): Response`. Validate `version` as `required|string|max:20|regex:/^\d+\.\d+\.\d+$/D` and `first_this_week` as `sometimes|boolean`. On a validation failure, return `Api::error('...', 422)` in the API's error shape, worded like the other API errors. Call `Usage::record`, then return `new Response('', 204, Api::CORS_HEADERS)`. Add `RateLimiter::for('usage', ...)` with `Limit::perMinutes(5, 30)->by('usage|'.$request->ip())` and the `Api::error('Too many usage reports from this address. Try again in a few minutes.', 429)` response, copying `auth-authorize`. Its comment says the limit lets a LAN party of installs report from one address.
- [ ] **Step 4: Run** `php artisan test --filter UsageApiTest`. Expected: PASS.
- [ ] **Step 5: Commit** with message `Take usage reports from Coilbox at POST /api/v1/usage`.

### Task 3: Reading the chart series

**Files:**
- Modify: `app/Domain/Usage/Usage.php`
- Test: `tests/Unit/Usage/UsageSeriesTest.php`

**Interfaces:**
- Produces:
  - `Usage::users(string $period, int $count): array` takes `'day'` or `'week'` and returns `['starts' => list<string>, 'lines' => list<array{name: string, values: list<int>}>, 'total' => list<int>]`. `starts` is the oldest first, ending today or this week's Monday. `lines` has the top five versions by sum over the window, in that order, then `other` if any are left. `total` is the sum per period.
  - `Usage::downloads(string $period, int $count): array` has the same shape, with one line per kind in the order `game`, `map`, `item`, read from `download_day`. Weeks add up the day rows in PHP.

- [ ] **Step 1: Write the failing tests**, with time frozen at `2026-12-03 15:00:00`:
  - `test_days_with_no_reports_are_zero`: rows on `2026-12-01` and `2026-12-03` only. `users('day', 3)` gives `starts` `['2026-12-01','2026-12-02','2026-12-03']` and values `[n, 0, m]`.
  - `test_the_top_five_versions_get_lines_and_the_rest_are_other`: seven versions with distinct totals. Assert five named lines in descending order, an `other` line equal to the sum of the last two, and `total` equal to the sum of all seven.
  - `test_other_is_left_out_when_there_are_five_versions_or_fewer`.
  - `test_weekly_users_read_week_rows_not_day_rows`: day rows alone give zero weekly users.
  - `test_weekly_downloads_add_up_their_days`: `download_day` rows for `map` on `2026-11-30` (3) and `2026-12-02` (4), and one on `2026-11-29` (5, the week before). `downloads('week', 2)` gives map values `[5, 7]`.
  - `test_an_empty_hub_gives_zero_series`: no rows, `total` all zeros, `lines` empty.
- [ ] **Step 2: Run** `php artisan test --filter UsageSeriesTest`. Expected: FAIL.
- [ ] **Step 3: Implement** both methods. Build the `starts` list in PHP. Read rows with `period_start >= starts[0]`, or `day >= ...` for downloads, and fill a zero array per line.
- [ ] **Step 4: Run** `php artisan test --filter UsageSeriesTest`. Expected: PASS.
- [ ] **Step 5: Commit** with message `Read daily and weekly users and downloads for the ops charts`.

### Task 4: Usage section on `/ops`

**Files:**
- Create: `resources/views/components/ops/trend.blade.php`
- Modify: `app/Http/Controllers/Moderation/OpsController.php:37-44`
- Modify: `resources/views/moderation/ops.blade.php`, adding a `<section aria-labelledby="usage">` before the Storage section at line 95, in the same markup style
- Test: `tests/Feature/Moderation/PagesTest.php`

**Interfaces:**
- Consumes: `Usage::users`, `Usage::downloads` from Task 3.
- Produces: `<x-ops.trend :label="..." :series="..." />`. It takes the Task 3 shape and copies the SVG pattern of `components/replays/chart.blade.php` (320 by 140 viewBox, `vector-effect="non-scaling-stroke"`). It differs in three ways:
  - one polyline per line, with colours from a fixed list of six in the component, `other` in neutral grey
  - a visible legend listing each line's name and its latest value
  - first and last `starts` dates under the axis, formatted like `16 Sept 2026`, matching the existing page

  The SVG `aria-label` gives the label and each line's latest value.

- [ ] **Step 1: Write the failing tests** in `PagesTest`, reusing the Supabase fakes from `test_the_allowances_page_shows_counted_meters_and_no_figure_for_the_dashboards`:
  - `test_the_allowances_page_shows_usage_and_downloads`: seed `app_usage` day and week rows for `1.35.0` today, and a `download_day` row for `map` today. Assert the HTML contains `Usage`, `Users this week`, `Users today`, `1.35.0`, `Weekly users`, `Daily users`, `Daily downloads` and `Weekly downloads`.
  - `test_the_usage_section_says_when_there_are_no_reports_yet`: no rows. Assert `No usage reports yet.` and no `Weekly users` chart.
  - The existing `AccessTest` covers people who aren't moderators being refused at `/ops`. Run it, don't duplicate it.
- [ ] **Step 2: Run** `php artisan test --filter PagesTest`. Expected: the two new tests FAIL.
- [ ] **Step 3: Implement.** Pass `'usage' => ['weekUsers' => Usage::users('week', 26), 'dayUsers' => Usage::users('day', 30), 'weekDownloads' => Usage::downloads('week', 26), 'dayDownloads' => Usage::downloads('day', 30)]` to the view. The section has:
  - a `<dl>` with "Users this week" and "Users today". Each is the last `total` value, followed by that period's per version split.
  - four `x-ops.trend` charts, titled "Weekly users", "Daily users", "Daily downloads" and "Weekly downloads".
  - a one line note: "Counted from Coilbox's daily report, which holds only the app version. An upgrade counts as a new user that week."

  When every user total is zero, show `No usage reports yet.` in place of the user figures and charts. The download charts still show.
- [ ] **Step 4: Run** `php artisan test --filter "PagesTest|AccessTest"`. Expected: PASS.
- [ ] **Step 5: Look at it.** Run `scripts/local-services.sh status`, then `up`. Seed a few rows with `php artisan tinker`, open `http://localhost:8100/ops` signed in as a moderator, and screenshot it with `agent-browser` for the PR. Then run `scripts/local-services.sh down`.
- [ ] **Step 6: Commit** with message `Chart users per version and downloads on /ops`.

### Task 5: Privacy page

**Files:**
- Modify: `resources/views/auth/privacy.blade.php:3-5,17,22-27`
- Test: `tests/Feature/PrivacyPageTest.php`

- [ ] **Step 1: Write the failing test** `test_the_privacy_page_describes_the_usage_report`. It asserts the page contains `Coilbox sends the hub a short report once a day` and does not contain `no analytics`.
- [ ] **Step 2: Run** `php artisan test --filter PrivacyPageTest`. Expected: FAIL.
- [ ] **Step 3: Edit the page.**
  - Line 22 becomes `You do not need an account to browse or download. The hub has no adverts and no tracking cookies.`
  - Add a list item after the download line: `Coilbox sends the hub a short report once a day saying which version it is, so we can count how many people use each version. The hub keeps only the number of reports per version per day and per week. It doesn't keep your IP address or anything that identifies you. You can turn the report off in Coilbox's settings.`
  - Add "usage counting" to the comment at line 4.
  - Set "Last updated" to the day this ships.
- [ ] **Step 4: Run** `php artisan test --filter PrivacyPageTest`. Expected: PASS.
- [ ] **Step 5: Run the whole suite** with `php artisan test`. Expected: PASS.
- [ ] **Step 6: Commit** with message `Say on the privacy page what the usage report sends and keeps`.
