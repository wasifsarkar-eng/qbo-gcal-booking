# Booking Sync for QuickBooks & Google Calendar

A WordPress booking plugin. Customers pick a service, date and time, enter their details, and choose one of four payment options. **QuickBooks Online is the source of truth** for customers, invoices, payments and balances. Bookings sync **both ways** with Google Calendar.

| Option | Due now | Due later | Confirmed when |
|---|---|---|---|
| Deposit online, balance online | $40 (deposit invoice) | $110 via a secure expiring link (balance invoice) | QuickBooks verifies the $40 deposit |
| Deposit online, balance on-site | $40 (deposit invoice) | $110 collected by staff (balance invoice) | QuickBooks verifies the $40 deposit |
| Pay in full online | $150 (single invoice) | — | QuickBooks verifies the full $150 |
| Pay in full on-site | — | $150 (single invoice) | Immediately (or after staff approval, if that setting is on) |

The amounts above are for the reference case: a $150 service with a $40 deposit. The deposit is configured per service and defaults to $40.

---

## 1. Requirements

- WordPress 6.5+ and PHP 8.1+ with the `sodium` extension (bundled with PHP).
- MySQL/MariaDB with InnoDB tables (the default). Row locks give atomic slot holds.
- **A public HTTPS URL** for QuickBooks webhooks and Google push notifications. Local development works without one: periodic reconciliation takes over.
- A QuickBooks Online company with **QuickBooks Payments** enabled. Without it, invoices cannot be paid online.
- A Google account that owns, or has write access to, the booking calendar.

## 2. Installation

1. In WordPress, go to **Plugins → Add New → Upload Plugin** and upload `qbo-gcal-booking-1.0.0.zip`. Then activate it.
   - Activation creates the tables (`wp_qgb_*`) and two pages: **Book an Appointment** (`[qgb_booking_form]`) and **Booking Payment** (`[qgb_booking_payment]`).
   - It also gives the `qgb_manage_bookings` capability to Administrators and Editors.
2. **Recommended:** add these to `wp-config.php` so credentials stay out of the database and out of source control:

   ```php
   define( 'QGB_ENCRYPTION_KEY', 'long-random-string' );    // encrypts stored OAuth tokens
   define( 'QGB_QBO_CLIENT_ID', '...' );
   define( 'QGB_QBO_CLIENT_SECRET', '...' );
   define( 'QGB_QBO_WEBHOOK_VERIFIER', '...' );
   define( 'QGB_QBO_ENVIRONMENT', 'sandbox' );             // switch to 'production' at launch
   define( 'QGB_GOOGLE_CLIENT_ID', '...' );
   define( 'QGB_GOOGLE_CLIENT_SECRET', '...' );
   ```

   Values can also be entered under **Bookings → Settings**. Secrets entered there are encrypted at rest with libsodium.
3. **Use a real cron.** Background jobs run every minute through WP-Cron. On a production site, disable WP-Cron's page-load trigger and run one of these every minute:

   ```
   * * * * * wp --path=/var/www/site qgb tick
   # or
   * * * * * curl -s https://example.com/wp-cron.php?doing_wp_cron >/dev/null
   ```

## 3. Connect QuickBooks

1. At https://developer.intuit.com, create an app with the scopes **Accounting** and **Payments**.
2. Under **Redirect URIs**, add the URI shown in **Bookings → Settings → QuickBooks**: `https://YOUR-SITE/wp-json/qgb/v1/oauth/qbo`.
3. Under **Webhooks**, set the endpoint to `https://YOUR-SITE/wp-json/qgb/v1/webhooks/qbo` and subscribe to the **Invoice** and **Payment** entities. Copy the **verifier token**.
   - Sandbox and production have separate webhook configurations and separate verifier tokens.
4. Enter the client ID, secret and verifier, save, and click **Connect to QuickBooks**.
5. Under **Bookings → Services**, enter the QuickBooks **service item Id** for each service and save. The price and taxable flag are pulled from that item.
6. Set the tax mode:
   - **None**, or
   - **QuickBooks tax code**: enter the TaxCode Id and choose US or non-US.
7. Open **Bookings → Integration Health** and click **Run QuickBooks sandbox capability test**. It creates a $1 invoice, confirms that QuickBooks returns a hosted `InvoiceLink`, tests the `/send` email, and voids the invoice.

## 4. Connect Google Calendar

1. In Google Cloud Console:
   - Enable the **Google Calendar API**.
   - Create an OAuth client of type **Web application**.
   - Add the redirect URI `https://YOUR-SITE/wp-json/qgb/v1/oauth/google`.
   - Publish the consent screen. Unverified apps in "Testing" mode get refresh tokens that expire after 7 days.
2. Enter the client ID and secret, save, and click **Connect Google Calendar**.
3. Choose the calendars:
   - **Calendar for bookings**: confirmed bookings are written here. Its other events also block availability.
   - **Calendars to check for conflicts**: any busy (opaque) event on these calendars blocks website times.
   - **Bookable Slots calendar** (optional, must be a dedicated calendar): events on it *open* time. Set **Offered hours come from** to "Google Bookable Slots calendar" or "Both".
4. Saving starts a full sync and creates push channels. Push channels need HTTPS. Without them, the site still syncs every 15 minutes.

## 5. How it works

### Availability and holds
- Slots are built from business hours and/or the Bookable Slots calendar, all in the **business timezone**.
- Each slot's blocked interval is `start − buffer_before … end + buffer_after`.
- A slot is removed if that interval overlaps a booking that holds the slot, or a cached Google busy block.
- All-day events, recurring events (expanded by Google with `singleEvents=true`), deleted events and "free" (transparent) events are handled.
- DST is handled: local wall-clock times are resolved to UTC instants, and times that don't exist (the spring-forward gap) are skipped.
- Only start times and labels reach the public site. Event titles and descriptions are never stored.
- **Atomic hold:** creating a booking locks the resource row with `SELECT … FOR UPDATE` and re-checks overlap inside the transaction. Two customers can't reserve overlapping times for the same resource, even when services have different durations. This was verified with 8 parallel PHP processes.
- **Google recheck:** just before committing, the plugin queries Google `freeBusy` for the exact interval. If Google is unreachable, the booking is refused by default. The other setting is: use the cache if it synced within 15 minutes.
- Holds for online payments expire after the configured time (default 20 minutes).

### Payments: QuickBooks is authoritative
- Online payments use **QuickBooks-hosted invoice checkout**. The plugin creates the invoice with `BillEmail` and online card/ACH payment allowed, then gets `InvoiceLink` (`include=invoiceLink`, minorversion 75).
- **Returning from checkout proves nothing.** The status page polls the server, and the server changes state only after it fetches the **invoice and payment from QuickBooks**.
- **Webhooks:**
  - `intuit-signature` must equal base64 HMAC-SHA256 of the raw body, keyed with the verifier token, compared in constant time.
  - Both the **CloudEvents** format (Intuit's 2026 migration) and the legacy `eventNotifications` format are accepted. Events for other company realms are ignored.
  - Each event is stored once (dedupe key), and a coalesced job is queued per entity.
  - The job re-fetches the authoritative Payment and Invoice records, so duplicate and out-of-order deliveries are harmless.
- **Missed notifications:** a reconciliation job runs every 15 minutes.
  - It calls QuickBooks **Change Data Capture** (`/cdc`, up to 30 days back).
  - It sweeps open invoices.
  - Before any hold expires, its invoice is re-checked once.
- **Idempotency:**
  - Every create in QuickBooks uses a deterministic `requestid`.
  - Local invoice rows have `UNIQUE(booking_id, kind)`.
  - A `DocNumber` lookup recovers from crashes after QuickBooks has committed.
  - Emails are claimed in a `UNIQUE` notifications table.
  - Google events get deterministic IDs.
- **Manual on-site payments:**
  - Staff can click **Record on-site payment in QuickBooks** on the booking. This creates a QuickBooks Payment applied to the right invoice.
  - Or staff can enter the payment directly in QuickBooks. A webhook or CDC picks it up.
- **Late payments:**
  - If a payment arrives after the hold expired and the slot is now taken, the booking stays **expired**. The payment stays linked, the booking is flagged `late_payment_conflict`, staff and customer are emailed, and nothing is double-booked.
  - If the slot is still free, the plugin re-acquires it atomically and confirms the booking.
- Unpaid invoices from expired holds are **voided** after the configured delay (default 24 hours). Voiding stops the hosted link from accepting payment.

### Balance links, and what happens after they expire
- The link is a random 256-bit token. **Only its HMAC hash is stored.**
- Each visit checks that the link isn't revoked or expired, then fetches the **live invoice balance from QuickBooks**. A paid invoice shows a paid confirmation instead of offering another payment.
- Staff can **reissue** a link, which revokes the previous one, or **revoke** a link.
- **Verified limitation:** a QuickBooks-hosted invoice link has **no expiry of its own**. It stays payable until the invoice is paid or voided. Intuit support says invoice links stay active until the invoice is paid or voided, and only standalone payment links can expire. So a customer who already opened the hosted checkout **can still pay after the website link expires**. In the default **hosted** mode that is accepted on purpose: the money is genuinely owed, and the payment is applied to the correct invoice.
- **Strict cutoff mode** (Settings → Payments → *Strict cutoff*):
  - The balance invoice is created **without** online payment in QuickBooks, so there is no hosted link to reuse.
  - The card is tokenized **in the customer's browser** directly with Intuit's `/quickbooks/v4/payments/tokens` endpoint. Card fields have no `name` attributes and are never posted to WordPress.
  - The server re-validates the link and expiry under a per-invoice lock, fetches the live balance, and charges `/charges` with a deterministic `Request-Id`.
  - It then creates a QuickBooks Payment linked to the balance invoice (`TxnSource: IntuitPayment`, `CCTransId` = charge id). If that last step fails, a durable job retries it.
  - Card data and tokens never reach the database or the logs.

### Two-way Google sync
- **Website → Google:**
  - Confirmed bookings create an event with a deterministic ID and a private extended property (`qgb_booking_id`).
  - Reschedules patch the event. Cancellations delete it.
  - The stored **etag** recognises our own writes when they echo back, which prevents sync loops.
- **Google → website:**
  - Push notifications trigger an incremental sync (`syncToken`). A `410` triggers a full resync.
  - Channels are replaced before they expire, and a full re-sync runs daily.
- **Client moves a linked event:** the plugin validates the new time (future, no overlap with other bookings or busy events, buffers included).
  - If valid, it updates the booking and emails the customer.
  - If not, it **flags a conflict** and changes nothing. Staff can **accept** the Google time or **revert** the event.
- **Client deletes a linked event:** the booking is **never auto-cancelled**. It is flagged `calendar_event_deleted`, and payment and audit records are kept. Staff can cancel or restore the event.

### Admin
- **Bookings:** list and filters, plus a detail page with:
  - Booking status shown separately from payment status.
  - QuickBooks invoices and payments.
  - Review flags with one-click resolutions.
  - Reschedule, cancel and approve.
  - Record on-site payment.
  - Reissue or revoke the balance link.
  - The full audit log.
- **Integration Health:** connection status, last webhook, last CDC run, InvoiceLink capability, push channels, per-calendar sync state, failed jobs with **Retry**, and recent errors.
- **Permissions:** booking operations need `qgb_manage_bookings`. Settings, credentials and services need `manage_options`. Every action is nonce-protected and written to the audit log.

## 6. Tests

```
php tests/run.php            # all tests
php tests/run.php "option 1" # filter
```

- The suite loads WordPress against the site database but uses **isolated `wp_qgbtest_*` tables**. It restores every `qgb_*` option afterwards.
- It replaces all Google and Intuit HTTP calls with **in-process fakes** (`tests/fakes`). A test run can never reach a live API.
- It runs a **real 8-process concurrency race** against MySQL.
- On Local by Flywheel, run it with Local's PHP: Site → Open site shell → `php wp-content/plugins/qbo-gcal-booking/tests/run.php`.

## 7. Build the ZIP

```
php bin/build-zip.php   # → dist/qbo-gcal-booking-1.0.0.zip (tests and dev files excluded)
```

See `docs/ACCOUNTING.md` for the accounting assumptions and `docs/LAUNCH-CHECKLIST.md` for what must be connected and verified before launch.
