# Fee plans and calendar

## Rollout

1. Test against a disposable database. For a school upgrading from 083, cPanel runs the private fee preflight before copying files. The preflight saves the eight existing fee tables to `before-fee-plans.sql` under that release’s private log directory. Protect the backup like the database itself. It contains receipt links and private financial data. Restore only to an isolated database for reconciliation.
2. The first upgrade applies migration 084, creates the catalogue and checks the defaults and original ledger rows inside the import transaction. The system import has no human actor. A failed check stops the release before the application copy. Subsequent releases skip the import when the catalogue already has versions.
3. On a fresh installation run the schema migrator through 084. An administrator can open **Fees → Fee settings → Import rate cards** or run `php scripts/import_fee_plans.php <admin-id>` against the configured database. Repeating the import leaves existing versions untouched.
4. Review School rates, the Parent Fee Guide and each custom card under both schedules. The import treats the actual quarterly amount as fixed and stores the independent monthly total. School rates are the initial default for each programme. The import date of 1 January 2000 supports legacy joining dates. Public calculator and CoFee prices remain separate.
5. Reconcile the same financial totals. Verify an existing child, an old receipt and a first bill without submitting it. Import creates catalogue data only. A previously saved setup draft must be reviewed against an eligible published version.

Before any new assignments or corrections, reverting the code leaves the additive tables in place. Once new agreements or corrections exist, keep a compatible reader and fix forward. Older code cannot interpret the new schedules and invoice adjustments. Never restore over newer receipts or payments.

## Daily workflows

- Create or duplicate a plan. Set a programme, schedule, effective date, items and rules. Choose a fixed quarterly amount or three times a base rate. The separate monthly tuition alternative stays independent.
- Bind optional daycare items to supported weekday slots or half-day and full-day bookings. A per-use item without a calendar slot is recorded explicitly from the child account. Select one tuition frequency, one weekday slot and any extras.
- Publish after checking the rate preview. A saved draft never replaces a published version. Version history includes the author, date, revision, changed items and full schedule. Archiving excludes a plan from new assignments.
- Staff with Fees and Students access can propose an assignment. An administrator reviews and confirms it. Confirming and scheduling do not issue invoices. Use Issue or Collect separately. Existing children retain their snapshots, including after future publication.
- A scheduled switch starts on the first day of a future unbilled period within one year. Resolve overlaps with issued charges, care bookings and pending adjustments first. Annual renewals retain the original anniversary. One-time joining charges never repeat at a switch.
- Under Children, select a month to inspect attendance and charges. Administrators can select dates as context for a parent-requested adjustment. Staff must choose a charge and enter an approval reason. Attendance alone never changes fees. Correcting an issued amount adds a signed delta linked to the invoice and event. Reports show net billed values. The ledger also shows the original and adjustment. Refunds record funds already returned.

## Verification

Use a local school database with migrations through 084 for the transaction tests. These tests refuse other database hosts.

```sh
php tests/fee_plan_versions_test.php
php tests/fee_plan_versions_test.php --local-db
php tests/fee_accounts_test.php --local-db
php tests/student_overview_test.php
php tests/student_overview_test.php --local-db
python3 .github/scripts/test_deployment.py
```
