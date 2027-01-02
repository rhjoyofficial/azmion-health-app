# Admin module (M11)

Areas, CMS entries and versions, incidents with their events, quality reviews, recording requests and replays, and the daily metrics (spec/02 section 12). WP-05 built the tables and plain models; Actions, Policies and screens come with the admin WPs.

## What the database already enforces (WP-05)

- `areas`: a parent exactly one level up (country > division > district > upazila > union); `level`, `parent_id` and `code` never change (a moved area is a new row). `core_area_level_guard` keeps `persons`, `bookings`, `hospitals` and `partners` on upazilas and `helplines` on the level of their scope. An area a partner serves cannot be deleted.
- `cms_entries.published_version_id` points at a version of the same entry (composite FK, NO ACTION, added late in 001400 because the two tables point at each other).
- A recording request is approved, delivered or closed only with its approver (`approved_by` RESTRICT); a replay belongs to the request's recording (composite FK; an expired replay clears only the replay link).
- `incident_events` is append-only; `daily_metrics` is keyed by its natural key, has no model and its `value` is signed (a metric, not money).

## The audit log (WP-24b)

- `Support/Audit/AuditThings` lists the kinds of things. Open: the values are shown. A reason is free text and can name a patient, so only the kinds in `REASONED` show it; for the rest the page says that there is one. Every other kind, also one that nobody has listed, shows its kind and id alone. A new table whose changes the office should read goes into `OPEN`; `AuditThingsTest` refuses it when a patient stands behind it.
- A search goes by POST and leaves one row `audit_log.searched`; its filter stays in the session, so no reason and no typed id stands in an address.
- An id of a person or of a patient's login finds nothing, exactly as an unknown id does. Rows about the reader's own side are left out in the SQL.

## Incidents (WP-24b)

- `Actions/Incidents`: `ReportIncident` writes one (by hand, from an emergency access, from a complaint), `MoveIncident` is every step after it. `Support/IncidentReaders` alone says whose work one is. Whoever served the consult, was in the call, is the patient or their family finds it nowhere (404); the database says the same of whoever would take it (`incident_party()`).
- Each step is one line in `incident_events`, and the database asks for it at the commit. How bad it was may only turn out worse; the line keeps the word before.
- `Support/IncidentAlarm` tells the admins and the medical lead once of one that is as bad as `incidents.tell_at_once` says.
- An incident is no door to a record. Its recording and the text of the call open for whoever has it, while it is open (`CasesOfRecordings`). What the doctor of the consult has to say, whoever looks into it asks in person; there is no page for it.
- It leaves only through `Support/IncidentRetentionDoor`, after `retention.incidents.years`.

## First page and reports (WP-24a)

- `Metrics/ReadStaffHome`: the tiles and the work desk of whoever signs in. `DailyMetricsJob` (01:30 Dhaka) counts the last three days into `daily_metrics`; `POST /admin/metrics` counts one day again.
- `Reports/Question` is the one door: which report, which days, which choice, and whether they see rows or sums. `ReadReport` gives the page, `ReportFile` writes the file. Both read at one moment, and nothing else waits for them.
- A file: `OrderReport` > `MakeReportFileJob` (queue `report-files`) > `ReportFileController`. The right is asked when it is ordered, made and taken. `EndReportFilesJob` takes it away after `retention.exports.days`.
- While a table is written it stands in `storage/framework/cache/sheets` (`Core/Sheets/SheetFolder`). A killed process leaves its folder there; `EndReportFilesJob` takes away every hour what is older than one hour, and each list for the bank does it too, for a web server with a disk of its own.
- A new report: write a `Report` in the module that owns the rows, tag it, and add its words to `lang/json/reports`. Its sums must come from somewhere else than its rows, or the look at the end says nothing.

## For later work packages

- `daily_metrics` is written by a job with a plain upsert (no model, decision 16).
- Area reference rows for the test build come from `Database\Seeders\Admin\AreaSeeder` (wave 2, decision 21).
