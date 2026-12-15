# LG SI development progress

Release is on hold until the school owner approves it.

- [x] Discovery and architecture. Reviewed PHP, Flutter connection, DB, school and family records, assignment, session gates, media, notifications and integrations. See [technical plan](lg-si.md).
- [ ] Access and security
- [ ] Workspace and AI service
- [ ] Teacher Message Studio
- [ ] Creative Studio and birthdays
- [ ] Weekly Photo Studio
- [ ] Student Events and calendar
- [ ] Academic Assistant
- [ ] Final regression and privacy review

## Verification log

Discovery found the automatic admin module bypass and broader legacy photo route. Use separate grants and a fresh photo consent check. Live AI credentials are absent. Next loop is default-deny permissions.

Access loop · Migration 089 ran twice in lg_dev. Local HTTP tests passed for admin-only grant management, staff search, authorised filtering, CSRF, grant and revoke. Existing roles unchanged. Next verify gates on individual endpoints.

Foundation · Session and HTTP checks passed for denied admins, cross-feature and foreign student access, revocation, CSRF and missing key. Fixed a callable default, admin view conditional, and the order of identifier redaction. The isolated test table produced zero timestamps. Explicit server timestamps fixed the quota check. Simulated provider success, failure sanitisation, daily quota and multilingual prompt tests pass. Live AI calls remain disabled pending configuration. Next loop is teacher writing.

Message Studio · HTTP checks passed for foreign student rejection, draft persistence, HTML escaping with Malayalam and Manglish, required approval, approved copy controls and author isolation. Keyboard dictation depends on the device. No outbound messaging action. AI writing quality needs provider verification. Next loop is private media and posters.

Creative loop · Corrected a conditional in the design list. Browser tests at 360 and 1280 px verified private birthday composition, the three sizes, consent denial, approval, saving and another user's denied read. Local designs were approved only for testing. The school must approve designs before release. Next verify a weekly photograph through to a poster.

Weekly Photo Studio · Local browser uploaded two school logos as synthetic photos. Tests verified blocked upload without consent, denial for unrelated staff, download only after approval, poster preview from approved photo and immediate blocking after consent withdrawal. Corrected the repeat test to await the upload redirect before checking the latest image. Added an in-workspace weekly reminder and private expiry. Schedule the cleanup CLI only after approval. Next loop is student occasions.

Events · Fixed an incomplete expression in a poster link during lint. Verified student ownership, rejection of another asset, duplicate protection, single in-app reminder, event approval, mobile month grid and repeated media tests. Birthdays are computed from DOB. 29 February falls on 28 February in shorter years. Next loop is academic writing.

Academic loop · Reused the private writer with nine separately switchable tasks. Verified owned drafts, stored multilingual text, mandatory approval, HTML escaping and the observation requirement for generating progress reports. No assessment updates. Next loop is full regression and privacy verification.
