# Ashbi Events: design

Status: approved by Cameron on 2026-12-10. Working name "Ashbi Events", slug `ashbi-events`, prefix `ashbev`.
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
- **"Events manager" role:** can add events and photos, set ticket prices, see guests and check them in. It can't edit pages, change the design or refund. Editors and administrators can do all of it too. The plugin must let this role into wp-admin, because WooCommerce normally turns such users away.

### Repeats

- **Rules:** daily; every N weeks on chosen days; monthly by date ("the 15th") or by weekday ("second Tuesday"); yearly; or a hand-picked list of dates. They end on a date, after N times, or never. A month without that day is skipped.
- A 7 pm event stays at 7 pm when the clocks change.
- Every date is a row in a table, with an ID that never changes. Guests and tickets belong to a date, not to the event. Dates are made 24 months ahead and topped up daily. Past dates are kept.
- **Editing a repeating event** asks: "Just this date" or "All upcoming dates". One date can have its own time, place or capacity, or be cancelled. Those hand-made changes survive a later edit to all dates.
- **If a new rule changes dates that have guests** (say Tuesdays become Wednesdays), the owner sees a list before saving. Each date is paired with the next new date in the same week, month or year, and the choices are **Move guests** (suggested), **Keep the old date** or **Cancel it**. Dates with no guests just follow the rule, unless they were edited by hand.
- **Nothing is emailed without asking.** Saving a change that matters to guests asks "Email 14 guests about this?" with Send and Don't send.
- **Once people have booked,** "How people join" can't change and the event can't be deleted until its upcoming dates are cancelled. Lowering the capacity below the number booked keeps everyone and shows "Full".

### Showing events

One block and one shortcode, `[ashbi_events]`, with a Studio preview:

- **Layouts:** list, cards, month calendar. On phones the month calendar becomes a list by day.
- **Category buttons, search and past events** can be switched on.
- All seven looks and every kit 1.2.0 option, including Match my site.
- Works without JavaScript. Each event has its own page showing all its upcoming dates, with search-engine event data.
- **Quick Start:** one button makes an Events page.

### Fitting any design

Three ways, so any AI tool or theme can draw the card and the plugin keeps it current:

1. **"Events, your design" block.** It repeats whatever blocks are put inside it, once per date. An **Event detail** block inside it shows any one detail as text, a heading, a photo or a button, picked from a list, so it works on every WordPress version we support. WordPress's block bindings work too, for AI tools that use them. It comes with a few ready-made designs to start from.
2. **Shortcode with a pattern,** for page builders and hand-written HTML:
   `[ashbi_events_design]<article><h3>{name}</h3><p>{when}</p><a href="{link}">Details</a></article>[/ashbi_events_design]`
3. **Single details,** such as `[ashbi_event id="12" show="when"]`.

Details offered to all three: name, when, date, time, place, price, spots left, photo, summary, link and join link. Every value is escaped for where it's used, and the pattern's HTML is limited to what WordPress allows in posts.

**AI assistants (optional):** on WordPress 6.9 and up, the plugin registers abilities to list events, draft an event and cancel a date, each needing the same permission as doing it by hand. New events are always drafts, and cancelling never emails anyone by itself. An outside assistant also needs WordPress's own connector plugin. Nothing depends on this.

### Calendar files and import

- "Add to calendar" on each date, and one public feed people can subscribe to in Google, Apple or Outlook.
- Import from a calendar file or spreadsheet the owner uploads, and one click from The Events Calendar if its events are on the site. Imports show a preview first, skip what's already imported and arrive as drafts.

---

## Stage 2: RSVPs

- **The form:** name, email, how many people (up to 10), and one optional question the owner writes. No account needed.
- **Capacity** is per date and checked under a lock at the moment of booking. "Spots left" on the page is only a guide, because pages may be cached.
- **Waiting list:** when a date is full, people can join it. When places open, the first group in line that fits gets them automatically and is emailed.
- **Spam:** a hidden field, a minimum fill time (when JavaScript is on) and a limit per visitor. No outside service. The form must work on cached pages and without JavaScript.
- **Emails:** booked, waiting, got a place, reminder (one day before, can be turned off), date changed, date cancelled. They're sent in small batches through WordPress, so any mail plugin works. Each has a calendar file and a private link to see or cancel the booking. Wording can be edited.
- **Guest list:** search, add by hand, remove, download, and check in. Each booking's private page shows a QR code, made on the site. Scanned by signed-in staff, that page shows a Check in button, and warns if it's already used. Emails link to the page instead of holding the code, because Gmail blocks some images.
- **Privacy:** works with WordPress's export and erase tools. Guest details are deleted 12 months after the date (adjustable).

## Stage 3: Tickets

Appears only when WooCommerce is on.

- **Ticket types** per event, such as Adult and Child: name, price, and an optional limit. The date's capacity covers all types together. RSVP and tickets don't mix on one event.
- **Ticket buyers are guests too:** same guest list, emails, private page and privacy rules as RSVPs, with one name per order. Stage 2's guest table must be ready for both.
- **Buying:** pick a date and how many, then WooCommerce's own cart and checkout (old and new style). WooCommerce handles payment, tax and receipts. Sales close when the date starts.
- **Counting seats:** the plugin counts them, because WooCommerce keeps one stock number per product and can't count each date. A basket holds nothing. An order waiting for payment holds its seats for WooCommerce's hold time, or 60 minutes if that's blank (the plugin frees them itself); bank-transfer orders hold them until the owner decides.
- **Tickets** are issued once the order is paid, one QR code per seat, linked from the order email and shown on the order page. Cash-on-delivery orders get tickets marked "Pay at the door".
- **Refunds:** refunding in WooCommerce cancels those tickets and frees the seats. A refund that doesn't say which tickets asks the owner.
- **Paid too late:** if a payment lands after its seats were released and the date is now full, no ticket is issued and the owner is told to refund or add a seat.
- **Cancelling a date** emails ticket holders and lists the orders to refund. It refunds nothing itself.
- **If WooCommerce is turned off,** sold tickets still check in, and the page says tickets are unavailable.

---

## Errors people will see

Every message says what to do next. Full: "This date is full. Join the waiting list?" Lost the race: "Someone just took the last spot." Email failed: the booking stands, and the guest list marks it with Resend.

## Uninstalling

Keeps everything unless the owner ticks "Delete data", like Ashbi Subscriptions. Orders are never deleted. Ticket products are kept but made private (back on sale if the plugin is installed again with its events kept).

## Testing

Test-first, as in the rest of the family. Must be covered: repeat rules across clock changes and leap years; two people booking the last place at once; editing rules on dates with guests; payment, refund and late payment, with old and new order storage and checkout; cached pages; keyboard and contrast checks on every look; phone-width editing; and import run twice.

## Left to the builder

File layout, table columns, class names, the QR library (free licence, bundled), exact wording, and the email design.
