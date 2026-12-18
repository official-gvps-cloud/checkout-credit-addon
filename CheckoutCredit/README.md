# Checkout Credit 1.0.0

Standalone PNLCS addon for the early `InvoicePaid` event on new orders paid with
account credit. Tested against PNLCS 1.37.0 with MariaDB. No theme dependency,
schema changes, cron task, or edits to PNLCS are required.

Extract the archive into `modules/Addons` so `CheckoutCredit/CheckoutCreditModule.php`
exists. Activate **Checkout Credit** under Extensions. Restart long-running
workers and check the addon's status page. To revert, deactivate and restart workers.

The addon uses the PNLCS service provider convention. Only `OrderService` gets
a specialized invoice service. It records the credit amount requested by core
and lets the normal order flow finish linking the invoice, applying promotions
and screening the order. For a pending order with an unpaid invoice it then
hands that request to PNLCS's locked `applyCredit` implementation. PNLCS
handles payment, manual approval rules, provisioning and retries as usual.
The addon does not reconcile old orders or start queue workers.

Keep this directory when updating PNLCS. Check the status page and test a
credit checkout in staging after upgrades. Other providers replacing either
service can conflict; this addon skips registration if either is already bound.
If upstream fixes checkout, test without this addon before retiring it.

## Regression checks

`tests/checkout.php` is a CLI integration test for an isolated disposable
MariaDB copy of the PNLCS schema with client 1, Panelica product 1, currencies,
pricing and product groups. Use a database named `checkout_` followed by ten
lowercase hex characters, with a dedicated database user of the same name.
Enable only this addon and leave servers, jobs and orders empty. Run from the
PNLCS root with the scratch database credentials in the environment and
`php modules/Addons/CheckoutCredit/tests/checkout.php`. The test changes fixture
data. Discard the database afterwards. No browser or Panelica connection is needed.
