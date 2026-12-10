# Ashbi Events, Stage 1 (Events) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A working free events plugin: add and repeat events, show them in any design, calendar files, and import. No RSVPs or tickets yet.

**Architecture:** Events are a post type; every date an event happens is a row in one custom table, with an ID that never changes. A pure PHP rule engine works out dates, a pure sync planner decides which rows to keep, move, add or remove, and everything on screen reads rows through one store. All display paths (block, shortcode, custom designs, calendar files) share one list of event details.

**Tech Stack:** PHP 8.2, WordPress 6.6+, plain JavaScript (no build step), Ashbi UI kit 1.2.0. Tests: plain PHP scripts (run locally), wp-env scripts and Playwright + axe (run on GitHub).

**Spec:** `docs/superpowers/specs/2026-12-10-ashbi-events-design.md`

## Global Constraints

- WordPress 6.6 and PHP 8.2 minimum. Slug and text domain `ashbi-events`; prefix `ashbev`; namespace `Ashbi\Events`, loaded from `src/` by an autoloader copied from Ashbi Subscriptions.
- Every feature free: no upsells, tracking or calls to outside services. Map links are plain links.
- The event form is not the block editor, and works at phone width (390px).
- Front-end output works without JavaScript. Every look passes axe contrast checks in light and dark.
- Times follow the site's time zone, and stay put when clocks change. Dates are made 24 months ahead, topped up daily. Past dates are kept.
- Every form checks a nonce and a capability. Every value is escaped for where it's printed.
- Plain English at about grade 8. Every message says what to do next. All text translatable.
- Commits end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Never publish, tag, deploy or merge without Cameron's OK. WordPress.org submission waits until Stage 3.

## Review Focus

1. **The site's time zone changes after events exist.** A 7 pm event must stay 7 pm. (Task 3)
2. **An event that runs past midnight** (10 pm to 2 am) stays listed until it ends, and shows on its start day in the month view. (Tasks 3, 5)
3. **Awkward text in names:** quotes, `<`, emoji, `{link}`, or a `javascript:` address must never break the page or run. (Task 6)
4. **Someone edits a live repeating event twice quickly,** or saves in two tabs: no duplicate dates. (Task 3)
5. **The Events Calendar is still active,** and both plugins want `/event/…` addresses. (Tasks 4, 8)

## Calls made in this plan

- **Event page address** is `/event/name/`, or `/ashbi-event/name/` while The Events Calendar is active. A single date adds `?ashbev_date=ID`.
- **A repeating event's first date** is the first match on or after its start date.
- **Changing the date of a one-off event** moves its one date rather than adding a second.
- **`price` and `spots`** exist as details now and print nothing until Stages 2 and 3.
- **The online link** is public in Stage 1, since nobody can book yet. It's kept out of the REST API, ready for Stage 2.
- **Cancelled dates** stay on the page, marked "Cancelled", until they've passed.

## Files

| File | Job |
|---|---|
| `ashbi-events.php`, `uninstall.php` | Start, stop, remove |
| `src/Plugin.php`, `src/Install.php`, `src/Autoloader.php` | Hooks; table, role and version |
| `src/Domain/Rule.php` | Repeat rules to dates (no WordPress calls) |
| `src/Domain/SyncPlan.php` | What to do with existing dates (no WordPress calls) |
| `src/Dates/Store.php`, `src/Dates/Sync.php` | The dates table; saving and topping up |
| `src/Mutex.php` | Copied from Ashbi Subscriptions |
| `src/Event/Type.php`, `src/Event/Access.php`, `src/Event/Fields.php` | Post type; role; reading and saving fields |
| `src/Admin/EventForm.php`, `EventList.php`, `Studio.php`, `QuickStart.php`, `ImportPage.php`, `Settings.php` | One screen each |
| `src/Display/Details.php`, `Listing.php`, `Month.php`, `EventPage.php`, `Design.php`, `Blocks.php` | Everything visitors see |
| `src/Calendar/IcsWriter.php`, `src/Calendar/Feed.php` | Calendar files |
| `src/Import/IcsReader.php`, `CsvReader.php`, `TecReader.php`, `Importer.php` | Import |
| `src/Abilities.php` | AI assistants |
| `blocks/{events,design,detail}/block.json`, `assets/js/{blocks,event-form}.js`, `assets/css/{style,admin}.css` | Front and editor |

---

### Task 1: Plugin skeleton and checks

**Files:** Create `ashbi-events.php`, `src/Plugin.php`, `src/Install.php`, `src/Autoloader.php`, `src/Mutex.php`, `assets/ashbi-ui/*`, `scripts/*`, `.distignore`, `.gitattributes`, `.gitignore`, `.wp-env.json`, `.github/workflows/ci.yml`, `LICENSE`, `readme.txt`, `tests/run.sh`. Test: `tests/unit/package-test.php`.

**Interfaces — Produces:** constants `ASHBEV_VERSION` ('1.0.0'), `ASHBEV_PATH`, `ASHBEV_URL`; `Plugin::boot(): void`; `Install::activate(): void`; `Install::maybe_upgrade(): void` (on `admin_init` and the first front-end load after an update, per site); `bash tests/run.sh` runs every `tests/unit/*-test.php`.

- [ ] **Step 1:** Write `package-test.php`: versions in the main file and `readme.txt` match; the kit has `front.css`, `admin.css`, `studio.js`, `looks.php` and no `__P__`; no file in `src`, `assets` or `blocks` contains `wp_remote_`, `fetch('http` or `curl_`; the built zip has `assets/ashbi-ui/looks.php` and nothing from `tests/`, `docs/` or dotfiles.
- [ ] **Step 2:** Run `bash tests/run.sh`. Expected: FAIL, no `ashbi-events.php`.
- [ ] **Step 3:** Build the kit from Mega Menu's `feat/kit-1.2`: `node kit/build.js --prefix ashbev --domain ashbi-events --out <repo>/assets/ashbi-ui`. Copy the scripts and CI from Portfolio Grid, renamed: jobs `lint` (PHP 8.2 and 8.4), `wordpress` (wp-env, each `tests/integration/*.php`), `browser`, `plugin-check` (strict). Add a `wordpress` run on WordPress 6.6.
- [ ] **Step 4:** Run `bash tests/run.sh`. Expected: PASS.
- [ ] **Step 5:** Commit `feat: plugin skeleton`.

### Task 2: Repeat rules

**Files:** Create `src/Domain/Rule.php`. Test: `tests/unit/rule-test.php`.

**Interfaces — Produces:**
- `Rule::from_array( array $r ): Rule`, throwing `\InvalidArgumentException` with a message an owner can read. Keys: `freq` (`none|daily|weekly|monthly_date|monthly_weekday|yearly|list`), `interval` (weeks, 1–52), `days` (1 Monday – 7 Sunday), `ordinal` (1–4, or -1 for last), `weekday`, `until` (`Y-m-d`), `count` (1–1000), `dates` (`Y-m-d` list), `except` (`Y-m-d` list).
- `Rule::starts( \DateTimeImmutable $first, \DateTimeImmutable $horizon ): array` — local clock times, held in UTC so clock changes can't shift them. Capped at 1000.
- `Rule::to_array(): array`.

- [ ] **Step 1:** Write the tests. `on( $rule, $first, $horizon )` returns `Y-m-d` strings:

```php
same( array( '2027-01-01', '2027-01-08', '2027-01-15' ), on( array( 'freq' => 'weekly', 'days' => array( 5 ), 'count' => 3 ), '2027-01-01 19:00', '2029-01-01' ) );
// Start isn't a match: the first Tuesday after it is.
same( array( '2027-01-05' ), on( array( 'freq' => 'weekly', 'days' => array( 2 ), 'count' => 1 ), '2027-01-01 19:00', '2029-01-01' ) );
// Every two weeks, two days: weeks count from the start's own week (Monday first).
same( array( '2027-01-04', '2027-01-06', '2027-01-18', '2027-01-20' ), on( array( 'freq' => 'weekly', 'interval' => 2, 'days' => array( 1, 3 ), 'count' => 4 ), '2027-01-04 09:00', '2029-01-01' ) );
// Months without a 31st are skipped.
same( array( '2027-01-31', '2027-03-31', '2027-05-31' ), on( array( 'freq' => 'monthly_date', 'count' => 3 ), '2027-01-31 10:00', '2029-01-01' ) );
same( array( '2027-01-12', '2027-02-09' ), on( array( 'freq' => 'monthly_weekday', 'ordinal' => 2, 'weekday' => 2, 'count' => 2 ), '2027-01-01 10:00', '2029-01-01' ) );
same( array( '2027-01-29', '2027-02-26' ), on( array( 'freq' => 'monthly_weekday', 'ordinal' => -1, 'weekday' => 5, 'count' => 2 ), '2027-01-01 10:00', '2029-01-01' ) );
// 29 February only in leap years.
same( array( '2028-02-29', '2032-02-29' ), on( array( 'freq' => 'yearly' ), '2028-02-29 10:00', '2033-01-01' ) );
// The end date counts; exceptions and repeats in a list drop out; lists are sorted.
same( array( '2027-01-01', '2027-01-02', '2027-01-04' ), on( array( 'freq' => 'daily', 'until' => '2027-01-04', 'except' => array( '2027-01-03' ) ), '2027-01-01 10:00', '2029-01-01' ) );
same( array( '2027-02-01', '2027-03-01' ), on( array( 'freq' => 'list', 'dates' => array( '2027-03-01', '2027-02-01', '2027-03-01' ) ), '2027-02-01 10:00', '2029-01-01' ) );
// 7 pm stays 7 pm across a clock change.
same( array( '19:00', '19:00' ), times( array( 'freq' => 'weekly', 'days' => array( 7 ), 'count' => 2 ), '2027-03-07 19:00', '2029-01-01' ) );
throws( array( 'freq' => 'weekly', 'days' => array() ), 'Pick at least one day' );
throws( array( 'freq' => 'daily', 'until' => '2027-13-40' ), 'end date' );
```

- [ ] **Step 2:** Run `php tests/unit/rule-test.php`. Expected: FAIL, class not found.
- [ ] **Step 3:** Implement `Rule`.
- [ ] **Step 4:** Run it again. Expected: PASS.
- [ ] **Step 5:** Commit `feat: repeat rules`.

### Task 3: The dates table

**Files:** Create `src/Domain/SyncPlan.php`, `src/Dates/Store.php`, `src/Dates/Sync.php`; modify `src/Install.php`. Tests: `tests/unit/sync-plan-test.php`, `tests/integration/dates.php`.

**Interfaces — Consumes:** `Rule`. **Produces:**
- Table `{prefix}ashbev_dates`: `id` (auto), `event_id`, `slot` (`Y-m-d H:i`, the date the rule gave it), `start_local`, `end_local`, `start_utc`, `end_utc`, `all_day`, `status` (`on|cancelled`), `overrides` (JSON: `start`, `end`, `place`, `address`; Stage 2 adds `capacity`), `updated_utc`. Unique on (`event_id`, `slot`); indexes on `start_utc`, `end_utc`. A row is *hand-edited* when it has overrides or is cancelled.
- `SyncPlan::make( array $rows, array $wanted, array $guest_ids ): SyncPlan` with public arrays `keep`, `move` (id => new slot), `add`, `remove`, `conflicts`. Match by slot first, then by same calendar day.
- `Sync::event( int $event_id ): SyncPlan`, under `Mutex` key `event-<id>`; `Sync::top_up(): void` (daily hook `ashbev_top_up`); `Sync::rezone(): void` (site time zone changed).
- `Store::find( array $args ): array` of row objects, soonest first. Args: `from`, `to` (UTC), `category`, `search`, `event_id`, `past`, `limit`, `offset`. Published, unprotected events only unless `any_status`. `Store::count( $args )`, `Store::get( int $id )`, `Store::edit_date( int $id, array $overrides )`, `Store::set_status( int $id, string $status )`, `Store::delete_event( int $event_id )`.
- Filter `ashbev_dates_with_guests( int[] $ids, int $event_id )`, empty until Stage 2. Dates with guests that a rule would drop land in `conflicts` and stay.

- [ ] **Step 1:** Write `sync-plan-test.php`: same slot is kept; a 7 pm to 8 pm change moves every row and keeps its ID; weekly Tuesday to Wednesday removes and adds; a hand-edited row survives a rule that drops it; a guest row goes to `conflicts`, never `remove`; running the same plan twice gives only `keep`.
- [ ] **Step 2:** Run `php tests/unit/sync-plan-test.php`. Expected: FAIL, class not found.
- [ ] **Step 3:** Implement `SyncPlan`. Run again. Expected: PASS.
- [ ] **Step 4:** Write `tests/integration/dates.php`:
  - Weekly, never ending: 104 or 105 rows, none past 24 months; `top_up()` twice adds none; with the clock a week later it adds one.
  - Past rows are untouched by any edit, and a one-off event moved to a new day still has one row with the same ID.
  - Toronto, 7 pm weekly over 14 March 2027: `start_utc` is `00:00` before and `23:00` after. Changing the site to Vancouver leaves `start_local` at 7 pm and updates `start_utc` (Review Focus 1).
  - A 10 pm–2 am event is still in `find()` at 1 am (Review Focus 2).
  - Two `Sync::event()` calls at once, from two processes: no duplicate rows (Review Focus 4).
  - Binning an event hides its dates; restoring brings them back; deleting it for good deletes them.
- [ ] **Step 5:** Push and watch it fail on GitHub, implement `Store`, `Sync` and the table, push again. Expected: `wordpress` job passes.
- [ ] **Step 6:** Commit `feat: event dates`.

### Task 4: Events, the form and the list

**Files:** Create `src/Event/*.php`, `src/Admin/EventForm.php`, `src/Admin/EventList.php`, `assets/js/event-form.js`, `assets/css/admin.css`. Tests: `tests/unit/fields-test.php`, `tests/integration/events.php`, `tests/browser/event-form.cjs`.

**Interfaces — Consumes:** `Sync`, `Store`, `Rule`. **Produces:**
- Post type `ashbev_event`, taxonomy `ashbev_category`, capability type `ashbev_event`/`ashbev_events`, role `ashbev_manager` ("Events manager"), and the capability `edit_ashbev_events` that every Events screen checks.
- `Fields::get( int $event_id ): array` and `Fields::save( int $event_id, array $raw ): array|\WP_Error`. Keys: `name`, `start`, `end`, `all_day`, `rule`, `online`, `place`, `address`, `online_url`, `photo`, `description`, `category`, `join` (`none|link`), `join_url`, `join_label`. Saving runs `Sync::event()`.

- [ ] **Step 1:** Write `fields-test.php`: no name → "Give your event a name."; end before start → "The end is before the start."; end left blank → one hour after the start; all-day drops times; `javascript:` links are refused; unknown keys are dropped.
- [ ] **Step 2:** Run it. Expected: FAIL. Implement `Fields`. Run again. Expected: PASS.
- [ ] **Step 3:** Write `tests/integration/events.php`: an Events manager can create, publish and edit anyone's event and upload a photo, but not edit a page or open Settings; reaches wp-admin with WooCommerce active (filter `woocommerce_prevent_admin_access`); a subscriber gets nothing; WordPress's normal "Edit" link opens our form; `online_url` isn't in the REST response; with post type `tribe_events` registered the address is `/ashbi-event/` (Review Focus 5); Duplicate makes a draft; Cancel keeps the row and marks it cancelled.
- [ ] **Step 4:** Implement. The form is one page: Name, When (with All day), Repeats, Where (with Online), Photo, Description, Category, How people join, then Publish / Save draft. With JavaScript, choices that don't apply are hidden; without it, all show. Editing a repeating event's date opens "Just this date" (time and place only) or "All upcoming dates". The list opens on upcoming dates with Edit, Duplicate, Cancel or Restore, plus tabs for Past and Drafts.
- [ ] **Step 5:** Write `tests/browser/event-form.cjs` at 390×844: no sideways scrolling; add a weekly event from start to published; from the list, change one date's time in **four taps or fewer, not counting typing**; the other dates keep their time; a refused save keeps everything typed; axe finds no errors; the form saves with JavaScript off.
- [ ] **Step 6:** Push. Expected: `wordpress` and `browser` pass. Commit `feat: event form and list`.

### Task 5: Showing events

**Files:** Create `src/Display/Details.php`, `Listing.php`, `Month.php`, `Blocks.php`, `blocks/events/block.json`, `assets/js/blocks.js`, `assets/css/style.css`. Tests: `tests/unit/details-test.php`, `tests/integration/listing.php`, `tests/browser/looks.cjs`.

**Interfaces — Consumes:** `Store`, `Fields`, kit `looks.php`. **Produces:**
- `Details::for_date( object $row ): array<string,string>`, raw text with keys `name`, `when`, `date`, `time`, `place`, `price`, `spots`, `photo`, `summary`, `link`, `join`. A date's own time and place win over the event's.
- `Details::push( object $row ): void`, `Details::pop(): void`, `Details::current(): ?object` — the date being drawn.
- `Listing::render( array $atts ): string`, for shortcode `[ashbi_events]` and block `ashbev/events`. Attributes: kit's shared names plus `layout` (`list|cards|month`), `category`, `search`, `past`, `filters` (`show|hide`), `limit` (default 12).
- Page settings in the address: `ashbev_month`, `ashbev_cat`, `ashbev_q`, `ashbev_page`, ending `-2`, `-3` for a second or third list on the page.

- [ ] **Step 1:** Write `details-test.php` for `when`: same day "Fri, Jan 8, 7:00 pm – 10:00 pm"; overnight names one day; several days "Jan 8 – 10"; all day has no time; uses the site's date and time formats.
- [ ] **Step 2:** Run. Expected: FAIL. Implement `Details`. Run. Expected: PASS.
- [ ] **Step 3:** Write `tests/integration/listing.php`: soonest first; drafts, private and password-protected events never show; cancelled ones are marked; category, search and paging work from the address alone; two lists on a page don't share settings; the month view follows "Week starts on", puts an overnight event on its start day, and stops at 12 months back and 24 ahead with `rel="nofollow"` links; an empty list says "No upcoming events yet."; a name of `<b>"Tom's" {link}</b>` prints as text.
- [ ] **Step 4:** Implement. Filters and months are ordinary links and a GET form. Reuse Portfolio Grid's look wrapper. The month is a grid of day lists that becomes one list, empty days hidden, under 600px of its own width.
- [ ] **Step 5:** Write `tests/browser/looks.cjs` from Portfolio Grid's: seven looks × three layouts × light, dark and auto; axe contrast; focus visible; month at 390px has no sideways scroll; filters work with JavaScript off.
- [ ] **Step 6:** Push. Expected: pass. Commit `feat: event lists and calendar`.

### Task 6: Any design

**Files:** Create `src/Display/Design.php`, `blocks/design/block.json`, `blocks/detail/block.json`; modify `Blocks.php`, `assets/js/blocks.js`. Tests: `tests/unit/pattern-test.php`, `tests/integration/design.php`, `tests/browser/design-editor.cjs`.

**Interfaces — Consumes:** `Details`, `Store::find`. **Produces:**
- `Design::fill( string $html, array $details ): string` — one `strtr` pass (URL details through `esc_url`, the rest `esc_html`), **then** `wp_kses_post` over the result, so a detail can't smuggle in a link or script.
- Shortcodes `[ashbi_events_design category limit past]…[/ashbi_events_design]` and `[ashbi_event id show]`. `id` is an event; with no `id`, the date being drawn, else the event whose page it is.
- Block `ashbev/design` (holds any blocks, drawn once per date, giving them `ashbev/dateId`, `postId` and `postType`); block `ashbev/detail` (`show`, `as` = `text|heading|image|button`, `level` 2–4); binding source `ashbev/detail` with argument `show`. Three patterns: simple row, photo card, big poster.

- [ ] **Step 1:** Write `pattern-test.php`:

```php
same( '<h3>Tom &amp; Jo</h3>', fill( '<h3>{name}</h3>', array( 'name' => 'Tom & Jo' ) ) );
same( '<p>{link}</p>', fill( '<p>{name}</p>', array( 'name' => '{link}', 'link' => 'https://x.test' ) ) );
lacks( 'javascript:', fill( '<a href="{name}">x</a>', array( 'name' => 'javascript:alert(1)' ) ) );
lacks( 'onclick', fill( '<p title={name}>x</p>', array( 'name' => 'a onclick=alert(1)' ) ) );
lacks( '<script', fill( '<script>1</script>{name}', array( 'name' => 'x' ) ) );
same( '<p>{nope}</p>', fill( '<p>{nope}</p>', array( 'name' => 'x' ) ) );
```

- [ ] **Step 2:** Run. Expected: FAIL. Implement `fill()`, loading WordPress's own `kses.php` in the test. Run. Expected: PASS.
- [ ] **Step 3:** Write `tests/integration/design.php`: a design of heading, image and button draws three dates with three different names; a paragraph bound to `ashbev/detail` shows `when`; a core Post Title inside shows the event's name; a plain `[ashbi_events]` above a `[ashbi_events_design]` leaves both working; no stray `<p>` or `<br>` from WordPress; the current date is restored after a design ends; an event with no photo prints no broken image; a design inside a design draws nothing.
- [ ] **Step 4:** Implement. Push. Expected: `wordpress` passes on 6.6 and current.
- [ ] **Step 5:** Write `tests/browser/design-editor.cjs`: add the block, pick "photo card", change a detail from the list, publish, see three real events; reopen with no "invalid block" warning.
- [ ] **Step 6:** Push. Expected: pass. Commit `feat: your own event designs`.

### Task 7: Event pages and calendar files

**Files:** Create `src/Display/EventPage.php`, `src/Calendar/IcsWriter.php`, `src/Calendar/Feed.php`. Tests: `tests/unit/ics-test.php`, `tests/integration/event-page.php`.

**Interfaces — Produces:** `IcsWriter::calendar( array $items ): string`; `Feed::date_url( int $date_id ): string`, `Feed::feed_url(): string` (`?ashbev_ics=<id>` and `?ashbev_ics=feed`).

- [ ] **Step 1:** Write `ics-test.php`: CRLF endings; lines of 75 bytes or fewer without splitting an emoji; `,` `;` `\` and new lines escaped; timed events in UTC ending `Z`; an all-day event's end is the next day; cancelled is `STATUS:CANCELLED`; the UID uses the date's ID, so a moved date keeps it.
- [ ] **Step 2:** Run. Expected: FAIL. Implement. Run. Expected: PASS.
- [ ] **Step 3:** Write `tests/integration/event-page.php`: the theme's page shows photo, when, place, Directions, join button, upcoming dates and Add to calendar once, around the description; `?ashbev_date=` for another event's date is ignored; search-engine data is valid JSON with one entry per upcoming date (at most 10) and the right status; a name containing `</script>` can't end it; the feed has published events from 30 days back; a draft's calendar file is 404.
- [ ] **Step 4:** Implement. Push. Expected: pass. Commit `feat: event pages and calendar files`.

### Task 8: Import

**Files:** Create `src/Import/*.php`, `src/Admin/ImportPage.php`. Tests: `tests/unit/import-test.php`, `tests/integration/import.php`, `tests/fixtures/{google,apple,outlook}.ics`, `tests/fixtures/events.csv`.

**Interfaces — Consumes:** `Fields::save`. **Produces:** each reader's `read( … ): array{items: array, warnings: string[]}`, items being `Fields` arrays plus `key` (`ics:<uid>`, `csv:<hash of name and start>`, `tec:<id>`), saved as meta `ashbev_import_key`. `Importer::run( array $items, int $offset ): array{added:int,skipped:int,next:?int}`, 25 at a time.

- [ ] **Step 1:** Write `import-test.php`: Google, Apple and Outlook fixtures give the right local times, including an Outlook time zone name; weekly, monthly, yearly and daily repeats become rules; left-out dates become `except`; a repeat we can't copy brings in its first date with the warning "We couldn't copy how this repeats. Check it after importing."; a spreadsheet with mixed column order and Excel's hidden first bytes works; a missing `name` or `start` column says which.
- [ ] **Step 2:** Run. Expected: FAIL. Implement the readers. Run. Expected: PASS.
- [ ] **Step 3:** Write `tests/integration/import.php`: nothing is saved before Import is pressed; everything arrives as drafts; **importing twice adds nothing**, even with the first copies in the bin; over 2 MB or 500 events is refused with what to do; The Events Calendar's events (made directly as `tribe_events` posts with `_EventStartDate`, `_EventEndDate`, `_EventAllDay`, `_EventVenueID`, `_EventURL`) come across with venue, photo, category and address name, with that plugin off.
- [ ] **Step 4:** Implement. Push. Expected: pass. Commit `feat: import`.

### Task 9: Studio and the one-click page

**Files:** Create `src/Admin/Studio.php`, `src/Admin/QuickStart.php`. Tests: `tests/integration/quick-start.php`, `tests/browser/quick-start.cjs`.

**Interfaces — Consumes:** `Listing::render`, kit `studio.js`.

- [ ] **Step 1:** Write `quick-start.cjs`: from a fresh install, the Events menu leads to "Add your first event", then "Create Events page"; the finished page shows the event. **Nine clicks or fewer, not counting typing**, standing in for the two-minute goal. Match my site fills in the fields, and nothing is saved until used. And `quick-start.php`: a double click makes one page; the page carries every Studio choice, including corners, shadow and font; an Events manager can't make pages.
- [ ] **Step 2:** Push. Expected: FAIL. Adapt Portfolio Grid's `admin.php` and `quick-start.php`. The page is a draft with a Publish button, titled "Events". Push. Expected: PASS.
- [ ] **Step 3:** Commit `feat: studio and one-click page`.

### Task 10: AI assistants, settings, and getting it ready

**Files:** Create `src/Abilities.php`, `src/Admin/Settings.php`, `uninstall.php`; complete `readme.txt`. Tests: `tests/integration/abilities.php`, `tests/integration/uninstall.php`, `tests/unit/readme-test.php`.

**Interfaces — Produces:** abilities `ashbi-events/list-events`, `ashbi-events/draft-event`, `ashbi-events/cancel-date`; option `ashbev_delete_data`.

- [ ] **Step 1:** Write `abilities.php`: on 6.9 and up all three exist; `draft-event` always saves a draft even if asked to publish; each refuses someone without `edit_ashbev_events`; on 6.6 nothing registers and nothing breaks. And `uninstall.php`: by default everything stays except the daily job; with the box ticked, the table, events, categories, role and options go, on every site of a network.
- [ ] **Step 2:** Push. Expected: FAIL. Implement. Push. Expected: PASS.
- [ ] **Step 3:** Write `readme.txt` for events only, saying plainly that RSVPs and tickets aren't in yet, and that map links open an outside site only when clicked. Plugin Check: zero errors and warnings.
- [ ] **Step 4:** Run everything. Expected: `bash tests/run.sh` and every GitHub job pass. Commit `feat: assistants, settings and readme`.
- [ ] **Step 5:** Dispatch one fresh reviewer on the most capable model over the whole branch, with this plan's Review Focus. Fix Critical and Important findings, each with a test that failed first. Give Cameron a test page and the list of choices made and small issues left. Don't merge or submit.
