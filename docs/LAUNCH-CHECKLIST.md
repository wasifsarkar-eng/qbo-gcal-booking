# Launch checklist

These steps need real accounts, so they could **not** be done or verified in local development. The local results are listed at the bottom, so it's clear what was verified and how.

## A. Client accounts and access
- [ ] **Intuit developer app** with the scopes `com.intuit.quickbooks.accounting` and `com.intuit.quickbooks.payment`.
  - Production keys need Intuit's app assessment (the production questionnaire).
- [ ] **QuickBooks Online company** with **QuickBooks Payments** active, and online credit card (and optionally ACH) invoice payments enabled.
- [ ] **QuickBooks service item(s)** for each bookable service, with the correct price, income account and taxable flag. Note each item's Id.
- [ ] **Sales tax:** the QuickBooks tax setup (automated sales tax, or a tax code Id) and the accountant's sign-off on `docs/ACCOUNTING.md`.
- [ ] **Google Cloud project:**
  - Calendar API enabled.
  - OAuth client of type "Web application".
  - Consent screen **published to production**. In "Testing" mode, refresh tokens expire after 7 days.
- [ ] **Google calendars** chosen:
  - the booking calendar,
  - the conflict calendars (calendars that are only shared need at least "See all event details" or free/busy access),
  - optionally a dedicated Bookable Slots calendar.
- [ ] **Public HTTPS domain** for webhooks and push notifications, plus a **system cron** that runs every minute (see README §2).
- [ ] `QGB_ENCRYPTION_KEY` and the credential constants in `wp-config.php`. Keep `wp-config.php` out of version control.
- [ ] **Outgoing email:** SMTP or a transactional email service, so confirmations and balance links get delivered.

## B. Sandbox verification (do these before switching to production)
Use **Bookings → Integration Health** and a sandbox company:
1. [ ] **Capability test.** Click *Run QuickBooks sandbox capability test*. Expect: create OK, **InvoiceLink available**, send OK, void OK.
2. [ ] **$150 service with a $40 deposit**, for each of the four options:
   - [ ] Deposit online. Pay $40 on the hosted page. Within seconds the booking shows **confirmed / deposit_paid**, a $110 balance invoice exists, and a balance link email arrives. Pay $110 from the link, and the booking shows **paid**.
   - [ ] Deposit online with balance on-site. After the deposit is paid, the booking is **confirmed**. Click *Record on-site payment* for $110, and the booking is **paid** with the payment applied to the `-B` invoice in QuickBooks.
   - [ ] Repeat the on-site case, but receive the payment **directly in QuickBooks**. The booking becomes **paid** via webhook, or via CDC within 15 minutes.
   - [ ] Pay in full online. Pay $150, and the booking is **confirmed / paid**.
   - [ ] Pay in full on-site. The booking is **confirmed / unpaid** with $150 due. Turn on *Require staff approval*, and new bookings become **pending_approval** until approved.
3. [ ] **Webhooks.** In Integration Health, "Last webhook" updates. In the Intuit portal, use "Resend" (duplicate delivery) and check that there is still only one confirmation email.
4. [ ] **Hosted link after expiry (verify against your account).** Open a hosted balance checkout. Then expire the website link (set *Balance link lifetime* to 1 hour, or click *Revoke link*) and try to pay on the already-open QuickBooks page.
   - Expected, per Intuit: **the QuickBooks page still accepts payment** until the invoice is paid or voided.
   - If the client needs a hard cutoff, switch to **Strict cutoff**, then:
   - [ ] Pay the balance by card on the website before expiry. In QuickBooks, the Payment is applied to the `-B` invoice with the card charge attached.
   - [ ] After expiry, the page refuses, and no charge appears in the QuickBooks Payments sandbox.
   - [ ] Confirm the sandbox Payment shows `TxnSource=IntuitPayment` linked to the charge, and that it reconciles against the merchant deposit. The exact field behaviour should be confirmed with Intuit for your merchant account.
5. [ ] **Google:**
   - Add a busy event on a conflict calendar, and the website time disappears.
   - Delete it, and the time comes back.
   - Add a Bookable Slots event, and new time appears.
   - Move a booked event to a free time, and the website updates and the customer is emailed.
   - Move it onto another booking, and the booking is flagged and the website is unchanged.
   - Delete a paid booking event, and the booking is flagged while payments stay intact.
6. [ ] **Push notifications.** Health shows the active channels. Edit an event, and the website updates within seconds.
7. [ ] **Late payment.** Set the hold to 5 minutes. Start a deposit booking, wait for the hold to expire, book the same slot as a different customer, then pay the first invoice. The first booking is flagged `late_payment_conflict` and the payment is linked.

## C. Go live
- [ ] Set `QGB_QBO_ENVIRONMENT` to `production`. Enter the production keys and the production webhook verifier. Reconnect QuickBooks.
- [ ] Re-link the services to the **production** item Ids, and click *Sync price*.
- [ ] Make one low-value real booking and refund it in QuickBooks.

## Local verification (this workspace)
- **Automated suite:** `php tests/run.php` runs 27 tests against MySQL 8 in isolated tables, with **fake** Google and Intuit HTTP servers. It covers:
  - all four payment options for the $150/$40/$110 case,
  - Google → website availability,
  - website → Google events,
  - calendar reschedules and deletions,
  - an 8-process concurrent booking race,
  - duplicate, forged, legacy-format and out-of-order webhooks,
  - expired, revoked and tampered links,
  - late payments, missed webhooks (CDC), the strict-cutoff charge flow, retries after a timeout once QuickBooks has committed, and payment reversal.
- **HTTP smoke test** through Local's Apache (HTTPS): booking page render, services/slots endpoints, an on-site booking created end to end with its email delivered to Mailpit, forged webhook → 401, forged Google push → 404, OAuth callback without state → refused.
- **Not verified locally:** real Intuit or Google responses, InvoiceLink availability on the client's merchant account, hosted-checkout behaviour after website link expiry, or Payments API charge linking. These need the sandbox steps in section B.
