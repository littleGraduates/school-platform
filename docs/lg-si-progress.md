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
