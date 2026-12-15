# LG SI development progress

The first release is live for current school administrators. Further releases require owner approval.

- [x] Discovery and architecture. Reviewed PHP, Flutter connection, DB, school and family records, assignment, session gates, media, notifications and integrations. See [technical plan](lg-si.md).
- [x] Access and security gates tested locally
- [ ] Workspace and AI service. Local UI and simulated provider passed. Live provider pending.
- [ ] Teacher Message Studio. Drafts and review passed. Live multilingual quality pending.
- [ ] Creative Studio and birthdays. Local rendering tested. School design approval and headline quality pending.
- [ ] Weekly Photo Studio. Local upload and consent tests passed. Live captions and cleanup scheduling pending.
- [x] Student Events and calendar tested locally
- [ ] Academic Assistant. Nine task switches and evidence checks implemented. Live output review pending.
- [ ] Final security and regression sign-off. See outstanding items below.

## Verification log

Discovery found the automatic admin module bypass and broader legacy photo route. Use separate grants and a fresh photo consent check. Live AI credentials are absent. Next loop is default-deny permissions.

Access loop · Migration 089 ran twice in lg_dev. Local HTTP tests passed for admin-only grant management, staff search, authorised filtering, CSRF, grant and revoke. Existing roles unchanged. Next verify gates on individual endpoints.

Foundation · Session and HTTP checks passed for denied admins, cross-feature and foreign student access, revocation, CSRF and missing key. Fixed a callable default, admin view conditional, and the order of identifier redaction. The isolated test table produced zero timestamps. Explicit server timestamps fixed the quota check. Simulated provider success, failure sanitisation, daily quota and multilingual prompt tests pass. Live AI calls remain disabled pending configuration. Next loop is teacher writing.

Message Studio · HTTP checks passed for foreign student rejection, draft persistence, HTML escaping with Malayalam and Manglish, required approval, approved copy controls and author isolation. Keyboard dictation depends on the device. No outbound messaging action. AI writing quality needs provider verification. Next loop is private media and posters.

Creative loop · Corrected a conditional in the design list. Browser tests at 360 and 1280 px verified private birthday composition, the three sizes, consent denial, approval, saving and another user's denied read. Local designs were approved only for testing. The school must approve designs before release. Next verify a weekly photograph through to a poster.

Weekly Photo Studio · Local browser uploaded two school logos as synthetic photos. Tests verified blocked upload without consent, denial for unrelated staff, download only after approval, poster preview from approved photo and immediate blocking after consent withdrawal. Corrected the repeat test to await the upload redirect before checking the latest image. Added an in-workspace weekly reminder and private expiry. Schedule the cleanup CLI only after approval. Next loop is student occasions.

Events · Fixed an incomplete expression in a poster link during lint. Verified student ownership, rejection of another asset, duplicate protection, single in-app reminder, event approval, mobile month grid and repeated media tests. Birthdays are computed from DOB. 29 February falls on 28 February in shorter years. Next loop is academic writing.

Academic loop · Reused the private writer with nine separately switchable tasks. Verified owned drafts, stored multilingual text, mandatory approval, HTML escaping and the observation requirement for generating progress reports. No assessment updates. Next loop is full regression and privacy verification.

## Final local review · 15 December 2026

- Ran PHP lint across the checkout, JS syntax, the 29 standalone PHP tests, two existing JS suites, isolated invoice and LG SI integration checks, and the offline provider contract. The contract covered four text contexts and three languages, ignored photo fields, simulated provider errors, rate limiting and timeout. No paid requests were made.
- Ran separate HTTP and Chromium loops using synthetic roles and local records. All studios, the home page, permissions and settings fit 320, 390 and 1280 px. Poster composition and private saving also passed at 360 px. Verified student-profile entry, global feature switches, wrong-role and wrong-student denial, same-session revocation, approval, private media reads and withdrawal of consent. Retested after grouping reminders and adding poster headline assistance.
- Optional database tests ran in a separate disposable MariaDB instance using a separate checkout and config. Assessment passed 52 checks. Leave credit passed 46 and failed four. Repeating against unchanged origin/main at e969d39 produced identical output. Two failures count December credit in a November fixture. Two concern paid leave and balance after splitting loss of pay. Payroll code was left unchanged. Never run these destructive fixtures against a shared school database.
- Removed all synthetic local users, students, drafts, media, event records and grants. No new permissions are active. No release, production migration, posting, sending or provider traffic for LG SI.

### Remaining release gates

1. OpenAI selected. Confirm the school data policy and billing rates. Configure the secret on a review server. Check real English, Malayalam and Manglish outputs, especially health observations, missed facts and translation errors.
2. Approve branding and layouts with the school. Review privacy and retention, schedule cleanup, and test large classes and storage under realistic load. Photos were tested with synthetic assets only.
3. Review the pre-existing leave regression separately and run a signed-in staging walkthrough before seeking release approval. Keep deployment on hold.

### OpenAI setup · 15 December 2026

The admin view identifies OpenAI and gpt-4.1-mini. The server can now read a private key file and logs fixed labels for connection, authentication, access, quota and rate failures. No production changes.

The development container reached the Chat Completions endpoint through the Cloud proxy with certificate verification enabled. An empty unauthenticated request returned HTTP 401. Local checks passed for permissions, synthetic secret storage and removal, hidden input, request filtering, the model and offline responses across all four tools and three languages.

The signed-in API keys tab was unavailable to the connected browser. A Cloud-only helper at /workspace/tools/setup-lg-si accepts a restricted project key through a hidden terminal prompt, verifies a single synthetic draft and stores it outside the web root in the development container. Recreating the container loses this local setup. Account key creation and authenticated generation remain pending. No real student information was submitted.

### OpenAI development connection verified · 15 December 2026

- Created LG SI Development in the personal organisation's Default project with Chat Completions request access only. The development key expires on 14 January 2027. The monthly limit is USD 1 and enforcement can lag. No billing settings or account credits were changed manually.
- The shared desktop could not access Docker directly. A one-time local pipe connected its hidden prompt to the development installer. Verified private file mode 0600, readback, and real generation from the saved configuration. Recreating the container will require reprovisioning. Keep production credentials separate.
- Tested only synthetic text. Early Manglish drafts changed a requested action and blurred a weekday. Tightened instructions for facts, tone and timing, kept English weekday names in Manglish, and reduced generation temperature to 0.2. Checked the water bottle reminder and a Friday restriction in English, Malayalam and Manglish. The final examples preserved the requested action and timing. Generation remains probabilistic. Require bilingual review before family use.
- Repeated the local LG SI context, consent, permissions, isolated database, quota and mocked transport checks. No staff grants, family messages, deployment or production changes. The provider setup gate for development is complete. School privacy, quality and release approvals remain pending.

### Approved first release · active school administrators

- Added a production-only, one-time transaction for the current active administrators. The migration grants nothing. Independent checks cover all studios, settings, inactive accounts, demotion, rollback, and preservation of individual revocations and new account defaults.
- Added HTTPS-only, CSRF-protected initial OpenAI setup for explicitly authorised school administrators. The private file is created exclusively after a synthetic provider check. Mocked tests verified failed probes leave no file, mode 0600, and refusal to overwrite.
- Release scope excludes teachers, other staff, parents and external messaging. Design approval remains manual. Verify the deployed revision, authorised list and a synthetic OpenAI request in production.

### Production verification and teacher pilot

- Verified deployment of b79d21d and migration 089. The admin list showed three enabled admins and no other enabled users. The live connection and a synthetic one-leaf art reminder worked in Message Studio. Nothing was sent. The restricted production key has a USD 5 monthly limit and 30-day expiry. Rotate by 14 January 2027. The school had enabled all ten designs.
- Multi-student writing now checks every selection against the current roster, removes selected names from generation input and saves one private copy per student in a single transaction. Academic work and individual uploads stay single-student. No new database tables.

### Teacher demonstration

- Added a separate presentation page with fictional names, three school examples, short versions, translation and an offline alternative. The page needs the existing Message Studio grant and uses no school directory or recent drafts. Regular Message Studio includes the same three notes.
- Production activation and reminder verified separately. Tested this new demo on the development site with a real synthetic appreciation, shortening and Malayalam and Manglish translations. The generated Manglish wording needs review. Prepared examples remain available for rehearsals.
- Verified two separate private drafts, author isolation, invalid and mixed-roster denial, missing approval, rollback of a partial write, search, removal and preview refresh. Verified the demo at 360 and 1300 px in browser tests with and without a provider, including reset, no names in the request and a third fictional child. No additional grants or family messages.
