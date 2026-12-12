# Ashbi Events, Stage 3 (Tickets) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** When WooCommerce is on, an owner can sell tickets for an event's dates through WooCommerce's own cart and checkout; buyers become guests with one QR code per seat. Without WooCommerce, everything else works as before.

**Architecture:** Each ticket type is a hidden WooCommerce product; each cart line carries the date's permanent ID. The plugin counts seats, not WooCommerce: placing an order writes a `held` guest row (one per order per date) and a `held` ticket row per seat, inside `Sync::locked()`. A hold lapses by itself at `until_utc`; payment makes it a booking with valid tickets. A thin WooCommerce layer turns orders into plain arrays for `Tickets\Seats`, which never calls WooCommerce, so check-in works with WooCommerce off.

**Tech Stack:** As Stages 1 and 2, plus WooCommerce 9.0+ (optional). Tests pay with the cheque, bacs and cod gateways and `WC_Order::payment_complete()`; never live payment.

**Spec:** `docs/superpowers/specs/2026-12-10-ashbi-events-design.md` ("Stage 3: Tickets", Anti-goals, "Errors people will see", "Uninstalling", "Testing")

## Global Constraints

Every Global Constraint in the Stage 1 and Stage 2 plans still applies. Also:

- **WooCommerce is optional.** Nothing about tickets shows or runs unless `Shop::ready()`; the plugin never declares `Requires Plugins`. Ticket pages and check-in need only our own tables.
- **A seat is never sold twice.** Every hold, issue, release and refund of seats runs inside `Sync::locked()` for that event, and re-reads the date inside it.
- **Money moved by us: never.** The plugin never creates a refund, calls a gateway or changes an order's status. It may add order notes.
- **Orders only through WooCommerce's CRUD** (`wc_get_order()`, `WC_Order`, item meta). No SQL on posts, postmeta or the HPOS tables. Declare `custom_order_tables` and `cart_checkout_blocks` compatible.
- **A basket holds nothing.** A placed, unpaid order holds its seats for WooCommerce's "Hold stock (minutes)", or 60 if blank or 0; on-hold orders (bank transfer, cheque) until the owner decides.
- Ticket buyers are guests: same guest list, emails, private page and privacy rules, with one name per order. **Nothing is emailed to guests about an edit without asking** (Stage 2's `Ask`).
- **WooCommerce minimum 9.0** (header `WC requires at least: 9.0`). *Cameron to confirm against Ashbi Subscriptions.*
- Every orders test passes with HPOS and with legacy (posts) order storage.

## Review Focus

1. **Two buyers place orders for the last seat in the same second.** One gets it; the other sees "Someone just took the last spot." before paying. (Task 4)
2. **A customer abandons checkout, then pays from "Pay for this order" two hours later.** Seats freed at 60 minutes are held again if there's room; if not, they're told before paying. (Task 4)
3. **An order goes processing, then completed, or a gateway reports payment twice.** Tickets are issued once. (Task 5)
4. **The owner refunds one ticket of three after one has checked in.** The checked-in one stays valid; an unused one is cancelled and its seat frees. (Task 7)
5. **WooCommerce is switched off mid-season.** Sold tickets still scan and check in; the event page says tickets are unavailable; nothing errors. (Task 9)

## Calls made in this plan

- **One hidden, virtual product per ticket type** (published, catalog visibility hidden); the cart line carries `ashbev_date`.
- **Ticket types live in event meta `_ashbev_tickets`** (`id`, `name`, `price`, `limit`); **a type's limit is per date.**
- **A sold type can't be removed** while it has tickets on upcoming dates; an unsold one's product goes private.
- **The event form owns each product's name and price;** tax class and other settings the owner makes in WooCommerce are kept.
- **Holds start when the order is placed** (pending), never at the block checkout's draft order.
- **A hold lapses by itself** at a new `until_utc`; counts ignore lapsed holds, so no job frees them.
- **Up to 10 tickets per date in one order,** like Stage 2's largest group.
- **Tickets are issued at processing or completed,** before WooCommerce's emails go. Cash on delivery: "Pay at the door" until completed.
- **Paid late with room left:** tickets issued. **Full or cancelled:** no tickets, an order note, a "Needs you" entry, one email to the admin address, and an "Issue tickets anyway" button (over capacity).
- **No "booked" email from us for orders;** WooCommerce's order email carries the link. Reminders, changes and cancellations go as for RSVPs.
- **Ticket holders can't cancel themselves;** on the guest list, Remove becomes a link to the order.
- **A refund with quantities** cancels unused tickets first, newest first; **amount only** asks the owner; fully refunded or cancelled cancels all.
- **Trashing or deleting an order** frees its holds but keeps issued tickets.
- **Hand-adding to a ticket event** makes a free booking with group check-in.
- **Cancelling a date** asks before emailing paid ticket holders, and lists every order on it to refund or cancel.
- **"Delete data" keeps ticket products and orders.** Ticket products go private on every uninstall, with or without "Delete data", so no one buys an undated ticket from an old link (owner's decision, 2026-12-12). Orders are untouched. Installed again with events kept, each still-selling event's products go back on sale; a removed type's stays private.
- **CI installs WooCommerce in the workflow** (version per matrix row), not `.wp-env.json`; locally `wpl plugin install woocommerce --activate`.
- **WooCommerce 9.0 minimum,** for Cameron to confirm against Ashbi Subscriptions.

## Files

| File | Job |
|---|---|
| `src/Tickets/Shop.php` | Is WooCommerce here and new enough; hooking the rest in |
| `src/Tickets/Store.php` | The tickets table, and the only SQL on it |
| `src/Tickets/Types.php`, `Products.php` | Ticket types on the event; their hidden products |
| `src/Tickets/Cart.php`, `assets/js/tickets.js` | The buying form, cart lines, checks before checkout |
| `src/Tickets/Seats.php` | Hold, issue, release, cancel (no WooCommerce calls) |
| `src/Tickets/Orders.php`, `Refunds.php` | WooCommerce order and refund hooks to `Seats` |
| `src/Tickets/TicketPage.php`, `Receipt.php` | Each seat's page; codes on the order page and links in its email |
| `src/Tickets/Needs.php` | Late payments and unclear refunds, for the owner |
| `tests/shop-setup.php`, `tests/orders/*.php` | Store settings for tests; the orders suite run under both storages |
| Changed | `Guests/{Store,Places,Booking,BookingPage,Privacy}`, `Mail/Message`, `Admin/{EventForm,GuestList,Ask,EventList}`, `Event/Fields`, `Display/{Details,EventPage,Listing}`, `Install`, `Plugin`, `uninstall.php`, `ashbi-events.php`, `readme.txt`, `.github/workflows/ci.yml`, `tests/{wp.php,wordpress.sh}`, CSS |

Test helpers, added to `tests/wp.php` in Task 1: `shop(): bool`; `tickets( int $capacity, array $types = array() ): object` saves a published one-off ticket event two days ahead through `Fields::save()` (Adult $10 and Child $5 unless given) and returns its date row; `type_id( object $row, string $name ): string`; `buy( object $row, array $qty, string $gateway = 'cheque' ): \WC_Order|\WP_Error` (`$qty`: type name => count) makes an order with `wc_create_order()`, billing Sam at sam@x.test, then calls `Orders::placed()`, giving its exception back as a `WP_Error`; `storage( string $kind ): void` (`hpos|posts`). `fresh()` also empties the tickets table, deletes every order and empties the cart. A ticket test file starts with `if ( ! shop() ) { done(); return; }`.

---

### Task 1: WooCommerce in the tests, and the tickets table

**Files:** Create `src/Tickets/{Shop,Store}.php`, `tests/shop-setup.php`, `tests/integration/{tickets-store,orders-hpos,orders-posts}.php`; modify `src/Guests/Store.php`, `src/Install.php`, `src/Plugin.php`, `ashbi-events.php`, `tests/wp.php`, `.github/workflows/ci.yml`.

**Interfaces — Consumes:** `Guests\Store`, `Sync::now()`. **Produces:**
- `Shop::MIN = '9.0'`; `Shop::fits( ?string $version ): bool`; `Shop::ready(): bool` (`fits( WC_VERSION )` and `WC()` exists); `Shop::register(): void` (declares compatibility on `before_woocommerce_init`; on `plugins_loaded` at 20, if ready, registers the other `Tickets` classes). Too old: "Ticket sales need WooCommerce 9.0 or newer. Update WooCommerce in Plugins." on our screens.
- Table `{prefix}ashbev_tickets`: `id`, `guest_id`, `order_id`, `item_id`, `date_id`, `type` (a type id), `token` (32 hex, unique), `status` (`held|valid|cancelled`), `pay` (`''|door`), `checked_utc`, `created_utc`. Indexes on `guest_id`, `order_id`, (`date_id`, `status`).
- `Tickets\Store::add( int $guest_id, int $order_id, int $item_id, int $date_id, string $type, int $count ): int[]` (held), `get( int ): ?object`, `by_token( string ): ?object`, `for_guest( int ): object[]`, `for_order( int ): object[]`, `set( int[] $ids, string $status, ?string $pay = null ): int`, `check_in( int $id, bool $in = true ): bool` (valid ones only, once), `sold( int $date_id ): array<string,int>` (valid, plus held whose guest's hold hasn't lapsed, by type), `remove_for( int[] $guest_ids ): void`.
- Guests table gains `until_utc` (datetime, null). `Guests\Store::seats()` counts `held` only while `until_utc` is null or later than now. `Guests\Store::remove()` and `delete()` take the bookings' tickets with them.

- [ ] **Step 1:** Write `tickets-store.php` (it runs with or without WooCommerce):

```php
same( array( true, false, false ), array( Shop::fits( '9.0.0' ), Shop::fits( '8.9.3' ), Shop::fits( null ) ) );
$row  = rsvp( 5 );
$held = Guests\Store::add( array( 'date_id' => $row->id, 'event_id' => $row->event_id, 'name' => 'S', 'email' => 's@x.test', 'seats' => 2, 'status' => 'held', 'source' => 'order', 'order_id' => 7, 'until_utc' => gmdate( 'Y-m-d H:i:s', Sync::now() + HOUR_IN_SECONDS ) ) );
same( 3, Places::left( $row, true ) );
$ids = Tickets\Store::add( $held->id, 7, 70, $row->id, 'a1b2c3d4', 2 );
same( array( 'a1b2c3d4' => 2 ), Tickets\Store::sold( $row->id ) );
at( gmdate( 'Y-m-d H:i:s', Sync::now() + HOUR_IN_SECONDS + 1 ) );
same( 5, Places::left( $row, true ), 'a lapsed hold frees its seats by itself' );
Guests\Store::update( $held->id, array( 'until_utc' => null ) );
same( 3, Places::left( $row, true ), 'no end: held until someone decides' );
same( false, Tickets\Store::check_in( $ids[0] ), 'held tickets do not check in' );
Guests\Store::remove( array( $held->id ) );
same( null, Tickets\Store::get( $ids[0] ) );
```

- [ ] **Step 2:** Write `tests/shop-setup.php`: `woocommerce_coming_soon` off, onboarding skipped, cheque, bacs and cod on, and a `[woocommerce_checkout]` page saved as option `ashbev_test_classic_checkout`. Write the two runners: each calls `storage()`, asserts `OrderUtil::custom_orders_table_usage_is_enabled()` agrees, then requires every `tests/orders/*.php`, each from `fresh()`.
- [ ] **Step 3:** CI: the `wordpress` matrix becomes `{wp: latest, wc: latest}`, `{wp: 6.6, wc: 9.0.0}` and `{wp: latest, wc: none}`; unless `none`, a step installs and activates that WooCommerce and runs `shop-setup.php`. The browser job uses the latest. Run `$WPL/t tickets-store`. Expected: FAIL, class not found.
- [ ] **Step 4:** Implement. Add `WC requires at least: 9.0` to the plugin header. `Install::drop_with_site()` adds the tickets table.
- [ ] **Step 5:** Run `$WPL/t tickets-store`, then the integration suite with WooCommerce on and off. Expected: PASS.
- [ ] **Step 6:** Commit `feat: tickets table and the WooCommerce check`.

### Task 2: Ticket types in the event form

**Files:** Create `src/Tickets/{Types,Products}.php`; modify `src/Event/Fields.php`, `src/Admin/EventForm.php`, `src/Guests/Places.php`, `assets/js/event-form.js`. Tests: `tests/integration/ticket-types.php`, `tests/browser/event-form.cjs`.

**Interfaces — Consumes:** Task 1. **Produces:**
- `Fields::JOIN` gains `tickets`; `Fields::get()['tickets']` is `Types::get()`; `capacity` now applies to `rsvp` and `tickets`.
- `Types::get( int $event_id ): array<string,array{id:string,name:string,price:string,limit:int}>` (by id, in order), `Types::check( mixed $raw ): array|\WP_Error`, `Types::price_text( int $event_id ): string` ("$10", "$5 to $10", "Free"; '' without WooCommerce).
- `Products::sync( int $event_id ): ?\WP_Error` (called by `Fields::save()` after the lock is let go), `Products::of( int $event_id, string $type ): int`, `Products::which( int $product_id ): ?array{event:int,type:string}`. Product meta `_ashbev_event`, `_ashbev_type`.
- `Places::counted( int $event_id ): bool` (RSVP or tickets), `Places::sells( int $event_id ): bool`, `Places::on_sale( object $row ): bool` (published ticket event, date on, not started as `Places::started()`, `Shop::ready()`). `Places::is_open()` stays RSVP-only.

- [ ] **Step 1:** Write `ticket-types.php`:

```php
$id = Fields::save( 0, array( 'name' => 'Gala', 'start' => '2027-03-05 19:00', 'join' => 'tickets', 'capacity' => '100', 'tickets' => array( array( 'name' => 'Adult', 'price' => '12.50', 'limit' => '' ), array( 'name' => 'Child', 'price' => '0', 'limit' => '20' ) ) ), 'publish' );
$types = array_values( Fields::get( $id )['tickets'] );
same( array( 'Adult', '12.50', 0 ), array( $types[0]['name'], $types[0]['price'], $types[0]['limit'] ) );
$adult = wc_get_product( Products::of( $id, $types[0]['id'] ) );
same( array( 'hidden', true, '12.50', 'Gala: Adult' ), array( $adult->get_catalog_visibility(), $adult->is_virtual(), $adult->get_price(), $adult->get_name() ) );
same( '$0 to $12.50', Types::price_text( $id ) ); // Free shows as "$0" in a range, "Free" alone.
$wrong = Fields::check( array( 'name' => 'X', 'join' => 'tickets', 'tickets' => array( array( 'name' => '', 'price' => 'ten', 'limit' => '-1' ) ) ) );
same( array( 'tickets' ), $wrong->get_error_codes() );
has( 'Give each ticket a name.', implode( ' ', $wrong->get_error_messages() ) );
```

  Also these messages: no types, "Add at least one ticket type."; price "ten", "Type a price, such as 12.50, or 0 for free."; limit "-1", "Type how many of this ticket each date can sell, or leave it blank for no limit."; removing a type sold for an upcoming date, "People have bought Child tickets for upcoming dates, so it can't be removed."; `?add-to-cart=` or the Store API's `cart/add-item` on our product, "Choose a date on the event's page to buy tickets." And: ids survive re-saves; the owner's tax class survives a re-save; an unsold removed type's product goes private; `join` can't change once tickets are sold (Stage 2's rule).
- [ ] **Step 2:** Run it, and `event-form.cjs`. Expected: FAIL.
- [ ] **Step 3:** Implement. "Sell tickets" is offered only when `Shop::ready()`; without WooCommerce a ticket event keeps its choice and says "WooCommerce is off, so tickets can't be sold. Turn it on in Plugins." Rows work without JavaScript (existing plus two blank). Refuse outside adds in `woocommerce_add_to_cart_validation` and `woocommerce_store_api_validate_add_to_cart`.
- [ ] **Step 4:** Run both. The browser test adds two types at 390px by keyboard, and axe passes. Expected: PASS.
- [ ] **Step 5:** Commit `feat: ticket types`.

### Task 3: Choosing tickets and the cart

**Files:** Create `src/Tickets/Cart.php`, `assets/js/tickets.js`; modify `src/Display/{EventPage,Details,Listing}.php`, `src/Guests/Places.php` (`prime()` uses `counted()`), CSS. Test: `tests/integration/ticket-cart.php`.

**Interfaces — Consumes:** Task 2. **Produces:**
- `Cart::KEY = 'ashbev_buy'`, `Cart::ID = 'ashbev-tickets'`; `Cart::form( object $row, array $typed = array(), ?\WP_Error $wrong = null ): string`; `Cart::answer( array $post ): array{redirect?:string,html?:string}` for POSTs to `home_url( '/?ashbev_buy=1' )` (no nonce: cached pages). It adds one cart line per type with cart item data `ashbev_date`, then redirects (303) to `wc_get_cart_url()`.
- `Cart::check(): void` on `woocommerce_check_cart_items` (classic and Store API both run it): removes lines whose date is closed or gone, and adds an error when a date has more than 10 in the order, more than a type's limit, or more than `Places::left()`.
- Cart lines show "Date: Fri, Mar 5, 7:00 pm" (`woocommerce_get_item_data`); order lines get `_ashbev_date`, `_ashbev_type` and a visible "Date" (`woocommerce_checkout_create_order_line_item`, which both checkouts call).
- `Details::for_date()`: `price` is `Types::price_text()`; `spots` and the join link (`#ashbev-tickets`, "Buy tickets", "Sold out" when 0) work for ticket events. The event page's search-engine data gains `offers` (lowest price, currency, `InStock`/`SoldOut`).

- [ ] **Step 1:** Write `ticket-cart.php`:

```php
$row = tickets( 3 );
$page = Cart::form( $row );
has( 'id="ashbev-tickets"', $page );
has( 'Adult', $page ); has( '$10.00', $page );
lacks( '_wpnonce', $page );
$went = Cart::answer( array( 'date' => $row->id, 'qty' => array( type_id( $row, 'Adult' ) => 2, type_id( $row, 'Child' ) => 1 ) ) );
same( wc_get_cart_url(), $went['redirect'] );
same( array( $row->id, $row->id ), array_values( array_map( static fn( $l ) => $l['ashbev_date'], WC()->cart->get_cart() ) ) );
has( 'Pick how many tickets you want.', Cart::answer( array( 'date' => $row->id, 'qty' => array() ) )['html'] );
WC()->cart->set_quantity( array_key_first( WC()->cart->get_cart() ), 3 ); // Now 4 for 3 places.
Cart::check();
has( 'Only 3 spots left', implode( ' ', wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) ) );
```

  Also: a started, cancelled or draft date shows "Ticket sales for this date have closed.", no form, and `check()` drops its lines with that message; 11 for one date gives "You can buy up to 10 tickets for each date."; a type at its limit isn't offered; a list of 50 ticket dates adds at most 2 queries.
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3:** Implement: a number box per type, working without JavaScript; `tickets.js` only shows the total.
- [ ] **Step 4:** Run it. Expected: PASS.
- [ ] **Step 5:** Commit `feat: choosing tickets`.

### Task 4: Holding seats

**Files:** Create `src/Tickets/{Seats,Orders}.php`, `tests/orders/hold.php`. Tests run through `orders-hpos.php` and `orders-posts.php`.

**Interfaces — Consumes:** Tasks 1 to 3. **Produces:**
- `Seats::hold( int $order_id, array $lines, array $who, ?string $until ): true|\WP_Error`. `$lines`: list of `array{item:int,date:int,type:string,qty:int}`; `$who`: `name`, `email`. Under each event's lock, events in id order: first drops this order's own earlier holds, then all or nothing. Codes: `full` ("Someone just took the last spot." when 0 left, else "Only 2 spots left for Fri, Mar 5. Change how many, then try again."), `type`, `closed`, `busy` ("Lots of people are buying tickets right now. Try again in a moment.").
- `Seats::keep( int $order_id ): void` (holds with no end), `Seats::release( int $order_id ): int` (held only).
- `Orders::register()`; `Orders::lines( \WC_Order $order ): array` (as `$lines`); `Orders::hold_minutes(): int`; `Orders::placed( \WC_Order $order ): void` (throws `\Exception`; in the Store API path a `RouteException` with code `ashbev_full`, status 409). `placed()` hooks `woocommerce_checkout_order_processed`, `woocommerce_store_api_checkout_order_processed` and `woocommerce_before_pay_action`; `woocommerce_order_status_on-hold` → `keep()`; `_failed`, `_cancelled`, `woocommerce_trash_order`, `woocommerce_before_delete_order` → `release()`.

- [ ] **Step 1:** Write `tests/orders/hold.php`:

```php
$row = tickets( 3 );
$a = buy( $row, array( 'Adult' => 2 ) );
same( 'held', Guests\Store::for_date( $row->id )[0]->status );
same( 1, Places::left( $row, true ) );
same( 'Only 1 spot left for ' . Details::when( $row ) . '. Change how many, then try again.', buy( $row, array( 'Adult' => 2 ) )->get_error_message() );
at( gmdate( 'Y-m-d H:i:s', Sync::now() + 61 * MINUTE_IN_SECONDS ) ); // Hold stock blank: 60 minutes.
same( 3, Places::left( $row, true ) );
update_option( 'woocommerce_hold_stock_minutes', '15' ); at( null );
same( 15, Orders::hold_minutes() );
$b = buy( $row, array( 'Child' => 1 ), 'bacs' ); $b->update_status( 'on-hold' );
at( gmdate( 'Y-m-d H:i:s', Sync::now() + 30 * DAY_IN_SECONDS ) );
same( 2, Places::left( $row, true ), 'on-hold keeps its seat until the owner decides' );
$b->update_status( 'cancelled' );
same( 3, Places::left( $row, true ) );
// The last seat, from five processes at once: exactly one holds it.
$one = tickets( 1 );
$go = array_map( static fn( $i ) => elsewhere( "require '" . dirname( __DIR__ ) . "/wp.php'; echo is_wp_error( buy( Ashbi\\Events\\Dates\\Store::get( {$one->id} ), array( 'Adult' => 1 ) ) ) ? 'no' : 'yes';" ), range( 1, 5 ) );
$said = array_count_values( array_map( static fn( $wait ) => trim( $wait() ), $go ) );
ksort( $said );
same( array( 'no' => 4, 'yes' => 1 ), $said );
```

  Also: hold minutes "0" or "" is 60; a `checkout-draft` order holds nothing; placing the same order again with fewer tickets holds the new number, not both; a two-date order (made by hand) with the second full holds neither; the Store API hook on a full date throws `RouteException` `ashbev_full`; failing, trashing or deleting the order frees its seats; paying a lapsed order re-holds if there's room, else stops with "Someone just took the last spot."
- [ ] **Step 2:** Run `$WPL/t orders-hpos` and `$WPL/t orders-posts`. Expected: FAIL.
- [ ] **Step 3:** Implement. `until_utc` is placed time plus `hold_minutes()`.
- [ ] **Step 4:** Run both. Expected: PASS, and the five-process test passes ten times running in each storage.
- [ ] **Step 5:** Commit `feat: hold seats while an order waits for payment`.

### Task 5: Paid, so tickets

**Files:** Create `src/Tickets/Needs.php`, `tests/orders/pay.php`; modify `src/Tickets/{Seats,Orders}.php`, `src/Admin/{EventList,GuestList}.php`.

**Interfaces — Consumes:** Task 4. **Produces:**
- `Seats::issue( int $order_id, array $lines, array $who, string $pay = '', bool $over = false ): array<int,string>`, date id => `issued|already|full|off`. A hold that hasn't lapsed becomes a booking (`place_utc` now, `until_utc` null) with valid tickets; a lapsed or released one is re-checked for room; with `$over`, room isn't checked. Fires `ashbev_booking( $guest, 'booked' )` with `quiet` true.
- `Seats::settled( int $order_id ): void` (clears `door`).
- `Orders::paid( int $order_id ): void` on `woocommerce_order_status_processing` and `_completed` at priority 5. `pay` is `door` for `cod` without a paid date. Late note: "Paid after its seats were released, and Fri, Mar 5 is full. No tickets were issued. Refund the order, or issue tickets anyway from Events → Guests."
- `Needs::add( int $order_id, string $kind, array $data ): void` (`late|refund`), `Needs::all(): array`, `Needs::done( int $order_id, string $kind ): void`, `Needs::panel(): string` (Events list and guest list). Option `ashbev_needs`. "Issue tickets anyway" (nonce, `Access::CAP`) calls `issue()` with `$over`. The order link shows only to users who can `edit_shop_orders`.

- [ ] **Step 1:** Write `tests/orders/pay.php`:

```php
$row = tickets( 2 );
$o = buy( $row, array( 'Adult' => 2 ) );
$o->payment_complete( 'test-1' );
$guest = Guests\Store::for_date( $row->id )[0];
same( array( 'booked', 2, null ), array( $guest->status, $guest->seats, $guest->until_utc ) );
same( array( 'valid', 'valid' ), wp_list_pluck( Tickets\Store::for_guest( $guest->id ), 'status' ) );
wc_get_order( $o->get_id() )->update_status( 'completed' );
same( 2, count( Tickets\Store::for_order( $o->get_id() ) ), 'issued once' );
// Paid late, into a full date.
$late = buy( $one = tickets( 1 ), array( 'Adult' => 1 ) );
at( gmdate( 'Y-m-d H:i:s', Sync::now() + 61 * MINUTE_IN_SECONDS ) );
buy( $one, array( 'Adult' => 1 ) )->payment_complete( 'test-2' );
$mails = array();
add_filter( 'pre_wp_mail', static function ( $r, $mail ) use ( &$mails ) { $mails[] = $mail; return true; }, 10, 2 );
$late->payment_complete( 'test-3' );
same( array( 'cancelled' ), wp_list_pluck( Tickets\Store::for_order( $late->get_id() ), 'status' ), 'no valid ticket' );
same( 'late', Needs::all()[0]['kind'] );
same( array( get_option( 'admin_email' ) ), array_column( $mails, 'to' ), 'the admin address is told, once' );
```

  Also: late with room issues tickets; a cancelled date gives `off` and a `late` entry; "Issue tickets anyway" goes over capacity and clears the entry, as does a refund; `cod` gives `door` tickets until completed; an on-hold order's tickets become valid when marked processing; no "booked" email is queued for order guests.
- [ ] **Step 2:** Run both runners. Expected: FAIL.
- [ ] **Step 3:** Implement. Emails to the admin go through `wp_mail()` once per order and kind.
- [ ] **Step 4:** Run both. Expected: PASS.
- [ ] **Step 5:** Commit `feat: issue tickets when an order is paid`.

### Task 6: One code per seat

**Files:** Create `src/Tickets/{TicketPage,Receipt}.php`; modify `src/Guests/BookingPage.php`, `src/Plugin.php` (`TicketPage` registers without WooCommerce), CSS. Test: `tests/integration/ticket-page.php`.

**Interfaces — Consumes:** Tasks 1, 5; `Qr::svg()`, `Page::send()`. **Produces:**
- `TicketPage::KEY = 'ashbev_ticket'`; `TicketPage::url( object $ticket ): string` (`home_url( '/?ashbev_ticket=TOKEN' )`); `TicketPage::answer( string $token, string $method, array $get, array $post ): array` (as `BookingPage::answer()`).
- `BookingPage::html()` for a guest with tickets: one QR code per valid ticket, each of its `TicketPage::url()`, labelled "Adult, 1 of 3"; "Pay at the door" on `door` tickets; no cancel button, but "To cancel, contact {site}."; held: "Waiting for payment. Your tickets appear here once it's paid."
- `Receipt::order( \WC_Order $order ): string` on `woocommerce_order_details_after_order_table` and `woocommerce_thankyou` (once a request): the codes. `Receipt::email( \WC_Order $order, bool $to_admin, bool $plain ): void` on `woocommerce_email_after_order_table`: "See your tickets" and the booking page's link, customer emails only, plain text too, no image.

- [ ] **Step 1:** Write `ticket-page.php` (tickets made straight in the tables, so it runs without WooCommerce):
  - Event, when, where, type, name and QR code; Stage 2's headers. **GET changes nothing.** A wrong token: 404, "We couldn't find that ticket."
  - Staff check in one seat; the others stay unchecked; again: "Already checked in at 7:04 pm"; another day: "This is for Fri, Mar 5, not today"; cancelled: "Not valid: this ticket was cancelled.", no button; held: "Not paid yet: no ticket to check in."; `door`: "Pay at the door". A subscriber sees no button; a forged POST is refused.
  - The booking page of a 3-ticket order has 3 codes and 3 different addresses; nothing on it cancels.
  - With WooCommerce: the order-received page and My account's order show the codes; the processing email has the link and no `<img>`; an on-hold order's email has neither; the plain-text email has the address.
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3:** Implement, sharing `BookingPage`'s staff panel.
- [ ] **Step 4:** Run it. Expected: PASS.
- [ ] **Step 5:** Commit `feat: a code and check-in for each seat`.

### Task 7: Refunds

**Files:** Create `src/Tickets/Refunds.php`, `tests/orders/refund.php`; modify `src/Tickets/{Seats,Needs}.php`, `src/Admin/GuestList.php`.

**Interfaces — Consumes:** Tasks 5, 6. **Produces:** `Seats::cancel( int[] $ticket_ids ): int` (under the lock; guest `seats` drops, and a guest with none left is cancelled; fires `ashbev_booking( $guest, 'cancelled' )`); `Refunds::refunded( int $order_id, int $refund_id ): void` on `woocommerce_order_refunded`; `Refunds::choose( int $order_id, int[] $ticket_ids ): int`. Status `refunded`, and `cancelled` after tickets were issued, cancel them all. An amount-only refund adds a `refund` entry: "Order #123 was refunded $10.00 but didn't say which tickets. Choose which to cancel." with a box per valid ticket.

- [ ] **Step 1:** Write `tests/orders/refund.php`:

```php
$row = tickets( 5 );
$o = buy( $row, array( 'Adult' => 3 ) ); $o->payment_complete( 'test-1' );
[ $t1 ] = Tickets\Store::for_order( $o->get_id() );
Tickets\Store::check_in( $t1->id );
$item = array_key_first( $o->get_items() );
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 10, 'line_items' => array( $item => array( 'qty' => 1, 'refund_total' => 10 ) ) ) );
same( array( 'valid', 'valid', 'cancelled' ), wp_list_pluck( Tickets\Store::for_order( $o->get_id() ), 'status' ), 'unused first, newest first' );
same( 3, Places::left( $row, true ) );
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 5 ) );
same( 'refund', Needs::all()[0]['kind'] );
same( array( 'valid', 'valid', 'cancelled' ), wp_list_pluck( Tickets\Store::for_order( $o->get_id() ), 'status' ), 'nothing cancelled without asking' );
```

  Also: `choose()` cancels the picked ticket, frees its seat and clears the entry; refunding the rest marks the order refunded and cancels every ticket, checked in or not; a refund naming more tickets than are left cancels what's left; no file in `src/` calls `wc_create_refund`, `process_refund` or `update_status` (a unit check); a cancelled ticket's page says it was cancelled.
- [ ] **Step 2:** Run both runners. Expected: FAIL. **Step 3:** Implement. **Step 4:** Run both. Expected: PASS.
- [ ] **Step 5:** Commit `feat: refunds cancel tickets`.

### Task 8: Ticket buyers on the guest list, in emails, and when a date is cancelled

**Files:** Modify `src/Admin/{GuestList,Ask}.php`, `src/Mail/Message.php`, `src/Guests/Booking.php`. Tests: `tests/integration/ticket-guests.php`, `tests/browser/guest-list.cjs`.

**Interfaces — Consumes:** Tasks 5 to 7. **Produces:** `GuestList::act()` gains `in_ticket|out_ticket` (a ticket id); `GuestList::csv()` gains Order and Tickets columns; `Ask::orders( int $date_id ): array<int,string>` (order id => status, every order with seats on a cancelled date). `Booking::add()` accepts ticket events.

- [ ] **Step 1:** Write the tests:
  - "23 of 40 people, 3 waiting for payment". An order guest shows "Order #123" (linked for users who can `edit_shop_orders`), "2 Adult, 1 Child", "Pay at the door" if so, and a check-in button per seat; held, "Waiting for payment"; lapsed, "Payment time ran out"; "Refund in WooCommerce" instead of Remove.
  - Cancelling a date with 2 paid orders and 1 unpaid asks "Email 2 guests about this?" and lists "Orders to refund or cancel in WooCommerce: #11, #12, #13 (not paid)". Nothing is refunded.
  - Order guests' emails: `{people}` is "3 tickets"; the cancelled email names the order. Hand-adding to a ticket event works, with Stage 2's full warning.
  - Browser at 390px, by keyboard: check in one seat of an order, undo; axe passes.
- [ ] **Step 2:** Run both. Expected: FAIL. **Step 3:** Implement. **Step 4:** Run both. Expected: PASS.
- [ ] **Step 5:** Commit `feat: ticket buyers on the guest list`.

### Task 9: Without WooCommerce, privacy and clean-up

**Files:** Modify `src/Guests/Privacy.php`, `src/Display/EventPage.php`, `src/Admin/Settings.php`, `uninstall.php`, `readme.txt`. Tests: `tests/integration/{no-shop,privacy,uninstall}.php`, `tests/unit/readme-test.php`.

- [ ] **Step 1:** Write the tests. `no-shop.php` runs only when `! shop()`: no "Sell tickets" choice; `join` `tickets` gives "Selling tickets needs WooCommerce. Install and turn it on in Plugins, then try again."; no price prints; a ticket event made straight in the database shows "Tickets aren't available right now." and no form, while its ticket and booking pages show codes and check in; the guest list shows "Order #123" as text; no PHP notices. Privacy: export includes ticket types and order number; erase removes the guest and its tickets and leaves the order; the 12-month clean-up takes tickets with their guests. Uninstall with "Delete data" drops the tickets table and keeps products and orders. The readme describes tickets, WooCommerce optional, 9.0. The privacy wording says WooCommerce keeps orders.
- [ ] **Step 2:** Run them. Expected: FAIL. **Step 3:** Implement. **Step 4:** Run them. Expected: PASS.
- [ ] **Step 5:** Commit `feat: tickets without WooCommerce, privacy and clean-up`.

### Task 10: Buying in a browser

**Files:** Create `tests/browser/buy.cjs`. Modify `tests/browser-lib.cjs` (`checkout( page, which )` fills billing for `classic|block` and places the order).

- [ ] **Step 1:** Write `buy.cjs`, at 390px, signed out:
  - **Block checkout** (WooCommerce's default page), cash on delivery: event page → 2 Adult → Buy tickets → cart shows the date → checkout → place order. The order-received page shows 2 codes marked "Pay at the door"; `jsqr` reads each and gets exactly its ticket address.
  - **Classic checkout** (`woocommerce_checkout_page_id` set to `ashbev_test_classic_checkout`), cheque: the order is on-hold, the page says tickets come once it's paid; marking it processing through `php()` and reloading shows the codes.
  - **Lost the race:** capacity 1, two browser contexts at checkout; the second to place the order sees "Someone just took the last spot." and no order is paid.
  - Without JavaScript, choosing tickets reaches the cart. No sideways scrolling; axe passes on event page, cart and order page, light and dark.
- [ ] **Step 2:** Run it. Expected: PASS. Fix anything it finds test-first, in the owning task's tests.
- [ ] **Step 3:** Run the whole suite: unit; integration with WooCommerce (both storages) and without; browser. Expected: PASS.
- [ ] **Step 4:** Commit `test: buying tickets in a browser`.

## Finishing

Fresh reviewer over the whole branch with the Review Focus above; fix Critical and Important findings test-first; draft PR; CI green on every matrix row; screenshots and the list of choices for Cameron, with the WooCommerce minimum first. No merge, tag or WordPress.org upload without their OK.
