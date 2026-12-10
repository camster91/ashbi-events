# Ashbi Events: design

Status: waiting for Cameron's approval. Working name "Ashbi Events", slug `ashbi-events`, prefix `ashbev`.
Decisions marked **(Cameron)** are his. Everything else is a proposal.

## Why

AI can now build a website's design and structure. The people who own that site still need to change what's on it, by hand, without chatting to a bot. Events change more often than almost anything else on a small site, and the leading plugin charges for basics such as repeating events. Ashbi Events is fully free and replaces it **(Cameron: free, replaces paid plugins, easy tools for AI-built sites)**.

For: cafés, churches, gyms, clubs, venues and community groups, and whoever built their site.

## Goals

1. A first-time owner goes from installing to a published event on an Events page in **two minutes**.
2. Changing an event's time takes **30 seconds on a phone**.
3. One plugin that shows events, takes RSVPs and sells tickets **(Cameron)**. WooCommerce is optional **(Cameron)**: without it, everything but tickets works.
4. The events fit a page AI designed, whichever tool designed it.
5. Every feature is free, with no upsells or tracking, and no calls to outside services.

## Non-goals for version 1

Seat maps, taking payment without WooCommerce, automatic refunds, text messages, video-call integrations, events sent in by the public, live two-way calendar sync, a waiting list for paid tickets, visitor time zones, and links to Ashbi Subscriptions.

## Anti-goals (failure even if it "works")

- **A seat sold twice.** Two people must never get the last place.
- **A guest lost.** Editing an event never silently drops someone who booked.
- **Money moved by us.** Only the owner refunds, in WooCommerce.
- **An owner breaking the design.** Adding an event never needs layout decisions.

## Approaches

1. **One plugin, WooCommerce optional (picked by Cameron).** One install and one WordPress.org review. The plugin is bigger.
2. Two plugins, Events and Tickets. Smaller each, but two installs and two reviews.
3. WooCommerce required. Less code, but a church calendar would need a store.

## How it's built: three stages, one submission

Each stage gets its own plan, works on its own and is reviewed before the next. WordPress.org gets the plugin once, with all three in.

1. **Events:** editing, repeats, displays, custom designs, calendar files, import.
2. **RSVPs:** sign-ups, guest list, emails, check-in, privacy.
3. **Tickets:** WooCommerce.

Requires WordPress 6.6 and PHP 8.2, like the rest of the family. The WooCommerce minimum matches Ashbi Subscriptions.

---

## Stage 1: Events

### Editing

An event has: name, when, repeats, where, photo, description, category, and **How people join** (Nothing / Link to another site / RSVP / Sell tickets). The last two appear as their stages land. The screen is one plain form, not the block editor, and works at phone width.

- **When:** start, end, or all day. Times use the site's time zone.
- **Where:** a place and address, or "Online" with a link. Addresses get a "Directions" link; nothing from a map service loads on the page. If people book, only they see the online link.
- **The list** opens on upcoming dates, soonest first. Each has Edit, Duplicate and Cancel.
- **"Events manager" role:** can add events and see guests, and nothing else. Editors and administrators can too.

### Repeats

- **Rules:** daily; every N weeks on chosen days; monthly by date ("the 15th") or by weekday ("second Tuesday"); yearly; or a hand-picked list of dates. They end on a date, after N times, or never. A month without that day is skipped.
- A 7 pm event stays at 7 pm when the clocks change.
- Every date is a row in a table, with an ID that never changes. Guests and tickets belong to a date, not to the event. Dates are made 24 months ahead and topped up daily. Past dates are kept.
- **Editing a repeating event** asks: "Just this date" or "All upcoming dates". One date can have its own time, place or capacity, or be cancelled. Those hand-made changes survive a later edit to all dates.
- **If a new rule would remove a date that has guests,** that date stays, and the owner sees a list: "3 dates have guests. Keep or cancel each one." Nothing is emailed until they choose.

### Showing events

One block and one shortcode, `[ashbi_events]`, with a Studio preview:

- **Layouts:** list, cards, month calendar. On phones the month calendar becomes a list by day.
- **Category buttons, search and past events** can be switched on.
- All seven looks and every kit 1.2.0 option, including Match my site.
- Works without JavaScript. Each event has its own page showing all its upcoming dates, with search-engine event data.
- **Quick Start:** one button makes an Events page.

### Fitting any design

Three ways, so any AI tool or theme can draw the card and the plugin keeps it current:

1. **"Events, your design" block.** It repeats whatever ordinary blocks are put inside it, once per date. Headings, text, images and buttons inside connect to event details through WordPress's block bindings.
2. **Shortcode with a pattern,** for page builders and hand-written HTML:
   `[ashbi_events]<article><h3>{name}</h3><p>{when}</p><a href="{link}">Details</a></article>[/ashbi_events]`
3. **Single details,** such as `[ashbi_event id="12" show="when"]`.

Details offered to all three: name, when, date, time, place, price, spots left, photo, summary, link and join link. Every value is escaped for where it's used, and the pattern's HTML is limited to what WordPress allows in posts.

**AI assistants (optional):** on WordPress 6.9 and up, the plugin registers abilities to list events, draft an event and cancel a date, each needing the same permission as doing it by hand. New events are always drafts. Nothing depends on this.

### Calendar files and import

- "Add to calendar" on each date, and one public feed people can subscribe to in Google, Apple or Outlook.
- Import from a calendar file or spreadsheet the owner uploads, and one click from The Events Calendar if its events are on the site. Imports show a preview first, skip what's already imported and arrive as drafts.

---

## Stage 2: RSVPs

- **The form:** name, email, how many people (up to 10), and one optional question the owner writes. No account needed.
- **Capacity** is per date and checked under a lock at the moment of booking. "Spots left" on the page is only a guide, because pages may be cached.
- **Waiting list:** when a date is full, people can join it. When places open, the first group in line that fits gets them automatically and is emailed.
- **Spam:** a hidden field, a minimum fill time and a limit per visitor. No outside service. The form must work on cached pages.
- **Emails:** booked, waiting, got a place, reminder (one day before, can be turned off), date changed, date cancelled. They're sent in small batches through WordPress, so any mail plugin works. Each has a calendar file and a private link to see or cancel the booking. Wording can be edited.
- **Guest list:** search, add by hand, remove, download, and check in. Each booking's private page shows a QR code, made on the site. Scanned by signed-in staff, that page shows a Check in button, and warns if it's already used.
- **Privacy:** works with WordPress's export and erase tools. Guest details are deleted 12 months after the date (adjustable).

## Stage 3: Tickets

Appears only when WooCommerce is on.

- **Ticket types** per event, such as Adult and Child: name, price, and an optional limit. The date's capacity covers all types together. RSVP and tickets don't mix on one event.
- **Buying:** pick a date and how many, then WooCommerce's own cart and checkout (old and new style). WooCommerce handles payment, tax and receipts. Sales close when the date starts.
- **Counting seats:** the plugin counts them, because WooCommerce keeps one stock number per product and can't count each date. A basket holds nothing. An order waiting for payment holds its seats for WooCommerce's own hold time; bank-transfer orders hold them until the owner decides.
- **Tickets** are issued once the order is paid, one QR code per seat, in the order email and on the order page.
- **Refunds:** refunding in WooCommerce cancels those tickets and frees the seats. A refund that doesn't say which tickets asks the owner.
- **Paid too late:** if a payment lands after its seats were released and the date is now full, no ticket is issued and the owner is told to refund or add a seat.
- **Cancelling a date** emails ticket holders and lists the orders to refund. It refunds nothing itself.
- **If WooCommerce is turned off,** sold tickets still check in, and the page says tickets are unavailable.

---

## Errors people will see

Every message says what to do next. Full: "This date is full. Join the waiting list?" Lost the race: "Someone just took the last spot." Email failed: the booking stands, and the guest list marks it with Resend.

## Uninstalling

Keeps everything unless the owner ticks "Delete data", like Ashbi Subscriptions. Orders are never deleted.

## Testing

Test-first, as in the rest of the family. Must be covered: repeat rules across clock changes and leap years; two people booking the last place at once; editing rules on dates with guests; payment, refund and late payment, with old and new order storage and checkout; cached pages; keyboard and contrast checks on every look; phone-width editing; and import run twice.

## Left to the builder

File layout, table columns, class names, the QR library (free licence, bundled), exact wording, and the email design.
