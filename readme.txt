=== Ashbi Events ===
Contributors: camster91
Tags: events, calendar, event calendar, recurring events, rsvp
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add events in seconds, repeat them any way you like, take RSVPs or sell tickets, and show them in seven looks or your own design. All free.

== Description ==

Ashbi Events is an events calendar anyone can keep up to date. Add an event from your phone, press one button, and it's on your site. Everything is free. There's no account, no tracking and nothing to buy.

**Easy for you**

* One short form: name, day, time, place, photo. That's it.
* Events that repeat: daily, weekly, every other week, monthly by date or weekday ("2nd Tuesday"), yearly, or a list of days. Cancel any one of them.
* Change or cancel one date without touching the rest.
* Create Events page: one click makes a page for you to check, then publish.
* Bring your events in from Google, Apple or Outlook, from a spreadsheet, or from The Events Calendar. Look first. They arrive as drafts, and never twice.
* An Events manager role, for people who should look after events and nothing else.

**Good-looking on your site**

* List, cards or month calendar, made for phones first.
* Seven looks: Minimal, Editorial, Bold, Glass, Glow, Brutal and Aura. Choose the corners, shadow, font and colour, with a preview of your own events.
* Match my site: one click fills in your theme's colour and corners.
* Category buttons, search and past events. They work with JavaScript off, too.
* A page for every event, with an "Add to calendar" button, and details search engines understand.
* A calendar feed people can subscribe to.

**Any design you can make**

Built your site with an AI tool or a designer? Keep the design. You change the events; the design stays.

* The "Events, your design" block: build one card from ordinary blocks, and it's filled in for each event.
* A shortcode with your own HTML, for page builders.
* Single details anywhere, such as the next date of one event.

**RSVPs**

Let people sign up for an event right on your site. It's free for you and for them.

* Sign-up form: name, email, how many people are coming (1 to 10), and one question of your own if you like. It works on cached pages and with JavaScript off.
* Set how many places a date has. When it's full, people can join the waiting list. When someone cancels, the next person in line gets the place and an email to say so.
* Emails send themselves: booked, on the waiting list, got a place, and a reminder the day before. Write your own words, or use ours. You're always asked before guests are emailed about a change.
* Each guest gets a private link to see or cancel their booking, with an "Add to calendar" button and a QR code.
* The guest list for each date: search it, add people by hand, see who's waiting, and download it as a CSV spreadsheet.
* Check in at the door: tick names on the guest list, or scan a guest's QR code with your phone while signed in.
* Guest details are deleted 12 months after the date ends, or when you choose. Guests can ask for a copy of their bookings, or for them to be erased, with WordPress's own privacy tools.

**Tickets, with WooCommerce (optional)**

Sell tickets through WooCommerce, the free shop plugin. WooCommerce is optional: without it, everything else works just the same. Tickets need WooCommerce 9.0 or newer.

* Ticket types for each event, such as Adult and Child, each with its own price and, if you like, a limit for each date. The date's capacity covers them all.
* People pick a date and how many, then pay through WooCommerce's own cart and checkout, old or new style. WooCommerce handles payment, tax and receipts. Sales close when the date starts.
* A seat is never sold twice. An order waiting for payment holds its seats for WooCommerce's "Hold stock" time, or 60 minutes if that's blank. Bank transfer and cheque orders hold them until you decide.
* Once an order is paid, each seat gets its own QR code, linked from the order email and shown on the order page. Cash on delivery tickets say "Pay at the door".
* Ticket buyers are on the same guest list and get the same reminders. Check them in one seat at a time.
* Refund in WooCommerce and those tickets are cancelled, so their seats are free again. If a refund doesn't say which tickets, you're asked. The plugin never refunds an order or moves money itself.
* If WooCommerce is turned off, tickets already sold still show their codes and check in, and event pages say tickets aren't available.

An event can also just link to wherever people book.

== Shortcodes ==

`[ashbi_events]`
`[ashbi_events layout="cards" look="glow" category="music" filters="show"]`
`[ashbi_events_design]<h3>{name}</h3><p>{when}</p><a href="{link}">Details</a>[/ashbi_events_design]`
`[ashbi_event id="12" show="when"]`

For ashbi_events: layout (list, cards, month), look, corners, shadow, font, theme (light, dark, auto), accent, columns, limit, category, heading, and filters, search, past and subscribe (show or hide).

In a design you can use {name}, {when}, {date}, {time}, {place}, {photo}, {summary}, {link} and {join}.

== Installation ==

1. Go to Plugins, Add New, search for Ashbi Events, install and activate it.
2. Open Events and press "Add your first event".
3. Press "Create Events page", have a look, then press Publish.

== Frequently Asked Questions ==

= Is it really all free? =

Yes. There's no paid version, and nothing in it asks you to buy something.

= Can I move from another calendar? =

Yes. Go to Events, then Import. It reads calendar files (.ics) from Google, Apple and Outlook, and spreadsheets saved as CSV. If you have events from The Events Calendar, it finds them, even with that plugin off. Repeats we can't copy are pointed out, so you can fix them.

= What happens when the clocks change? =

Nothing. A 7 pm event stays at 7 pm, and follows your site's time zone.

= Does it work with page builders? =

Yes. Use the shortcodes in any builder. On the Design screen, pick a design and copy the code.

= Can an AI assistant add events? =

On WordPress 6.9 and up, an assistant you connect to WordPress can list events, draft an event or cancel a date, with your permissions. New events are always drafts for a person to check. Nothing in this plugin contacts an AI service.

= Do I need WooCommerce? =

Only to sell tickets. Everything else works without it. Tickets need WooCommerce 9.0 or newer, and work with its block or classic checkout, whichever way it stores orders.

= What do you keep about guests? =

Their name, email, how many are coming, their answer to your question, and whether they checked in. Nothing is sent to another site. Guest details are deleted 12 months after the date ends. You can change that to 1, 3, 6 or 24 months, or keep them, in Events, then Settings.

To stop spam, the sign-up form keeps a scrambled (hashed) key made from each visitor's connection for 10 minutes, then deletes it. The IP address itself isn't kept.

For ticket buyers we also keep which tickets they bought, and whether each was checked in. Their tickets are deleted with their other details. WooCommerce keeps their orders, under its own privacy settings.

To give someone a copy of their bookings, or erase them, go to Tools, then Export Personal Data or Erase Personal Data. Erasing frees their places for the waiting list. Erasing a ticket buyer's bookings takes their tickets, not their orders. Suggested words for your privacy policy are in Settings, then Privacy.

= What happens to my events if I delete the plugin? =

They're kept, with their guests, unless you tick "Delete all events, guests and settings too" in Events, then Settings. Either way, orders are never deleted: WooCommerce keeps them. Ticket products are kept but made private, so no one can buy a ticket without its date. If you install the plugin again with your events kept, they go back on sale.

== External services ==

This plugin never contacts another site. It has three kinds of link to outside sites, which open only when someone clicks them:

* A place on an event page links to Google Maps, with that place and address. [Terms](https://policies.google.com/terms), [privacy](https://policies.google.com/privacy).
* "Add to calendar" has a link to Google Calendar, with the event's name, time, place and web address. Same terms and privacy as above.
* Links you add yourself, such as where to join or watch.

Tickets are sold through WooCommerce on your own site. Any payment service is one you set up in WooCommerce, which handles payment itself.

QR codes are made on your own site. Nothing is sent anywhere to make them.

== Credits ==

QR codes are drawn with a changed copy of [qrcode-generator](https://github.com/kazuhikoarase/qrcode-generator) by Kazuhiko Arase, under the MIT license. See the LICENSE file.

== Changelog ==

= 1.0.0 =
* First release.
