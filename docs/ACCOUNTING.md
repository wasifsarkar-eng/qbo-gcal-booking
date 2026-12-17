# Accounting assumptions

Have your accountant confirm these before launch.

## Source of truth
- **QuickBooks Online is authoritative** for customers, invoices, payments, receipts and balances.
- The website keeps *copies* of invoice totals and balances, refreshed from QuickBooks. It never computes "paid" from anything the browser says.
- The website's own pricing (the quote shown before booking) is computed server-side from:
  - the QuickBooks **service item's UnitPrice** (synced into the service), and
  - the configured QuickBooks **tax code** rates.
- **The plugin never deletes payments.** It voids invoices only when QuickBooks confirms nothing was paid on them.

## Customers
- QuickBooks customers are matched by primary email address, or created if no match exists.
- The DisplayName is `Name (email)`, so it stays unique.

## Invoice structure

| Payment option | Invoices | Online payable in QuickBooks |
|---|---|---|
| Deposit online + balance online | `BK…-D` deposit, then `BK…-B` balance (created after the deposit is verified) | Deposit yes. Balance yes in hosted mode, **no** in strict-cutoff mode (charged via the Payments API instead). |
| Deposit online + balance on-site | `BK…-D` deposit, then `BK…-B` balance | Deposit yes. Balance no (staff collect it). |
| Pay in full online | `BK…-F` single invoice | Yes |
| Pay in full on-site | `BK…-F` single invoice | No |

- All invoices for a booking share its reference (`BKxxxxxxxxxx`) in `DocNumber`, `PrivateNote` and the customer memo. Split invoices also name their sibling invoice in `PrivateNote`.
- Each invoice has **one line**: the booking's service item, Qty 1, with the deposit or balance portion as the amount, and the appointment date as `ServiceDate`.
  - The deposit and balance invoices use the **same item and the same tax code**, so revenue goes to the same income account and gets the same tax treatment as a single invoice would.
- Reference example (no tax): service $150.00 → deposit invoice $40.00 + balance invoice $110.00 = $150.00.

## Why the deposit is not a "Deposit" liability
- The deposit is invoiced as part of the service sale, using the same item. It is **not** recorded as an unearned-revenue/customer-deposit liability, and not as a QuickBooks "Deposit" transaction.
- Under cash-basis reporting, revenue is recognised when each invoice is paid. Under accrual, it is recognised on each invoice date.
- If the business needs deferred revenue until the appointment date, map the deposit to a separate liability item instead. Ask your accountant; this is a configuration change, not a code change.

## Tax
- Prices are **tax-exclusive**. Tax for the whole booking is computed once on the full price, `round(price × rate)`, and then allocated:
  - **Exclusive deposit mode (default):** the $40 is the pre-tax portion. Deposit tax = `round(40 × rate)`. Balance tax = total tax − deposit tax.
  - **Inclusive deposit mode:** the customer is charged exactly $40, tax included. Deposit tax = `round(40 × rate / (1 + rate))`, and deposit net = 40 − deposit tax.
  - In both modes: deposit net + balance net = price, and deposit tax + balance tax = single-invoice tax, **to the cent**. The tests cover this for several rates.
- Example at 8.25%, exclusive mode: total $162.38. Deposit $43.30 ($40 + $3.30). Balance $119.08 ($110 + $9.08).
- **QuickBooks computes the actual tax on each invoice** (US automated sales tax or the configured tax code). Because rounding happens per invoice, QuickBooks' deposit and balance tax can differ from the website's allocation by $0.01.
  - When that happens, the booking is flagged `qbo_total_mismatch_*`.
  - **QuickBooks' amounts are used** for the balance due and for payment status. The customer is never charged an amount QuickBooks doesn't show.
- The "Fixed rate" tax mode exists only for development and testing. It does not change how QuickBooks taxes invoices.

## Payments
- **Hosted checkout and staff-entered payments** are QuickBooks `Payment` records applied to the specific invoice (`LinkedTxn` type `Invoice`).
- **Strict-mode card charges** go through the QuickBooks Payments API. Each is then recorded as a `Payment` against the balance invoice, with `TxnSource = IntuitPayment` and `CCTransId = charge id`, so QuickBooks can match it to the merchant deposit.
- The deposit-to account defaults to Undeposited Funds unless "Deposit-to account Id" is set.
- **Refunds** are done by staff in QuickBooks. When a cancelled booking has payments, the plugin flags it `refund_review`.
- If a payment is deleted or voided in QuickBooks, the website's paid amount drops and the booking is flagged `payment_reversed`.

## Expired holds and void policy
- If a hold expires before payment, the unpaid deposit or full invoice is **voided** after `unpaid_invoice_void_hours` (default 24). Voiding stops the hosted link from accepting money.
- A payment that arrives before the void is a **late payment**:
  - It stays linked to its invoice.
  - The booking is confirmed if the slot is still free.
  - Otherwise the booking is flagged so staff can rebook or refund.
- Partially paid invoices are never voided.
