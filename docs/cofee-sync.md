# Reconcile CoFee with Fees

CoFee remains the collector during the transition. The school portal keeps separate, dated comparisons for administrators. Importing never creates a child, changes group or plan assignments, posts a receipt, sends a reminder or modifies CoFee. Keep collecting a given bill in only one system. Review the child's CoFee history before starting local billing.

## Check students first

Only active memberships in **Yearly 2026–2027**, **Aftercare 26–27** and **Joining Group 2026–27** are in scope. Select **CoFee → Groups → [group] → Members → Export → Active members** for each group. Include **Group**, **Admission Number** and **Status** with **Name** and **Primary Number**. The branch Members List alone cannot establish which memberships are active.

In **Fee settings → CoFee sync**, select the three files together and choose **Check matches**. A combined sheet also works if each row represents one membership. Verify each count against that group's active count in CoFee. Overlapping groups count once per identity in the unique total. A payment is included only when the child has an active membership in its exact group. The importer accepts hyphen and dash variants. It stops if any group has no active members, a status is unclear, or a group file contains a different group outside this list.

**Check connected roster** is available when an authorised API connection is configured. It makes read-only requests and requires explicit membership flags for each selected group. If these are unavailable, use the three exports. Neither preview stores data.

## First comparison

1. Apply migration 085 through the usual school migrator. Check **Fee settings → Public calculator rates & CoFee settings → Branch name in reports**. The name must match the CoFee branch. This is a single-school database. A new branch name starts separate history.
2. Check the three group rosters as above.
3. Open **Branch Reports → Collection Report**. Select just the same three groups. Exclude Quick Collect. Leave Group by blank. Keep all columns. Export once for each filter below from 1 April through the same comparison date. Do not change branch defaults.
4. Under **Fees → Fee settings → CoFee sync**, select the three roster files, four reports, end date and optional control totals. Use the number of unique active identities and the paid-date and link-date amounts for those active memberships only. Branch-wide and lifetime totals may include inactive or unrelated members. Do not sum the two date views.
5. Preview and review. To retain the result, select the files again and choose **Save comparison**. The branch report can contain private child and payment details. Keep the inputs in an approved restricted location and never put them in the repository, website, public uploads folder or logs.

| Input filename for the daily job | Export or filter | Purpose |
|---|---|---|
| yearly.csv | Yearly 2026–2027 members | Group and Status required |
| aftercare.csv | Aftercare 26–27 members | Group and Status required |
| joining.csv | Joining Group 2026–27 members | Group and Status required |
| paid.csv | Paid Date | Cash received in the period, including older invoices |
| due.csv | Due Date | Remaining amount once per invoice due in the period |
| generated.csv | Payment Link Generated Date | Links created in the period, including future dues |
| settled.csv | Settled Date | Settlement details, including receipts from earlier periods |

Each file may instead be a single-sheet, values-only .xlsx with PHP zip, XMLReader and SimpleXML. The first row must contain column labels. CSV must be UTF-8 and comma-delimited. Keep identifiers as text. Use a headers-only collection file only when the corresponding filter has no records. At least one collection file must contain data. The app accepts up to 8 MB per file and 15,000 rows per report, subject to PHP upload and memory limits.

Required collection columns are Name, Phone Number, Admission Number, Group Name, Currency, Total Amount, Amount Paid, Status, Invoice ID, Transaction ID, Remaining Amount, Branch Name, Paid On, Due On, Payment Link Generated Date and Settled On. Also include Paid Via, Type, Fee Head, UTR, Amount Paid Till Date and Total Amount Settled where available. The importer discards extra columns. Preserve INR amounts in rupees and the dates as shown in India.

## Checking exceptions

- A unique exact child name with the admission number can match an enrolled child. When the number is absent, the name and a parent phone must agree. The school wizard’s “Child - Guardian” format is recognised. Phone alone never identifies a child. Conflicting IDs, shared names with the same phone, and multiple identities for one child require review. Only active, enrolled children are candidates. Inactive memberships and report-only identities are excluded from the saved details. Compare the excluded counts against your source files.
- The member list gives current groups. The reports give historical activity. Neither proves that a new plan should start automatically. A school child without a confirmed match may already be among the unresolved records.
- A payment reference must agree on student, date and total across all split local CoFee payments. Missing references are a review queue, not a request for money. A refund, reversal, unsupported status, conflicting ID or inconsistent balance needs a source check. The displayed remaining amount covers invoices due in the period only. It may differ from the branch's overall outstanding amount.
- If a membership disappears, re-export that group with **All members** and **Status** to confirm the deactivation. Only active rows will enter the comparison. Earlier snapshots are preserved. The comparison checks for missing date views, disappearing transaction IDs, invoices and roster identities, older exports and control total mismatches. Blocked comparisons can be previewed only. Re-export a consistent set and investigate changes before retrying. The report cannot infer completely omitted groups or members from files alone.
- Current snapshot history is private. Snapshots store names, identifiers, group labels, financial fields and matching results. They omit raw phone numbers, bank account numbers, addresses and birth dates. Database backups need the same protection as the originals.

## Daily operation

The job reads fresh reports. It does not log in to CoFee, copy an OTP or use browser credentials. Automated delivery of those reports requires a supported feed from CoFee. The existing enrolment client does not have a verified financial export endpoint.

Prepare a dated batch in a private directory outside the web root, for example `/private/cofee/2026-12-14/` with permissions 0700. Finish all seven files in a staging directory and rename the directory to the date once complete. Use the branch name configured in the portal. The default date is today in Asia/Kolkata. A manual run without --apply is a preview.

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

## Payment comparison from a 13-column export

Use **Import payments from one Collection Report** with one combined active roster and the shorter CoFee payment CSV or workbook. You can also paste CSV including the header. Verify branch, currency (INR), date range, group counts and received total before saving. This format lacks branch and currency identifiers. The daily CLI accepts `--collections-only` with the three group rosters and `collections.csv` or `collections.xlsx` in the dated folder. Use `--expect-paid` to check the active payment total.

Keep Group and Quick Collect payments with an explicit selected group. The report name must match exactly one roster name in that group after case and whitespace normalization. The separate school match still requires corroboration from the roster. Excluded identities do not enter the comparison. Use the full report when two members could share a name.

The importer combines distinct fee heads for one transaction and retains each amount in paise. Identical lines count once. A shared UTR alone never merges transactions. Conflicting items or transaction details block the batch. Review repeated lines against the original invoices. A zero-value Not Paid request provides no balance information. The payments-only history is separate from full financial-year comparisons. Never add separate snapshots together.

### Reviewed links for Collection Reports

In the admin payment import, optionally add **Reviewed child** and **Match basis** to the roster. Repeat the same review for every active membership of that identity. Leave both cells blank for standard matching. Check **Apply reviewed student links** and preview before saving.

* Use the exact enrolled school name and `phone` for a reviewed parent alias with a unique matching parent number.
* Use `confirmed` only after independently checking a particular child, such as a sibling sharing a family number. Conflicting school identifiers and overlapping aliases in a group block the import.
* Future Collection Reports revalidate saved reviews for unchanged identities in the same branch and financial year. The standard roster check and full reports remain independent.

Fees → View linked children shows the latest saved Collection Report for the current financial year to admins. Search school or CoFee names and filter by group. Amounts on this page include all groups for each child. Open a child for the breakdown. These records do not update enrolment, billing, receipts, reminders or balances.

### Main Fees views

The admin overview reads the latest saved Collection Report for the current branch and financial year. Its payment total includes the review queue. Opening a linked child shows the enrolled child's transactions even before billing begins. The Collections and Calendar views use payment dates. A coverage date cannot be inferred from a payment date. Unlinked transactions remain searchable in Collections and never enter child accounts. School receipts, open invoices and refunds retain their own ledger totals. Do not add those totals to CoFee receipts.

Payment patterns group each linked child once per Yearly or Aftercare group, by the amount paid on the most distinct dates, using the most recent amount to resolve ties. Where Yearly has no payment, the report also checks explicitly labelled Annual Fee items in Joining. Patterns do not set prices, generate bills, assign periods or create bookings.

### Financial year and scheduled requests

For the combined active roster, keep one row per membership. Optional columns are **School start**, **Fee cycle** (monthly, quarterly, annual, occasional or per use), **Reference fee** in rupees, **Fee basis** (CoFee, observed or confirmed), **Coverage from**, **Coverage through**, **Next installment amount**, **Next request date**, **Total pending** (or **Total due**), **Review month** (first day of month) and **Estimated fee**. Use ISO dates or day/month/year. Keep a zero instalment when no amount is scheduled. The next request is different from the pending amount, which can include several future periods.

The financial year starts on 1 April. The school start and coverage are stored separately from payment dates. A later import without schedule columns carries forward previous details for the same identity, group and child, with the previous reporting date. Refresh the group details for a new as-of date to include them in request totals. These fields never issue charges or affect the ledger.

Use **Coverage transaction** with both coverage dates to tie a roster period to one verified transaction in the same membership. For a late or advance payment, open the child’s payment history, expand its receipt and save the service dates. Clearing both makes the period unknown. Each correction appends a version under the administrator’s ID. It takes precedence over the roster on repeat imports while the receipt and child match. The original receipt date, amount, next request and school ledger are unchanged. A changed period suppresses any estimate based on its old dates.

For an annual Yearly schedule with a school start, a positive reference fee and zero pending, Fees compares the child's verified Joining **Annual Fee** lines against the reference in paise. An exact match displays twelve months of school tuition from the school start and a renewal review. A manual period, conflicting request or review stops this automatic allocation. Kit, renewal and care amounts stay separate. April carries over the remaining coverage for enrolled children without bringing forward the old receipts or creating invoices.
