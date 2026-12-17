=== Booking Sync for QuickBooks & Google Calendar ===
Contributors: muhammadwasif
Tags: booking, appointments, quickbooks, google calendar, deposits
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later

Appointment booking with deposits, QuickBooks Online invoices/payments as the source of truth, and two-way Google Calendar sync.

== Description ==

* Customers choose a service, date and time, enter their details, and pick one of four payment options: deposit online + balance online, deposit online + balance on-site, pay in full online, or pay in full on-site.
* The deposit is configurable per service (default $40). Prices and tax are calculated server-side from QuickBooks items and tax codes.
* Bookings are confirmed only after QuickBooks verifies payment, via signed webhooks plus reconciliation.
* Balance payment links are secure and expire; staff can reissue or revoke them.
* Two-way Google Calendar sync: busy times, a Bookable Slots calendar, push notifications, and reschedule/delete handling.
* Atomic slot holds, durable background jobs, an Integration Health screen and a full audit log.

Shortcodes: `[qgb_booking_form]`, `[qgb_booking_payment]`.

See README.md and docs/ for setup, accounting assumptions and the launch checklist.

== Installation ==

1. Upload the ZIP via Plugins → Add New → Upload, then activate it.
2. Go to Bookings → Settings, connect QuickBooks and Google, and choose your calendars.
3. Go to Bookings → Services and link each service to its QuickBooks item.
4. Configure a system cron to run `wp qgb tick` every minute.

== Changelog ==

= 1.0.0 =
* Initial release.
