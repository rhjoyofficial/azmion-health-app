# Verify: WP-24b, the incidents

- Reads `plan-WP-24.md`, decisions 15 to 17, migration 024015 and AD-29, with "Departures while building (24b, incidents)", I1 to I12.
- Everything ran on made-up data. **No real incident was written, no real SMS was sent, and nothing is live.**

## Open before real use

| What | Why it is open | Who closes it |
|---|---|---|
| The deletion after `retention.incidents.years` | The door is there and tested (`IncidentRetentionDoor`), the nightly job that calls it comes with 25b | 25b |
| What the doctor of the consult is asked | There is no page for it: whoever looks into it asks the doctor in person. The doctor sees nothing of an incident that somebody else reported | decided for now |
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
| It may turn out worse, never less bad, with a line that says from what, to what and why; told at once the first time it is that bad, once for a double press; list and desk go by the new value; refused when it is closed, of another shift, or of a patient whose data is deleted | `Wp24IncidentSchemaTest`, `IncidentStepsTest`, `IncidentAlarmTest` |
| The medical lead comes from an open quality review to the form of that booking, not when it is done or they stand beside the patient; the form asks for its reason and writes down the reading as before | `RecordingPagesTest`, `BoardTest`, `recording-office.test.tsx` |
| A deletion keeps an incident with its words for its years and says so; the login behind it is empty; the door ends one after its years, and never one that is held | `IncidentsDataTest`, `ErasureTest` |
| Going back is refused while an incident belongs to a complaint, and names it | `Wp24IncidentSchemaTest` |
| A doctor hears in the app of a request for a correction, once, without a name | `CorrectionByDoctorTest` |
| Pages in both languages, light and dark, at 360 px with large text, no fault of axe | `desk.test.tsx`, `desk.browser.test.tsx` |

## The runs on GitHub

Each folder ran once. The four reds were mended afterwards and ran again in run 53147193979; **no whole round ran on one commit**, the join does that.

| Run | On | What | Green | Red |
|---|---|---|---|---|
| 53062205505 | `d7d7ce9a7` | Unit, Architecture, Accounts, Foundation; Pint, Larastan, types, lint | 6483 | 0 |
| 53140711017 | `d7d7ce9a7` | the files of Feature/Schema | 3989 | 0 |
| 53141623483 | `d1d4d7da6` | the races of Feature/Schema | 1844 | 0 |
| 53141615810 | `d1d4d7da6` | Booking, Calls, DoctorPortal, Admin, Support | 3736 | 1, the list of the menu |
| 53140906233 | `d1d4d7da6` | Core, Notify, Ui, the files of Feature | 2189 | 2, the name of a group of settings |
| 53142529750 | `d1d4d7da6` | Vault, Sample, Prescriptions, AI, Web | 4051 | 1, the menu of the sample logins |
| 53058595244 | `34e72aac0` | page tests of the kit and the pages | 7730 | 0 |
| 53147193979 | `b8ba38fe7` | `SampleDataTest`, `AdminNavTest`, Core/Settings, after the repair | 417 | 0 |
| 53147193735 | `b8ba38fe7` | Doctors, Education, Payments, Perks, Services, Health, Dev | 5218 | 0 |

On this PC: the pages in Chromium at 360 px with large text in both languages, the weight of the pages, and the three new indexes asked three ways (as it is, without the plain index scan, with the index taken away).
