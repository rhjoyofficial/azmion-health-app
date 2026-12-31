# Verify: WP-24b, the incidents

- Reads `plan-WP-24.md`, decisions 15 to 17, migration 024015 and AD-29, with "Departures while building (24b, incidents)", I1 to I9.
- Everything ran on made-up data. **No real incident was written, no real SMS was sent, and nothing is live.**

## Open before real use

| What | Why it is open | Who closes it |
|---|---|---|
| The deletion after `retention.incidents.years` | The door is there and tested (`IncidentRetentionDoor`), the nightly job that calls it comes with 25b | 25b |
| The medical lead's way to the form of a booking | No page of theirs names a booking, except the incident and the quality review, and an incident must be no door. The right and the address are there since 19c | a decision |
| What the doctor of the consult is asked | The plan lets them "read what is asked of them" but has no route for a question. Today they see nothing of an incident that somebody else reported | a decision |
| The new Bangla | Not read by a native reader | a person |
| The pages against the running server | They were tested as pages, also in Chromium at 360 px, not walked with a real login | a walk |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| What was reported never changes; the way goes from step to step, back only from the end; each step has its line in the same transaction, straight on the database | `Wp24IncidentSchemaTest`, each allowed and each forbidden step |
| Closing needs a cause and an action | `Wp24IncidentSchemaTest`, `IncidentStepsTest` |
| Nobody looks into their own case: the doctor of the consult, whoever was in the call, whoever opened the emergency access, the patient, a party of the complaint, each also with another login of the same number; the family is refused by the program | `Wp24IncidentSchemaTest`, `IncidentStepsTest` |
| A supervisor sees the incidents of the shifts they ran, 404 for all others, and closes none | `IncidentStepsTest` |
| Two take one: the first has it, the second sees the name | `IncidentStepsTest` |
| Whoever reported it never opens the recording or the text of the call through it, with none of their logins; whoever looks into an open one does; closed, or not taken, it opens nothing | `WatchTest`, `AidsForOfficeTest`, `ReportIncidentTest`, `IncidentStepsTest` |
| It is no door to the record or the prescriptions; each reading is a line in the access log of the patient | `IncidentStepsTest` |
| The words are sealed and stand in no audit line, no notice, no list | `IncidentStepsTest`, `IncidentAlarmTest` |
| A complaint makes one incident, and a second try keeps the number; both are written or none; the words of the complaint stay where they are | `IncidentOfComplaintTest`, `ComplaintStepsTest` |
| A severe one is told at once to the admins and the medical lead, in the app and by SMS, without what happened, not to whom it is about; it stands on the desk until somebody has it | `IncidentAlarmTest`, `DeskTest` |
| A deletion keeps an incident with its words for its years and says so; the login behind it is empty; the door ends one after its years, and never one that is held | `IncidentsDataTest`, `ErasureTest` |
| Going back is refused while an incident belongs to a complaint, and names it | `Wp24IncidentSchemaTest` |
| A doctor hears in the app of a request for a correction, once, without a name | `CorrectionByDoctorTest` |
| Pages in both languages, light and dark, at 360 px with large text, no fault of axe | `desk.test.tsx`, `desk.browser.test.tsx` |
