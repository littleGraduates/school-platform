# Maintenance in MTT

## Staff

Open **Today → Report a problem** or **Maintenance → Voice report**. Choose the location and urgency, then send a voice note, photo, short description or a combination. Add a few words about the fault when possible so a colleague can find it later. The microphone needs HTTPS and permission. Recordings stop after 90 seconds or when the page is hidden. Audio file upload works without microphone access. Each file can be up to 4 MB. Keep children, names and sensitive conversations out of recordings and photos.

Report a jammed pump under Water & plumbing, playground rust under Safety and limited room for group games under Space & access. **For immediate danger, keep children away and contact the school lead now.** A report alone cannot guarantee an immediate response.

Look up the reference (for example M-0024) or use **Reported by me** for open reports. Check **Closed** for a completed repair. Add updates, send incomplete work back or reopen a recurring problem with a reason.

## Owner and assigned staff

- Each morning, an admin opens **Operations → Maintenance** and checks Urgent, Unassigned and Overdue. Assign one active staff member, check the deadline and give voice-only reports a searchable title. Assign an internal contact to follow up with a contractor.
- Default deadlines are today for Urgent, two calendar days for High and seven for Routine. An admin can adjust them. Waiting does not pause the clock.
- Staff check **Assigned to me**. Start work, explain delays with **Mark waiting**, then submit the fix and how it was checked. The admin checks the result before selecting **Verify & close**. Use **Send back** with a reason if it still needs attention.
- MTT sends in-app inbox updates to the admins, current assignee and reporter, excluding the person who acted. Only these participants can see a report and its attachments. The current admin role gives access across branches. Voice notes support playback, with no transcription or external messaging.
- Each week, review **Aging report** by branch and person. Open a count to inspect the corresponding cases. Age runs from the first report, including waiting and any time before reopening. Closed cases show elapsed time at closure. Print the summary or export the filtered issue list to CSV. Treat exports as private staff records.

## Release and verification

Run the normal migration process through 095. It snapshots older maintenance entries into the default branch (ID 1) with their original dates. Old resolved entries remain closed and the logbook retains its originals and photos. New reports use the existing MTT branch list.

Keep direct web access to uploads blocked. The authenticated media endpoint checks the current assignment on each request. Include uploads/maintenance in private backups. Check PHP fileinfo, GD, the 4 MB per-file limit and enough POST space for two attachments plus the form. Verify phone microphone permissions on the actual HTTPS site.

The local database sweep runs tests/sweep/maintenance.php after seeding. Before release, send a recording on target staff phones, check playback as the assignee, deny microphone access and retry with a photo, then check owner verification and reopening. Verify an unrelated account cannot view the report, download the recording or export data.
