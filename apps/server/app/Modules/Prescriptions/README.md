# Prescriptions module (M06)

Prescriptions, their versions, items, tests, warnings, pharmacy shares, follow-up plans, medication reminders and the medicine knowledge (medicines, import batches, interactions, rule rows) (spec/02 section 7). WP-04 built the tables and plain models; the sign, amend and share Actions come with WP-17.

## What the database already enforces (WP-04)

- A prescription names its consult's patient and doctor (composite FKs); consult, person, doctor, number and QR token never change.
- A version is created as a draft. Signing is an UPDATE that sets status `signed` and all five signature columns, by the prescription's own doctor, against the rule set that is the active `medicine_rules` set at that moment.
- A signed version is frozen: only signed -> superseded, signed -> cancelled (with its reason in the same update) and `pdf_file_id` set once. It is never deleted; TRUNCATE is refused.
- Items, tests and warnings can be written only while their version (old and new) is a draft; the trigger makes a no-op UPDATE of the version row, so a write racing the signature waits for it.
- Shares, follow-up plans and reminders need a `signed` version; a reminder belongs to the prescription's patient; a share uses the patient's own consent record.
- `medicine_rules` rows are frozen once their rule set leaves draft (shared `core_rule_entry_guard`).

## For WP-17 (the sign and amend Actions)

- Amend order in one transaction: supersede the old version first, then sign the new one (at most one `signed` and one `draft` version per prescription).
- Write `prescription_items.dose` from the dose marks (spec/02 shows both "1+0+1" and "1-0-1"; the database does not check the text).
- Point `prescriptions.current_version_id` at the new version in the same transaction (deferred composite FK).
