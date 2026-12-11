# Ashbi Events, Stage 2 (RSVPs) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** People can sign up for an event, join a waiting list and get emails; owners get a guest list, check-in and safe edits. No tickets yet.

**Architecture:** One guests table holds one row per booking (a group is one booking), tied to a date's permanent ID. Everything that changes a booking, or a date that may have bookings, runs inside the event lock Stage 1 already has (`Sync::locked()`), so no place can go twice. Bookings announce what happened through one action, and a small mail queue listens.

**Tech Stack:** As Stage 1, plus one bundled PHP file for QR codes: kazuhikoarase/qrcode-generator (MIT).

**Spec:** `docs/superpowers/specs/2026-12-10-ashbi-events-design.md` ("Stage 2: RSVPs", and "Once people have booked" under "Repeats")

## Global Constraints

Every Global Constraint in the Stage 1 plan still applies. Also:

- A seat is never given twice. A guest is never dropped or moved without the owner choosing it.
- **Nothing is emailed about an edit without asking.** Booked, waiting, got-a-place and reminder emails send themselves.
- The sign-up form works on cached pages and without JavaScript, so it has no nonce.
- Opening a link (GET) never cancels, books or checks anyone in. Only pressing a button (POST) does.
- Guest screens need `Access::CAP`. Guest details never appear in a public page, feed, REST answer or AI-assistant reply.
- Groups are 1 to 10 people. Reminders go out one day before. Guest details are deleted 12 months after the date unless the owner changes that.
- The plugin isn't released, so tables change without a migration. On a test site: `wp option delete ashbev_version`.

## Review Focus

1. **Many people signing up over one wifi network** (a church hall) must not be blocked as spam. (Task 4)
2. **Email security scanners open every link.** Nobody's booking may be cancelled by one. (Task 5)
3. **An owner reuses last year's one-off event by changing its day.** Last year's guests must not move to it or be emailed. (Task 3)
4. **A weekly event with guests is turned into a one-off.** No date with guests may move without asking. (Task 3)
5. **The site's email breaks halfway through 200 messages.** Nobody is emailed twice, and the owner sees who missed out. (Task 6)

## Calls made in this plan

- **One booking per email per date.** Signing up again sends the first booking's link again, only to that inbox.
- **Sign-ups close** when the date starts; for all-day events, when the first day ends.
- **A new group can take places a waiting group can't use** (2 places left, 4 waiting: a pair gets in).
- **Spam limit:** 100 sign-ups in 10 minutes from one connection.
- **Check-in covers the whole group at once.** Stage 3's tickets add one code per seat.
- **An owner adding someone by hand** can go over capacity, after a warning.
- **The bin counts as deleting:** an event with guests on upcoming dates can't go there until those are cancelled.
- **Taking an event off the site** keeps its guests but stops its reminders.
- **An assistant cancelling a date** is told how many guests there are, and that nobody was emailed.

## Files

| File | Job |
|---|---|
| `src/Guests/Store.php` | The guests table, and the only SQL on it |
| `src/Guests/Places.php` | Capacity, places left, open or closed |
| `src/Guests/Booking.php` | Book, wait, promote, cancel, add, check in |
| `src/Guests/SignUp.php`, `assets/js/sign-up.js` | The visitor's form and what it sends |
| `src/Guests/BookingPage.php` | Each booking's private page |
| `src/Guests/Privacy.php` | Export, erase, delete after 12 months |
| `src/Mail/Queue.php`, `Message.php`, `Reminders.php` | Sending; wording; the day before |
| `src/Qr.php`, `src/Vendor/QRCode.php` | Text to an SVG code; the library |
| `src/Admin/GuestList.php`, `src/Admin/Ask.php` | Guest list; "Email 14 guests about this?" |
| Changed | `Domain/SyncPlan`, `Dates/{Store,Sync}`, `Event/{Fields,Type}`, `Admin/{EventForm,EventList,Menu,Settings}`, `Display/{Details,Listing,EventPage,Blocks}`, `Calendar/Feed`, `Abilities`, `Install`, `Plugin`, `uninstall.php`, `readme.txt`, CSS |

In tests below, `rsvp( $capacity )` makes a published one-off RSVP event two days ahead and returns its date row; `book( $row, $email, $seats = 1 )` calls `Booking::request()` with name "Sam". Both go in `tests/wp.php` in Task 1, and `fresh()` also empties the two new tables.

---

### Task 1: Guests and places

**Files:** Create `src/Guests/{Store,Places,Booking}.php`; modify `src/Install.php`, `src/Event/Fields.php`, `src/Plugin.php`, `tests/wp.php`. Test: `tests/integration/bookings.php`.

**Interfaces — Consumes:** `Sync::locked( int $event_id, callable ): mixed`, `Sync::now()`, `Dates\Store::get()`. **Produces:**
- Table `{prefix}ashbev_guests`: `id`, `date_id`, `event_id`, `name`, `email`, `seats`, `status` (`booked|waiting|held|cancelled`; `held` is for Stage 3), `source` (`form|hand|order`), `order_id` (0), `answer`, `token` (32 hex, unique), `place_utc` (when they got a place, or null), `checked_utc` (null), `reminded_for` (a `start_local`, or ''), `created_utc`. Indexes on (`date_id`, `status`), `event_id`, `email`.
- `Guests\Store::get( int $id ): ?object`, `by_token( string ): ?object`, `for_date( int $date_id, string $search = '' ): array` (booked, then waiting in line), `seats( int[] $date_ids ): array<int,array{booked:int,waiting:int,bookings:int}>` (`booked` includes `held`; `bookings` counts rows not cancelled).
- `Places::capacity( object $row ): ?int` (the date's own, else the event's; null = no limit), `left( object $row ): ?int` (never below 0), `is_open( object $row ): bool` (published RSVP event, date on, not started), `prime( object[] $rows ): void`.
- `Booking::request( int $date_id, array $who, bool $wait = false ): object|\WP_Error`. `$who`: `name`, `email`, `seats`, `answer`. Codes: `name`, `email`, `seats`, `full`, `closed`, `again` (data: the first booking's id), `busy`.
- `Booking::cancel( int $id ): bool`, `fill( int $date_id ): int[]` (who got a place), `add( int $date_id, array $who, bool $over = false ): object|\WP_Error`, `check_in( int $id, bool $in = true ): bool`.
- Action `ashbev_booking( object $guest, string $kind )`, `$kind` in `booked|waiting|place|cancelled`, fired after the lock is released.
- `Fields::get()` gains `capacity` (int, 0 = no limit) and `question`; `join` may be `rsvp`.

- [ ] **Step 1:** Write `bookings.php`:

```php
$row = rsvp( 3 );
$first = book( $row, 'a@x.test', 2 );
same( 'booked', $first->status );
same( 1, Places::left( $row ) );
same( 'full', book( $row, 'b@x.test', 2 )->get_error_code() );
has( 'Only 1 spot left', book( $row, 'b@x.test', 2 )->get_error_message() );
same( 'again', book( $row, 'A@X.test ' )->get_error_code(), 'same email' );
// The line: the first group that fits.
$three = Booking::request( $row->id, array( 'name' => 'Three', 'email' => 'c@x.test', 'seats' => 3 ), true );
$two  = Booking::request( $row->id, array( 'name' => 'Two', 'email' => 'd@x.test', 'seats' => 2 ), true );
same( array( 'waiting', 'waiting' ), array( $three->status, $two->status ) );
same( 'seats', Booking::request( $row->id, array( 'name' => 'Big', 'email' => 'e@x.test', 'seats' => 4 ), true )->get_error_code(), 'can never fit' );
Booking::cancel( $first->id ); // 3 free: just enough for the front of the line.
same( array( 'booked', 'waiting' ), array( Store::get( $three->id )->status, Store::get( $two->id )->status ) );
// Asking to wait when there's room books them.
same( 'booked', Booking::request( rsvp( 5 )->id, array( 'name' => 'Sam', 'email' => 'f@x.test', 'seats' => 1 ), true )->status );
// Closed: started, cancelled, draft, or not an RSVP event. All-day closes when its first day ends.
// The last place, from five processes at once: exactly one gets it. $one is rsvp( 1 ); tally() counts the answers.
$go = array_map( static fn( $i ) => elsewhere( "echo is_wp_error( Ashbi\\Events\\Guests\\Booking::request( {$one->id}, array( 'name' => 'S', 'email' => 'p{$i}@x.test', 'seats' => 1 ) ) ) ? 'no' : 'yes';" ), range( 1, 5 ) );
same( array( 'no' => 4, 'yes' => 1 ), tally( $go ) );
// Capacity 0 means no limit.
```

  Also: hand-adding to a full date is `full`, and with `$over` it's booked; `check_in` twice returns true then false; a cancelled date promotes nobody, and putting it back on does; raising the capacity promotes.
- [ ] **Step 2:** Run `$WPL/t bookings`. Expected: FAIL, class not found.
- [ ] **Step 3:** Implement. `request()`, `cancel()` and `add()` take the event lock, re-read the date inside it, and call `fill()` before letting go. A busy lock becomes `busy`: "Lots of people are signing up right now. Try again in a moment."
- [ ] **Step 4:** Run it again. Expected: PASS, and the five-process test passes ten times running.
- [ ] **Step 5:** Commit `feat: guests and places`.

### Task 2: Setting up RSVPs

**Files:** Modify `src/Admin/EventForm.php`, `src/Event/{Fields,Type}.php`, `src/Dates/Store.php`, `src/Admin/EventList.php`, `assets/js/event-form.js`. Tests: `tests/integration/rsvp-form.php`, `tests/browser/event-form.cjs`.

**Interfaces — Consumes:** Task 1. **Produces:** `Guests\Store::upcoming( int $event_id ): int` (bookings on upcoming dates that are on); `edit_date()` accepts an override `capacity`.

- [ ] **Step 1:** Write the tests: `join=rsvp` saves with `capacity` 40 and `question` "Any allergies?"; capacity "abc" or -1 gives "Type how many people can come, or leave it blank for no limit."; one date's own capacity wins, and survives a later edit to all dates. With a guest on an upcoming date: changing `join` gives "People have already signed up, so this can't change. Cancel the upcoming dates first."; trash and delete fail with the same advice, also through `wp_trash_post()` and `wp_delete_post()`; both work once those dates are cancelled. Lowering the capacity below the number booked saves, and `Places::left()` is 0. Browser: picking RSVP shows the two boxes at 390px; picking another hides them.
- [ ] **Step 2:** Run both. Expected: FAIL.
- [ ] **Step 3:** Implement. "People sign up here (RSVP)" joins the choices. Deleting is stopped with `pre_trash_post` and `pre_delete_post`; events deleted for good take their guests with them. Saving a capacity, and cancelling or restoring a date, happen inside the event lock and then call `fill()`.
- [ ] **Step 4:** Run both. Expected: PASS.
- [ ] **Step 5:** Commit `feat: setting up RSVPs`.

### Task 3: Editing dates that have guests

**Files:** Modify `src/Domain/SyncPlan.php`, `src/Dates/Sync.php`, `src/Event/Fields.php`, `src/Admin/EventForm.php`. Tests: `tests/unit/sync-plan-test.php`, `tests/integration/guest-dates.php`, `tests/browser/guest-dates.cjs`.

**Interfaces — Consumes:** the `ashbev_dates_with_guests` filter (Task 1's `Guests\Store` now answers it with dates that are on and have bookings). **Produces:**
- `SyncPlan::make()` rows may carry `pinned` (bool): never moved, removed or asked about.
- `SyncPlan::pair( array $slots, array $adds, string $freq ): array<string,string>`: each old slot to an unused new one in the same week (`daily`, `weekly`), month (`monthly_*`, `list`, `none`) or year; on or after it first, then before it.
- `Sync::plan( int $event_id, array $when ): SyncPlan` (no writing); `Sync::apply( int $event_id, array $choices = array() )`.
- `Fields::save( …, array $choices = array() )`. `$choices`: date id => `move|keep|cancel`. With any unanswered, it saves nothing and returns `WP_Error( 'guests' )` whose data lists `id`, `when`, `guests`, `to` (slot or '').

- [ ] **Step 1:** Write the unit tests:

```php
// Tuesdays become Wednesdays.
same( array( '2027-01-05 19:00' => '2027-01-06 19:00' ), SyncPlan::pair( array( '2027-01-05 19:00' ), array( '2027-01-06 19:00', '2027-01-13 19:00' ), 'weekly' ) );
// Wednesdays become Tuesdays: the only one that week is the day before.
same( array( '2027-01-06 19:00' => '2027-01-05 19:00' ), SyncPlan::pair( array( '2027-01-06 19:00' ), array( '2027-01-05 19:00' ), 'weekly' ) );
// Two dates never share one. Nothing that week means no pair.
same( array( '2027-01-05 19:00' => '2027-01-06 19:00' ), SyncPlan::pair( array( '2027-01-05 19:00', '2027-01-07 19:00' ), array( '2027-01-06 19:00' ), 'weekly' ) );
// A series made into a one-off never moves a date with guests by itself; an only date still moves.
same( array( 1 ), SyncPlan::make( array( r( 1, '2027-01-05 19:00' ), r( 2, '2027-01-12 19:00' ) ), array( '2027-02-01 19:00' ), array( 1 ), true )->conflicts );
same( array( 1 => '2027-02-01 19:00' ), SyncPlan::make( array( r( 1, '2027-01-05 19:00' ) ), array( '2027-02-01 19:00' ), array( 1 ), true )->move );
```

- [ ] **Step 2:** Write `guest-dates.php`. Weekly event, guests on two dates, rule moved to the next weekday: `Fields::save()` returns `guests`, and neither the meta nor any row has changed. Then with choices: *move* keeps the row's ID and its guests, takes the new slot and loses any hand-set time; *keep* stays, and a later unrelated save doesn't ask again; *cancel* is cancelled with its guests still listed. Same-day time changes don't ask. A last year's one-off with guests, given a new day, gets a **new** date and leaves the old guests where they were. A guest who books between the question and the answer makes it ask again. The daily top-up with an unanswered conflict leaves the date alone.
- [ ] **Step 3:** Run both. Expected: FAIL.
- [ ] **Step 4:** Implement. The form reopens with everything typed, and a panel at the top: "People have signed up for dates this changes", one line and three choices per date. "Move guests to Wed, Jan 6" is picked when there's a pair, otherwise "Keep the old date". `pinned` lives in the row's overrides.
- [ ] **Step 5:** Run both and `guest-dates.cjs` (answer the panel at 390px, by keyboard). Expected: PASS.
- [ ] **Step 6:** Commit `feat: safe edits to dates with guests`.

### Task 4: Signing up

**Files:** Create `src/Guests/SignUp.php`, `assets/js/sign-up.js`; modify `src/Display/{EventPage,Listing,Details,Blocks}.php`, `src/Calendar/Feed.php`, CSS. Tests: `tests/integration/sign-up.php`, `tests/browser/sign-up.cjs`.

**Interfaces — Consumes:** Task 1. **Produces:** `SignUp::form( object $row, array $typed = array(), ?\WP_Error $wrong = null ): string` (ends in an element with id `ashbev-rsvp`); `SignUp::answer( array $post, string $ip ): array{redirect?:string,html?:string}` for POSTs to `home_url( '/?ashbev_rsvp=1' )`; `BookingPage::url( object $guest ): string` (`home_url( '/?ashbev_booking=TOKEN' )`, filled in by Task 5). `Details::for_date()['spots']` is now "3 spots left", "Full" or ''; `Details::online_link( array $event ): string` is '' for RSVP events, and every public output uses it.

- [ ] **Step 1:** Write the tests:
  - The form has name, email, how many (up to 10, the capacity, or places left), the question if there is one, and a privacy-policy link if the site has one. Full shows "This date is full. Join the waiting list?". Closed, over and cancelled show no form.
  - A good POST redirects (303) to the private page. A bad one returns the form with what they typed, and each message tied to its box with `aria-describedby`.
  - Full although the page showed places: "Someone just took the last spot. Join the waiting list?"
  - Hidden field filled in, or sent under 3 seconds after the page opened (JavaScript reports it; blank is allowed): "That didn't go through. Please try again.", and nothing is saved.
  - **100 sign-ups from one address all book; the 101st gets "Lots of sign-ups came from your connection. Wait 10 minutes, then try again."** The address is kept only as a hash, for 10 minutes.
  - `again` shows "That email is already signed up. We've sent its link again.", with no link on the page.
  - A name of `<b>"x"</b>` or an email with a line break never reaches HTML or an email header.
  - With `online_url` `https://secret.test/x` on an RSVP event, `secret.test` is absent from the event page, its search-engine data, lists, designs, the feed and the AI-assistant list.
  - A list of 50 RSVP dates adds at most 2 queries.
- [ ] **Step 2:** Run both. Expected: FAIL.
- [ ] **Step 3:** Implement. The list's button reads "Sign up", or the owner's own words, and leads to `…#ashbev-rsvp`. "Spots left" joins the block and pattern pickers.
- [ ] **Step 4:** Run both. The browser test signs up with JavaScript off, from a copy of the page saved while signed out an hour earlier, at 390px; axe passes on all seven looks, light and dark. Expected: PASS.
- [ ] **Step 5:** Commit `feat: signing up`.

### Task 5: The private booking page

**Files:** Create `src/Guests/BookingPage.php`, `src/Qr.php`, `src/Vendor/QRCode.php`; modify `LICENSE` notes, CSS, `.github/workflows/ci.yml` (add `jsqr`). Tests: `tests/unit/qr-test.php`, `tests/integration/booking-page.php`, `tests/browser/booking-page.cjs`.

**Interfaces — Produces:** `Qr::svg( string $text ): string`; `BookingPage::html( object $guest ): string`.

- [ ] **Step 1:** Write the tests. The page shows event, when, where, the online link (booked only), how many, "You're in" or "You're on the waiting list", the QR code (booked only), Add to calendar and "Cancel my booking". **GET with any extra parameter changes nothing**; POST cancels, after a "Yes, cancel" step, and fills the place. It sends `noindex`, `no-store` and `Referrer-Policy: no-referrer`, and names no other guest. A wrong or erased token is a 404: "We couldn't find that booking." Signed-in staff also see **Check in**, which needs a nonce and `Access::CAP`; a second try says "Already checked in at 7:04 pm"; another day's booking warns "This is for Fri, Jan 8, not today". A subscriber sees no button, and a forged POST is refused. Browser: `jsqr` reads the code off a 390px screenshot and gets exactly the page's address.
- [ ] **Step 2:** Run all three. Expected: FAIL.
- [ ] **Step 3:** Implement. Add the library's one file, put it under `Ashbi\Events\Vendor`, keep its licence header, and remove the parts that draw images and HTML.
- [ ] **Step 4:** Run all three. Expected: PASS.
- [ ] **Step 5:** Commit `feat: booking page and QR code`.

### Task 6: Emails

**Files:** Create `src/Mail/{Queue,Message,Reminders}.php`; modify `src/Admin/Settings.php`, `src/Calendar/Feed.php` (`item()` becomes public), `src/Install.php`. Test: `tests/integration/mail.php`.

**Interfaces — Consumes:** `ashbev_booking`. **Produces:**
- Table `{prefix}ashbev_mail`: `id`, `guest_id`, `kind`, `state` (`queued|sending|sent|failed`), `changed_utc`.
- `Queue::add( int[] $guest_ids, string $kind ): void`, `Queue::run( int $most = 20, int $guest_id = 0 ): int`, `Queue::failed( int[] $guest_ids ): array<int,int>` (guest => mail id), `Queue::again( int $mail_id ): bool`. Hook `ashbev_mail`, one minute apart while any are queued.
- `Message::make( object $guest, string $kind ): ?array{to,subject,html,ics}`; null when no longer true (a reminder for a cancelled booking). Kinds: `booked|waiting|place|reminder|changed|off`. Option `ashbev_emails`.
- `Reminders::run()`, hourly on `ashbev_remind`; option `ashbev_remind` (`yes` by default).

- [ ] **Step 1:** Write the tests, catching mail with `pre_wp_mail`:
  - Booking sends one email in the same visit. It has the event, when, where, private link and `event.ics`. Waiting has no file. A date that's off sends `STATUS:CANCELLED` with the same UID as the feed.
  - 45 queued: three runs of 20, 20 and 5. **Sending fails on the 10th: 44 sent, 1 failed, nobody twice. A run that dies mid-send leaves that one as failed after 10 minutes, not sent again by itself.** Two runs at once, from two processes: still nobody twice.
  - Reminders: sent once for a date 23 hours away; not at 25 hours; not to someone who booked within the last day; again if the date moves to another day; none for waiting, cancelled, draft events, or with the setting off.
  - Own wording: `{name}`, `{event}`, `{when}`, `{place}`, `{people}`, `{link}` and `{site}` fill in; HTML in it is escaped; the details and button are always there; blank means ours. A name with a line break can't add a header.
  - Settings: six kinds, each with subject and message; "Replies go to"; reminders on or off. Only `manage_options` can save.
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3:** Implement. Claim each row with one `UPDATE … WHERE state='queued'`. Single-guest emails run straight after the lock is released; bulk ones wait for cron. The calendar file is a temporary file, because mail plugins accept those; if it can't be written, send without it. Emails are simple HTML in the site's accent colour.
- [ ] **Step 4:** Run it. Expected: PASS.
- [ ] **Step 5:** Commit `feat: emails`.

### Task 7: "Email guests about this?"

**Files:** Create `src/Admin/Ask.php`; modify `src/Admin/{EventForm,EventList}.php`, `src/Abilities.php`. Test: `tests/integration/ask.php`.

**Interfaces — Consumes:** `Queue::add()`. **Produces:** `Ask::watch( int $event_id, callable $work ): mixed` (compares dates with guests before and after), `Ask::panel(): string`, admin_post `ashbev_ask`.

- [ ] **Step 1:** Write the tests: changing the time, day, place, address or online link of a date with guests, or cancelling or restoring it, asks "Email 14 guests about this?" with Send and Don't send, counting people waiting too. Changing the description or photo doesn't ask. Nothing is queued until Send; Don't send queues nothing; pressing Send twice queues once. Cancelling sends `off`, the rest `changed`. Two edits before answering ask once, about both. A date cancelled then restored before Send gets `changed`. The question lasts a day, for that person only. The assistant's cancel returns `guests: 14` and `emailed: false`.
- [ ] **Step 2:** Run it. Expected: FAIL. **Step 3:** Implement. **Step 4:** Run it. Expected: PASS.
- [ ] **Step 5:** Commit `feat: ask before emailing guests`.

### Task 8: The guest list

**Files:** Create `src/Admin/GuestList.php`; modify `src/Admin/{Menu,EventList}.php`, CSS. Tests: `tests/integration/guest-list.php`, `tests/browser/guest-list.cjs`.

**Interfaces — Consumes:** Tasks 1, 6. **Produces:** page `ashbev-guests` (`&date=ID`; without it, upcoming dates with their numbers); `GuestList::act( string $does, int $id ): int|\WP_Error` (`remove|in|out|again`); `GuestList::csv( int $date_id ): string`.

- [ ] **Step 1:** Write the tests: "23 of 40 people, 2 waiting, 5 checked in"; search by name or email; add by hand, with "This date is full. Add them anyway?"; remove asks first, then fills the place; check in and undo; a failed email shows "Email didn't send" and Resend. The download has a header row with the owner's question, opens in Excel with accents intact, and a name of `=HYPERLINK(…)` starts with an apostrophe. Every action needs a nonce and `Access::CAP`; an Events manager can do it all, a subscriber nothing. Event rows link to "Guests (14)". Browser at 390px: find a guest, check them in, undo, using the keyboard; axe passes.
- [ ] **Step 2:** Run both. Expected: FAIL. **Step 3:** Implement. **Step 4:** Run both. Expected: PASS.
- [ ] **Step 5:** Commit `feat: guest list and check-in`.

### Task 9: Privacy, clean-up and words

**Files:** Create `src/Guests/Privacy.php`; modify `src/Install.php`, `uninstall.php`, `src/Admin/Settings.php`, `readme.txt`. Tests: `tests/integration/{privacy,uninstall}.php`, `tests/unit/readme-test.php`.

- [ ] **Step 1:** Write the tests. WordPress's export gives every booking for an email; erase removes them, frees their places and fills them. Guests are deleted 12 months after the date ends, with their mail rows, in batches daily; the setting offers 1, 3, 6, 12 and 24 months, or "Keep them". Suggested privacy-policy wording is registered, and mentions the 10-minute connection check. Switching off clears `ashbev_mail` and `ashbev_remind`; "Delete data" drops both new tables and every option; leaving it unticked keeps them. A site deleted from a network loses them. The readme describes RSVPs, promises nothing from Stage 3 and credits the QR library.
- [ ] **Step 2:** Run them. Expected: FAIL. **Step 3:** Implement. **Step 4:** Run the whole suite, unit, integration and browser. Expected: PASS.
- [ ] **Step 5:** Commit `feat: guest privacy`.

## Finishing

Fresh reviewer over the whole branch with the Review Focus above; fix Critical and Important findings test-first; draft PR; CI green; screenshots and a list of choices for Cameron. No merge, tag or WordPress.org upload without their OK.
