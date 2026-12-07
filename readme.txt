=== LogicWeft Salon – Salon Appointment Booking, Front Desk & Day Close for WooCommerce ===
Contributors: logicweft
Tags: salon, appointment booking, beauty salon, barber, spa
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.10.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Salon and spa appointment booking on WooCommerce: clients book a stylist and time online, and your front desk runs walk-ins, checkout and day close.

== Description ==

LogicWeft Salon turns a WooCommerce site into a salon system for hairdressers, barbershops, nail salons and spas: clients book services and stylists online, the front desk runs the day from a tablet, stylists see their day on a phone, each visit ends at checkout, and the owner closes the day with numbers that match WooCommerce.

Services are WooCommerce products and appointments are WooCommerce orders, so your gateways, taxes, coupons and reports keep working, and retail products go in the same cart as a haircut.

Watch the full setup, from installing the plugin to a client's online booking, a walk-in, checkout and day close (12 minutes):

https://www.youtube.com/watch?v=81XmYq-iHYM

= Free includes =
* Online booking: services, add-ons, stylist choice or "anyone", back-to-back slots, guest booking
* Full prepayment or pay at the salon, cancellation policy and windows
* Operator App: Today board, calendar by staff, walk-in queue, stylist My day, run-late and pause
* Client cards with history, notes and allergy banner
* Day close and today dashboard
* Waitlist, QR walk-in join page and My Account bookings with reschedule and cancel
* Setup wizard with optional demo data; WP-CLI demo commands
* Booking emails through WooCommerce, with .ics and Google Calendar links
* Palette presets and appearance settings; Elementor widgets, blocks and shortcodes
* Translation-ready with RTL support

Everything listed above is included, with nothing locked.

= LogicWeft Salon Pro =

[LogicWeft Salon Pro](https://logicweft.com/pricing/logicweft-salon-pro?utm_source=wordpress.org&utm_medium=plugin-page&utm_campaign=salon-free&utm_content=description-pro) is a separate plugin, sold at logicweft.com, for salons that need more: deposits and no-show fees, packages and memberships, gift cards, a client wallet and loyalty points, a counter POS with split payments and tips, tax invoices, and group and recurring bookings. You don't need it for anything this plugin does.

== External services ==

LogicWeft Salon loads no remote scripts, styles or fonts. It sends data to one outside service, LogicWeft, and only if you turn it on.

= LogicWeft site registration (off unless you turn it on) =
The setup wizard's last step, and LogicWeft Salon → Settings → Privacy, have two boxes, both unticked: "Register this site with LogicWeft" and "Email me about LogicWeft Salon (updates and setup help)". The second can only be ticked with the first. Nothing is sent while the first is unticked.

When "Register this site with LogicWeft" is ticked, your site sends LogicWeft, by a POST from your server to https://account.logicweft.com/api/sites/v1/register:
* a random site ID the plugin makes the first time you register (it never changes)
* the plugin slug (logicweft-salon)
* your site's address and name
* your WooCommerce store country and your site's language
* the LogicWeft Salon, WordPress, WooCommerce and PHP versions
* whether you ticked "Email me about LogicWeft Salon", and only if you did, the email address you entered (your site's admin email unless you change it). LogicWeft emails that address a confirmation first, and nothing else until you confirm it.

Nothing about your clients, customers, bookings, orders, staff or visitors is sent, and visitors' browsers never contact LogicWeft.

It is sent when you tick the box (in the wizard or the Privacy settings), when you change the email box or address, and on the first admin page after the plugin is updated to a new version. The request runs in the background from your WordPress admin; there is no timer and no repeat sending. If it fails, it is tried again only at the next save or update.

When you untick "Register this site with LogicWeft", or delete the plugin while the site is registered, your site sends the site ID and the plugin slug to https://account.logicweft.com/api/sites/v1/forget, and LogicWeft deletes the record and unsubscribes an address that came from it.
* LogicWeft Terms: https://logicweft.com/terms
* LogicWeft Privacy Policy: https://logicweft.com/privacy

= Google Calendar (link only) =
The booking confirmation page and the confirmation email show an "Add to Google Calendar" link. Nothing is sent when the page loads. Only when a client clicks the link, their browser opens calendar.google.com with the appointment's service name, time, salon name and address in the link, so Google can pre-fill a calendar event. The same page also offers a downloadable .ics file, which stays on your site.
* Google Terms of Service: https://policies.google.com/terms
* Google Privacy Policy: https://policies.google.com/privacy

== Source code ==

The JavaScript and CSS in `assets/` are compiled. Their human-readable source ships with the plugin in `apps/`: the booking widget (`apps/booking`), the Operator App and its service worker (`apps/operator`), the Appearance screen (`apps/admin`), the shared stylesheets (`apps/ui`) and the shared Operator App shell, components and design tokens (`apps/wc-ops-core-ui`), written in TypeScript and React.

To rebuild `assets/` from that source, use Node.js 20 or newer and pnpm 9 or newer in the plugin folder:

`pnpm install && pnpm build`

The build uses Vite, TypeScript, React and vite-plugin-pwa, as listed in the `package.json` files. The PHP code is not compiled.

== Third-party libraries ==

JavaScript, compiled into `assets/` (source in `apps/`):

* React, React DOM and scheduler (MIT).
* Workbox 7 (MIT), with idb (ISC), in the Operator App's service worker.

Fonts:

* Inter and Manrope variable fonts (SIL Open Font License 1.1), packaged by Fontsource and bundled, so no font is loaded from another site. Their licences are in `licenses/`.

PHP: the plugin's shared WooCommerce operations library (GPLv2 or later, by the same author) ships in `vendor-prefixed/` under the `LogicWeft\Salon\Vendor` namespace, so it cannot clash with another plugin's copy.

== Installation ==
1. Install and activate WooCommerce 9.5 or later. You don't need to sell products: services and bookings use it in the background.
2. In Plugins → Add New Plugin, search for "LogicWeft Salon", then install and activate it. The setup wizard opens. You can always find it under LogicWeft Salon → Set up (called Overview once setup is done).
3. Want to look around first? On the wizard's first screen, click "Look around with a demo salon first". It loads a sample salon with staff, services and appointments. Remove it in the wizard's Demo salon step before you take real bookings.
4. Follow the wizard: salon details, opening hours, staff, services (give each one a price, or it won't show online) and your booking page. The last step creates the booking page. If anything still stops clients from booking, the finished screen lists it with a link to fix it.
5. Open the Operator App, the front desk screen: go to LogicWeft Salon → Front desk (Operator App). It is at yoursite.com/salon-app/ by default. New online bookings appear on its Today board. Staff sign in with a WordPress user that you link to their staff profile in LogicWeft Salon → Staff.

== Frequently Asked Questions ==
= Is it free? Is there a commission or a fee per booking? =
It is free, and there is no commission and no fee per booking. Bookings are orders in your own WooCommerce store, and LogicWeft takes no cut. If clients pay online, your payment provider charges its usual fees.

= Do I need a payment gateway? =
No. "Pay at the salon" is on by default, so clients can book without paying online. "Full prepayment" is on by default too, and clients are offered it as soon as you enable a payment method in WooCommerce → Settings → Payments. You can turn either off in LogicWeft Salon → Settings → Payments.

= I don't have an online shop. Is that a problem? =
No. WooCommerce must be installed and active, because services are WooCommerce products and appointments are WooCommerce orders, but you don't have to sell anything else. The setup wizard creates your services and your booking page.

= Where do I see new bookings? =
In the Operator App. LogicWeft Salon → Front desk (Operator App) in your WordPress dashboard opens it, at yoursite.com/salon-app/ by default. Its Today board shows online bookings as they come in, and can play a sound for each one. Every booking is also a WooCommerce order.

= Does the front desk work on a phone or tablet in Free? =
Yes. The Operator App opens in the browser on a phone, tablet or computer. The front desk gets the Today board, calendar, walk-in queue and checkout, and each stylist gets their own My day screen. Everyone who signs in needs a WordPress user linked to their staff profile.

= Can a service last 40 minutes and start every 40 minutes? =
Yes. A service can last any number of minutes. LogicWeft Salon → Settings → Booking → "Slot interval (minutes)" sets how often start times are offered, from 5 to 240 minutes. Set both to 40.

= Can clients reschedule or cancel themselves? =
Yes. The booking email has a link to change or cancel the booking, and clients with an account can also do it under My Account. Both work until the cancellation window you set in LogicWeft Salon → Settings → Payments (24 hours before the start by default).

= Can I stop last-minute bookings? =
Yes. LogicWeft Salon → Settings → Booking → "Lead time (minutes)" sets how soon from now the earliest online booking may start (60 minutes by default). A service or a staff member can have its own lead time.

= Can I use this on my own website instead of a booking marketplace like Fresha or Booksy? =
Yes, if your website runs on WordPress. Clients book on your own site, and the bookings and client details stay in your own WooCommerce store. There is no marketplace listing and no commission.

= Where can I get help? =
Ask in the [support forum](https://wordpress.org/support/plugin/logicweft-salon/). The [setup guide](https://logicweft.com/guides/woocommerce-salon-booking-setup) walks through setup step by step, and the 12-minute video above shows it from start to finish.

= Does it work with my theme? =
Yes. The booking widget inherits your theme's fonts by default and sizes itself to its container; the Operator App has its own screen.

= What is the difference between Free and Pro? =
This plugin is complete on its own: booking, front desk, stylist screens, client cards and day close, with nothing locked. [LogicWeft Salon Pro](https://logicweft.com/pricing/logicweft-salon-pro?utm_source=wordpress.org&utm_medium=plugin-page&utm_campaign=salon-free&utm_content=faq-pro), a separate plugin sold at logicweft.com, adds deposits and no-show fees, packages, memberships, gift cards, loyalty points, a counter POS and tax invoices. It is not needed for anything this plugin does.

= Do I need WooCommerce? =
Yes. Services are WooCommerce products and appointments are WooCommerce orders, so WooCommerce 9.5 or later must be active.

= Can clients book without an account? =
Yes. Clients can book as guests; clients with an account also see their appointments under My Account.

= Does it send SMS or WhatsApp messages? =
Not in Free. Free sends WooCommerce emails for booked, rescheduled, cancelled and reminder messages.

== Screenshots ==

1. Online booking: choose services from the menu, filtered by category.
2. Pick a stylist (or "anyone"), a day and a time.
3. Today board for the front desk tablet: every appointment by status, with arrive, in chair and finish actions.
4. Calendar: the day across every stylist, to see who is free for a phone or walk-in client.
5. Client card with preferences and visit history.
6. Setup wizard: add your staff in a few steps.

== Changelog ==
= 1.10.1 =
* Fix: the LogicWeft Salon menu no longer appears twice on some sites.

= 1.10.0 =
* New: the setup wizard opens once after you activate the plugin.
* New: try a demo salon first, from the wizard's first screen or the activation notice.
* New: LogicWeft Salon → Front desk (Operator App) opens the Operator App from your dashboard.
* New: once setup is done, Set up becomes Overview, with "Open the Operator App" as its main button.
* New: the Overview, Staff and Services screens list what still stops clients from booking, such as no free time in the next 14 days or an unpublished booking page, each with a link to fix it.
* New: the wizard and the Services list say when a service has no price, so it is not shown online; the Staff list says when a stylist has no services ticked or no working hours.
* New: the wizard's first screen shows only the checks that need fixing, and names your site's time zone.
* New: on the Plugins screen, a Set up link until setup is done, plus Support, Guides and Rate this plugin links; a "Need help?" line in the wizard.
* Fix: guests can book on cached pages and on sites with plain permalinks.
* Fix: the Operator App's empty screens point to LogicWeft Salon → Staff in the WordPress dashboard.
* Fix: sites on PHP 8.1 no longer show a critical error while the plugin is active.
* Changed: the review request counts appointments that took place (their time has passed and they were not cancelled or missed), not only those marked finished, and its 14 days start when you activate the plugin.

= 1.9.0 =
* New: a one-time, easy-to-dismiss request for a WordPress.org review after 10 completed appointments (finished, paid or closed) and at least 14 days of use. It shows only on LogicWeft Salon's own screens, only to users who can manage WooCommerce, and never while the demo is loaded; the setup wizard's demo appointments never count. "Maybe later" hides it for 30 days and "Don't ask again" hides it for good. Nothing is sent anywhere, and deleting the plugin removes its two settings.

= 1.8.0 =
* New: you can register your site with LogicWeft, so we know who uses LogicWeft Salon and can tell you about updates. It is off unless you turn it on: the setup wizard's last step and LogicWeft Salon → Settings → Privacy have two unticked boxes, "Register this site with LogicWeft" and "Email me about LogicWeft Salon (updates and setup help)". The readme's External services section lists exactly what is sent and when. Unticking the box, or deleting the plugin, deletes the record.
* New: the suggested text for your privacy policy (Settings → Privacy → Policy Guide) describes the registration.
* Settings exports and imports leave out the registration switches and address: consent is given on each site.

= 1.7.1 =
* Fix: opening an Operator App address that is not a screen (a typo, or an old bookmark) no longer says your role does not include it. The message now says the screen is not available: the address may be wrong, or the screen is not part of your role.

= 1.7.0 =
* New: the Plugins screen row has a Settings link, and a link to LogicWeft Salon Pro.
* New: LogicWeft Salon → Free vs Pro shows what this plugin does and what the separate paid LogicWeft Salon Pro adds. The setup wizard's last screen links to it, and Settings → Payments says that deposits and late-cancel or no-show fees need Pro. Nothing in this plugin is limited or locked, and these links are hidden when Pro is active.

= 1.6.0 =
* New: a birthday on the client card (day and month; the year if the client gives it).
* New: client cards keep each client's visits, last visit and spend as appointments are paid and refunded, so client lists can filter by them; existing clients' figures fill in once after the update.
* New: client search also finds a client by any of their other phone numbers.
* New: Tools → Export Personal Data and Erase Personal Data include salon client cards. An erased card keeps its appointments for your records, without the client's details.
* Developers: `ClientQuery` for filtered client lists, `ClientRepository::merge()` with the `client/merged` action, the `client/tabs` filter, the Operator App slots `client.panels`, `client.tabs`, `client.formulas` and `myDay.client`, `Import\HeaderMap` for importers, and a booking widget `time.picker` fill gets the widget's own times (`grid`) for the services it doesn't handle. See docs/hooks.md.

= 1.5.1 =
* The booking widget's confirm step shows the price an add-on works out for the booking, such as a party of three, and its payment choices are for that price.
* Developers: add-on options reach the payment quote, and the new `payment/quote` hook lets an add-on set a booking's price before it is booked. See docs/hooks.md.

= 1.5.0 =
* New: declining a booking request on the Today board asks for an optional reason, which goes in the cancellation email (the new `{reason}` merge field) and the order notes.
* New: the calendar has a Rooms view, one column per room or device, when your salon has rooms.
* New: services that need two stylists, or a room or device, hold every stylist and the room when booked online or at the front desk, and are booked on their own. Assisting stylists see these appointments in My day and the calendar. These services are set up by an add-on.
* New: a colour service's processing time leaves the stylist free for another client while the colour processes, but keeps its room.
* Database update: appointments and their services gain columns for teams, rooms, processing time, groups and the waitlist. It runs once on updating.
* Developers: add-ons can answer the booking widget's slot search, write several orders and appointments in one booking, ask the front desk to accept a booking first, hold time for staff and rooms, add calendar blocks and fill slots in the booking widget with their own script module. New hooks: `booking/options`, `booking/search`, `booking/initial_status`, `booking/plan`, `schedule/busy`, `calendar/blocks` and `booking/modules`. See docs/hooks.md.

= 1.4.1 =
* Fix: retail added to a ticket at the counter or on My day now leaves stock at once when the booking's stock was already taken (an on-hold or paid order). Before, it never left stock, and a refund or cancellation could not put it back. Changing its quantity or removing it gives the difference back.

= 1.4.0 =
* New: edit a ticket at the counter. Add services, add-ons and retail by name, SKU or barcode (a barcode scanner, or the camera on Android tablets), change quantities and apply a coupon. A setting turns it off.
* New: the day close shows tips, in total and for each stylist.
* New: an owner or manager can reopen a closed day, with a reason, to correct a ticket. It closes again with fresh totals.
* New: closing the day is its own permission. Owners and managers have it.
* Fix: retail added on My day no longer recalculates the whole order, so a deposit or credit an add-on put on it stays right.
* Developers: add-ons can fill slots in the Operator App's checkout and day close with their own script module (`logicweft_salon/operator/modules`), record their own payments (`Checkout::settle()`), reopen a counter-paid ticket (`Checkout::reopen()`), and use the new hooks `checkout/methods`, `checkout/lines_changed`, `day_close/order_payments`, `day_close/checks`, `day_close/closing`, `day_close/reopened` and `appointment/reopened`. See docs/hooks.md.

= 1.3.0 =
* Fix: a booking made by someone signed in now links the client's card to their account only when it is their own booking, made with their account's email, and never to a staff account. Before, staff who booked for a client while signed in were linked to that client's card and could see the client's appointments in My Account.
* Fix: a new client is no longer linked to a staff account that has the same email.
* On updating, client cards linked to a staff account are unlinked once. The cards and their history stay.
* The booking widget asks for its prices as the signed-in client, so add-ons can offer them their own options. Cached pages keep working.
* Developers: a counter ticket action's code field can ask for letters (`mode: 'text'`), for gift card codes.

= 1.2.0 =
* Developers: data-only hooks for add-ons: actions on the counter checkout ticket that can ask for a code or an amount, balances on the client card, their own notification events (sent through the salon's templates and channels, with fields kept only while sending), and a course's next session in the booking confirmation and on the manage page. The front desk app and booking widget show what an add-on adds through them.
* Nothing changes for salons that use no add-on.

= 1.1.0 =
* Developers: data-only hooks for add-ons: payment options (with a public quote of a basket's options), a payment summary, extra actions on Today cards, client flags, late cancellation online, day-close sections and notification merge fields. The booking widget, manage page, My Account and front desk app show what an add-on adds through them.
* Nothing changes for salons that use no add-on.

= 1.0.2 =
* Developers: a `logicweft_salon/loaded` action, and a documented list of hooks.

= 1.0.1 =
* Fix: in a salon name such as "Hair & Spa", the ampersand showed as an HTML code in the booking widget's logo text and in test emails.
* A new salon now takes its name from the site title as plain text.
* The plugin's home page is now https://salon.logicweft.com.

= 1.0.0 =
* First public release.
* Online booking: services, add-ons, stylist choice or "anyone", back-to-back slots and guest booking, through WooCommerce checkout.
* Operator App for the front desk and stylists: Today board, calendar, walk-in queue, running late, My day, client cards, checkout and day close.
* Setup wizard, settings, appearance, a booking block, shortcodes and Elementor widgets.
* Staff can be added without a WordPress login and linked to a user later.

== Upgrade Notice ==

= 1.10.1 =
Fixes the LogicWeft Salon menu showing twice in the dashboard on some sites. No database changes.

= 1.10.0 =
The setup wizard opens once after activation, the plugin says what still stops clients from booking, a Front desk menu item opens the Operator App, and guests can book on cached pages and with plain permalinks. Fixes a critical error on PHP 8.1. No database changes.

= 1.9.0 =
Adds a one-time, easy-to-dismiss request for a WordPress.org review after 10 completed appointments, shown only on LogicWeft Salon's own screens. No database changes.

= 1.8.0 =
Adds an opt-in site registration with LogicWeft, off by default, in LogicWeft Salon → Settings → Privacy. Nothing is sent unless you turn it on. No database changes.

= 1.7.1 =
A clearer Operator App message for a wrong address. No database or settings changes.

= 1.7.0 =
Adds a Settings link on the Plugins screen and a Free vs Pro page. No database or settings changes.

= 1.6.0 =
Birthdays, visit and spend figures on client cards, and personal data export and erase for clients. Includes a database update; existing clients' figures fill in the background.

= 1.5.1 =
Lets add-ons price a booking for a party or several places. Nothing changes for salons that use none.

= 1.5.0 =
A reason when you decline a booking, a Rooms view in the calendar, and the groundwork for team, room, group and class bookings. Includes a database update.

= 1.4.1 =
Retail sold at the counter now leaves stock, and goes back on a refund. Recommended if you sell products at the counter.

= 1.4.0 =
Edit tickets at the counter (services, retail by barcode, coupons), tips in the day close, and reopening a closed day.

= 1.3.0 =
Fixes which account a client card is linked to when someone signed in books for another person, and unlinks cards linked to staff accounts. Recommended for every salon.

= 1.2.0 =
Adds extension points for add-ons. Nothing changes for salons that use none.

= 1.1.0 =
Adds extension points for add-ons. Nothing changes for salons that use none.

= 1.0.2 =
Adds a `logicweft_salon/loaded` action for add-ons. Nothing changes for salons.

= 1.0.1 =
Shows salon names with an ampersand correctly.

= 1.0.0 =
First public release.
