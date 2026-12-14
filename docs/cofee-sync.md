# Reconcile CoFee with Fees

CoFee remains the collector during the transition. The school portal keeps separate, dated comparisons for administrators. Importing never creates a child, changes group or plan assignments, posts a receipt, sends a reminder or modifies CoFee. Keep collecting a given bill in only one system. Review the child's CoFee history before starting local billing.

## Check students first

From **Fee settings → CoFee sync**, use **Check connected roster** when an authorised API connection is already configured. The school server reads the branch member list with GET requests. No child data is sent to CoFee. If the connection is unavailable or expired, use **Check file** with just the Members List export. Neither preview stores data. Compare member counts before interpreting unmatched children. The API may return a different subset of members or omit group names.

## First comparison

1. Apply migration 085 through the usual school migrator. Check **Fee settings → Public calculator rates & CoFee settings → Branch name in reports**. The name must match the CoFee branch. This is a single-school database. A new branch name starts separate history.
2. In CoFee open **Members → Export → Members List**. Select every group, including closed groups, and include members outside groups. Keep Name, Primary Number, Group and Admission Number. Total Due and Total Collected are optional lifetime fields. They do not determine financial-year totals.
3. Open **Branch Reports → Collection Report**. Use the same financial year beginning 1 April through the comparison date on all four exports. Select every group and Quick Collect. Leave Group by blank. Keep all columns or just the fields below. Export once for each filter in the table. Do not change the branch defaults.
4. Under **Fees → Fee settings → CoFee sync**, choose the five files, end date and optional control totals. Use the roster export count and compare with the CoFee dashboard twice for the same custom date range, first by Paid date and then by Link generated date. A difference between these two figures can arise from timing. Neither should be added to the other.
5. Preview and review. To retain the result, select the files again and choose **Save comparison**. The branch report can contain private child and payment details. Keep the inputs in an approved restricted location and never put them in the repository, website, public uploads folder or logs.

| Input filename for the daily job | Export or filter | Purpose |
|---|---|---|
| members.csv | Members List | Current groups, including members with no financial activity |
| paid.csv | Paid Date | Cash received in the period, including older invoices |
| due.csv | Due Date | Remaining amount once per invoice due in the period |
| generated.csv | Payment Link Generated Date | Links created in the period, including future dues |
| settled.csv | Settled Date | Settlement details, including receipts from earlier periods |

Each file may instead be a single-sheet, values-only .xlsx with PHP zip, XMLReader and SimpleXML. The first row must contain column labels. CSV must be UTF-8 and comma-delimited. Keep identifiers as text. Use a headers-only collection file only when the corresponding filter has no records. At least one collection file must contain data. The app accepts up to 8 MB per file and 15,000 rows per report, subject to PHP upload and memory limits.

Required collection columns are Name, Phone Number, Admission Number, Group Name, Currency, Total Amount, Amount Paid, Status, Invoice ID, Transaction ID, Remaining Amount, Branch Name, Paid On, Due On, Payment Link Generated Date and Settled On. Also include Paid Via, Type, Fee Head, UTR, Amount Paid Till Date and Total Amount Settled where available. The importer discards extra columns. Preserve INR amounts in rupees and the dates as shown in India.

## Checking exceptions

- A unique exact child name with the admission number can match an enrolled child. When the number is absent, the name and a parent phone must agree. The school wizard’s “Child - Guardian” format is recognised. Phone alone never identifies a child. Conflicting IDs, shared names with the same phone, multiple identities for one child, withdrawn students and report-only members require review.
- The member list gives current groups. The reports give historical activity. Neither proves that a new plan should start automatically. A school child without a confirmed match may already be among the unresolved records.
- A payment reference must agree on student, date and total across all split local CoFee payments. Missing references are a review queue, not a request for money. A refund, reversal, unsupported status, conflicting ID or inconsistent balance needs a source check. The displayed remaining amount covers invoices due in the period only. It may differ from the branch's overall outstanding amount.
- The comparison checks for missing date views, disappearing transaction IDs, invoices and roster identities, older exports and control total mismatches. Blocked comparisons can be previewed only. Re-export a consistent set and investigate changes before retrying. The report cannot infer completely omitted groups or members from files alone.
- Current snapshot history is private. Snapshots store names, identifiers, group labels, financial fields and matching results. They omit raw phone numbers, bank account numbers, addresses and birth dates. Database backups need the same protection as the originals.

## Daily operation

The job reads fresh reports. It does not log in to CoFee, copy an OTP or use browser credentials. Automated delivery of those reports requires a supported feed from CoFee. The existing enrolment client does not have a verified financial export endpoint.

Prepare a dated batch in a private directory outside the web root, for example `/private/cofee/2026-12-14/` with permissions 0700. Finish all five files in a staging directory and rename the directory to the date once complete. Use the branch name configured in the portal. The default date is today in Asia/Kolkata. A manual run without --apply is a preview.

```sh
php scripts/sync_cofee.php --inbox=/private/cofee --date=2026-12-14
php scripts/sync_cofee.php --inbox=/private/cofee --date=2026-12-14 --apply
```

Optional checks are --expect-members, --expect-paid and --expect-link. Amounts on the command line are rupees. JSON output amounts are integer paise. Exit 0 means no review items, 2 means check the comparison, and 1 means failure or a blocked comparison. A saved comparison can legitimately return 2. Review the action field. An identical rerun for the same date returns Already synced. Overlapping writers cannot run together. Older comparisons are retained.

Example cron after arranging daily report delivery and checking the server timezone

```cron
30 22 * * * /usr/local/bin/php /path/to/site/scripts/sync_cofee.php --inbox=/private/cofee --apply
```

Do not switch off CoFee until student identities, balances and receipts have been reconciled. When a child moves to school billing, use the agreed next unbilled period. There is no automatic transfer of outstanding balances.

## Verification

Run `php tests/cofee_sync_test.php` with PDO SQLite, mbstring and PHP zip for Excel coverage. Test a preview and repeat save in a disposable MariaDB school instance. Confirm the same source batch produces a single comparison and unchanged student, invoice and payment tables. Confirm actual export headers and date formats against a real report before enabling unattended operation.
