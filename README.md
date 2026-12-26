# Checkout Credit 1.0.2

Standalone PNLCS addon for the early `InvoicePaid` event on new orders paid with
account credit. Tested against PNLCS 1.40.0 with MariaDB; compatible with
PNLCS 1.38.0. No theme dependency, schema changes, cron task, or edits to
PNLCS are required.

Extract the archive into `modules/Addons` so `CheckoutCredit/CheckoutCreditModule.php`
exists. Activate **Checkout Credit** under Extensions. Restart long-running
workers and check the addon's status page. To revert, deactivate and restart workers.

The addon uses the PNLCS service provider convention. Only `OrderService` gets
a specialized invoice service. The deferred amount is scoped to one checkout:
`processOrder` clones the invoice service, so a reused order service or a
nested checkout cannot settle another order's request. For a pending order
whose unpaid invoice belongs to the client, the addon hands the recorded
amount to PNLCS's locked `applyCredit` implementation. PNLCS caps the debit at
the invoice balance and the client's available credit, and dispatches
`InvoicePaid` once the invoice is covered; after that the deferred credit is
consumed, so settling the same invoice again is a no-op.

Every settlement decision is logged through Laravel's logger. Each skipped path
(order not pending, missing invoice, invoice not unpaid, client mismatch) is
recorded with order/invoice/client context at info or warning level. A
settlement failure is logged with the same context and rethrown: the payment
may have committed before the error, so a failed settlement is never silently
swallowed. An `InvoicePaid` listener can still throw after the payment: the
invoice is already paid at that point, the exception surfaces to the checkout
caller, and it is logged. Review the order before retrying. PNLCS handles
payment, manual approval rules, provisioning and retries as usual. Core may
provision products configured for setup on order before payment. The addon
does not reconcile old orders or start queue workers.

Keep this directory when updating PNLCS. Check the status page and test a
credit checkout in staging after upgrades. Other providers replacing either
service can conflict; this addon skips registration if either is already bound.
If upstream fixes checkout, test without this addon before retiring it.

## Regression checks

`tests/checkout.php` is a CLI integration test for an isolated disposable
MariaDB copy of the PNLCS schema with client 1, Panelica product 1, currencies,
pricing and product groups. Use a database named `checkout_` followed by ten
lowercase hex characters, with a dedicated database user of the same name.
Enable only this addon and leave servers, jobs, orders and failed_jobs empty.
Run from the PNLCS root with the scratch database credentials in the
environment and `php modules/Addons/CheckoutCredit/tests/checkout.php`. The
test changes fixture data. Discard the database afterwards. No browser or
Panelica connection is needed.

The harness covers full, partial and ordinary payments, manual approval,
provisioning failure and a fraud hold. It also exercises a fraud hold without
deferred credit (no settlement decision is logged), a duplicate settle (the
credit is applied once and the second settle is a no-op), a skipped status
(settling an already-paid invoice is logged and changes nothing) and a listener
failure (the invoice stays paid, the exception surfaces and is logged). Pass
`--stock` to assert the addon leaves the stock service bindings untouched and
run the six checkout cases against stock core services instead. Stock core
applies account credit inside invoice creation, before the order is linked to
the invoice and before fraud screening; in that mode the cases expect stock's
own early `InvoicePaid` behaviour. The no-deferred, duplicate, skipped-status
and listener-exception cases are skipped in `--stock` mode because they need
the addon binding.

## Changelog

### 1.0.2 - 2026-12-26

- Test harness: the six checkout cases that `tests/checkout.php --stock` runs against stock core services now expect stock's own behaviour instead of the addon's, so `--stock` passes: stock applies account credit inside invoice creation, before the order is linked to the invoice and screened, so the early `InvoicePaid` fires (the 'Paid too early' guard is relaxed for stock only and early payments are counted), the early payment advances the new service's due date a cycle (2027-02-18), and full-credit full/manual/failure orders stay pending with no provisioning. The four extended cases (no-deferred, duplicate, skipped-status, listener-exception) stay skipped in `--stock` because they need the addon binding, and the header and this README now count them correctly. Settlement behaviour is unchanged; the only production-code change is the version string.
- Documentation: this README now states tested against PNLCS 1.40.0 with MariaDB; compatible with PNLCS 1.38.0, and describes the `--stock` mode as it actually behaves.
- Verified on PNLCS 1.40.0 (separate install: every suite, the checkout harness and two browser passes) and on 1.38.0 (every suite). No security fixes in this release.
