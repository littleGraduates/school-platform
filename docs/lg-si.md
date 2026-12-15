# LG SI · Little Graduates Smart Intelligence

## Discovery and technical plan

### Existing application

The school platform serves PHP pages on cPanel with MySQL or MariaDB through PDO. The shared header, footer, app drawer, Plus Jakarta Sans, pink accent, local logo and plain JS support mobile and desktop. The separate Flutter app uses bearer tokens under api/v1 and an allowlisted session bridge. LG SI will use staff web sessions. The public parent form and assessment links stay separate.

includes/auth.php refreshes active users, roles and modules on each request. The ordinary module gate admits admins automatically. A separate positive grant is essential here. admin.php manages users. students/view.php, includes/class_attendance.php and includes/student_overview.php use students.teacher_id, grade, active enrolment and module access. student_parents holds family contacts. LG SI has no need to query those contacts. The admissions form captures photo_consent with yes, no and unknown states. General consent_given can also record a refusal.

Weekly plans already use ISO weeks. Assessment, observations and skill indicators remain the source of academic records. No general child occasion table was found. Existing fee events belong to the ledger. Existing staff notifications may send email. WACRM, Postiz, Drive, task attachments, survey and materials uploads have different purposes and audiences. No AI generation client was found. The student photo endpoint permits broader staff access and caches responses. The local PHP container has cURL, mbstring and fileinfo but lacks GD.

### Dependencies and implementation sequence

1. Add isolated tables through migration 089. Default deny all users. Admins manage grants through Users & access. Only explicitly granted school admins manage LG SI settings. Require active enrolment and a student or Montessori module for student context. Restrict staff to assigned students across views, writes, history and binary responses. Check again on each request. Audit changes without saving prompts in logs.
2. Add a staff workspace to the existing navigation. Use session authentication, CSRF, no-store, escaped HTML and local JS. Handle disabled modules and offline generation without affecting the school shell.
3. Build a text-only backend adapter. Use an environment key, fixed HTTPS provider, short timeout, no tools, structured instructions per task, delimited untrusted data and no automatic attachments. Exclude student records and names from provider inputs. Require teacher review of free text, redact identifiers, use placeholders, limit length and reserve quota under lock. Track counts, token use, estimated costs and safe error labels. Test the contract locally. Live quality needs approved provider credentials and a privacy review.
4. Add Message Studio, languages, templates, revision actions and editable private drafts. Require approval before copy. No send action. Keep history scoped to its author and recheck the student.
5. Compose posters in the browser with the local school logo and approved layouts. No external image service or photo analysis. Use authenticated profile photos only with explicit consent. Save approved output privately. Support editing, preview and controlled download.
6. Add weekly multi-photo upload with explicit consent and approval, date and grade filters, missing counts and activity-based writing. Validate image format and size. Keep bounded binary objects in a private database table, outside public URLs. Enforce expiry on read and provide deletion and cleanup. Recheck consent even for prior photos. Storage needs monitoring as the collection grows.
7. Attach student events to profiles. Derive birthdays each year from DOB. Deduplicate dated occasions. Use local in-app reminders so email preferences cannot trigger accidental sharing. Link approved messages and media by the same student.
8. Add independent academic writing tasks with explicit teacher evidence. Never diagnose, update assessment scores or infer from photos. Run final cross-role, privacy, AI failure, migration, regression and responsive checks.

### Release and recovery

Work on a local branch. No release without explicit approval. Test against development data only. Use a database backup before production migration. Add tables with indexed student, owner, date and status lookups. Keep original student and staff data unchanged. Disable features or revoke access immediately to stop new use. Roll back code first. Export LG SI records privately before any table removal. Keep rollback scripts outside automatic migrations.

Potential risks include unverified consent, hand-entered identifiers, mistaken translations, image storage growth, concurrent quota use, stale approvals and unwanted publication. Require manual review. Do not enable a provider until the school has confirmed acceptable data handling, pricing and retention.

## Configuration for a review environment

Apply sql/migrate_089_lg_si.sql through the normal migration runner in an isolated review database. It adds six tables, with one settings row and no permissions. There are no credentials or student records in the migration.

- In Users & access open LG SI access. Give a designated school administrator LG SI access and LG SI settings explicitly. Assign only the studios each reviewer needs. A teacher needs an existing student or Montessori module and a teacher assignment for student context.
- Open LG SI settings, review the school name, accent colour and logo preview, approve layouts and set limits. The logo is the application's local assets/img/logo.png. Replace it through the existing asset release process if necessary. No poster designs start approved.
- Text generation uses the OpenAI chat completions endpoint with gpt-4.1-mini and storage disabled. Use a restricted project key with write access to Chat Completions. Set LG_SI_OPENAI_KEY_FILE to the absolute path of a private file outside the web root, readable only by the service account. The excluded includes/config.php also supports lg_si.openai_key_file. A direct LG_SI_OPENAI_KEY or lg_si.openai_key takes precedence. Use separate development and production credentials. When required by a managed network, LG_SI_HTTPS_PROXY and LG_SI_CA_FILE apply only to the provider connection. Keep TLS verification enabled. Optional LG_SI_INPUT_USD_PER_MILLION and LG_SI_OUTPUT_USD_PER_MILLION use the school's contracted pricing. Default daily limit is 20 attempts per user. Set zero to disable requests. Never expose an installed key to client code, test fixtures, version control or chat.
- Only after the school accepts provider privacy terms, test with synthetic notes. A bilingual reviewer should check translations, accuracy, tone and missing information. Confirm service retention separately. Turning off response storage does not independently guarantee zero retention. Only reviewed text is submitted. Redaction is a precaution and cannot catch every handwritten identifier.
- Schedule php scripts/lg_si_cleanup.php daily from the deployment directory after release approval. Read access expires independently of the cleanup job. The default retention period is 90 days. Private binaries increase database and backup sizes. Include both in storage, recovery and deletion reviews.
- Calendar and weekly reminders appear within LG SI. Staff review and copy approved text manually. No family recipient, automatic WhatsApp, public poster endpoint, AI photo processing, diagnosis or assessment write is configured. Browser keyboard dictation may use a device service, so follow school device policy.
- For rollback disable access, stop cleanup and restore the previous code revision. Keep the optional tables until the school authorises disposal. After a verified private backup, the dependency order for removal is lg_si_events, lg_si_media, lg_si_drafts, lg_si_log, lg_si_permissions, lg_si_settings. No automatic down migration runs.

### Repeatable tests

Run php tests/lg_si_test.php and node --check assets/js/lg-si.js. In the local lg-dev-db container setup after migration run php tests/integration/lg_si.php. This uses temporary tables. For the offline provider contract run the following with PHP cURL installed.

```sh
php -d disable_functions=curl_init,curl_setopt_array,curl_exec,curl_getinfo tests/integration/lg_si_transport.php
```

Use separate synthetic administrator, assigned teacher and unrelated staff sessions for browser acceptance. Try the same private URL before and after permission and consent changes. Confirm that draft text is escaped and author-scoped, and uploads require consent, approval and a permitted student. Verify layout widths, event duplicates, disabled modules, weekly counts, download checks, failed generation and history. Never use production sessions or real student photos for these tests.

## First production release

The school authorised LG SI for all currently active school admins. After migration, the cPanel script records that cohort once with explicit grants for each feature and a system audit entry. Later deployments preserve revocations. New admins need individual grants. A demoted admin with the settings grant is blocked until explicitly reassigned. The access screen remains part of the existing school administration panel.

For initial configuration on the school host, an authorised admin may use the isolated HTTPS form in LG SI settings. It accepts a restricted project credential once and makes a synthetic request. The private destination is $HOME/.lg-si/openai outside the web root. Rotate through the hosting account or server configuration. Keep the directory at mode 0700 and the file at 0600. Never enter the key in the message editor.

## Demonstrating LG SI to teachers

Before sharing your screen, open the teacher demo in its own tab. It has fictional student buttons, fixed notes and a reset button. It shows no directory, notifications, birthday data, private drafts or real names. Only someone with active Message Studio access can open it in the app. Live writing requests count against the existing daily allowance. Use sample switches to prepared text. For a standalone rehearsal, render the template with PHP CLI and open the resulting HTML locally.

    php includes/lg_si/demo.php > teacher-demo.html

Start with Kindness and the two selected children. Write once. Point out how each family receives a separate preview. Add a third child, shorten the message, then translate it. Use Start over before inviting another teacher to try. Compare the result against the note. Nothing is saved, approved or delivered to families through the demo.

In Message Studio and weekly writing, choose children by name. Each selected name is substituted for [Child] locally. Review each preview, then save or approve the separate copies. Leave the selection empty for general writing. Use separate notes for children with different observations. No photo, class, or student list goes to the provider. Always check the text for identifying details before using AI.
