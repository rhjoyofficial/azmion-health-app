# Prescriptions module (M06)

Prescriptions, their versions, items, tests, warnings, pharmacy shares, follow-up plans, medication reminders and the medicine knowledge (medicines, import batches, interactions, rule rows) (spec/02 section 7). The whole plan with its reasons: `sdlc/0001-health-app-build/plan-WP-17.md`; the numbers below are its decisions. The paper with its QR page, the patient's side and the reminders come with WP-17b.

## What the database already enforces (WP-04)

- A prescription names its consult's patient and doctor (composite FKs); consult, person, doctor, number and QR token never change.
- A version is created as a draft. Signing is an UPDATE that sets status `signed` and all five signature columns, by the prescription's own doctor, against the rule set that is the active `medicine_rules` set at that moment.
- A signed version is frozen: only signed -> superseded, signed -> cancelled (with its reason in the same update) and `pdf_file_id` set once. It is never deleted; TRUNCATE is refused.
- The reason of a change is written for the patient, as the reason of a cancel is: it stands on the page of the new version, the old page leads there, and the copy of the data holds it. The message says only that there is a new version, and the signed paper does not hold the reason.
- Items, tests and warnings can be written only while their version (old and new) is a draft; the trigger makes a no-op UPDATE of the version row, so a write racing the signature waits for it.
- Shares, follow-up plans and reminders need a `signed` version; a reminder belongs to the prescription's patient; a share uses the patient's own consent record.
- `medicine_rules` rows are frozen once their rule set leaves draft (shared `core_rule_entry_guard`).

## How a prescription comes to be (WP-17a)

- **Write.** `Actions/Drafts/SaveDraft` takes the whole draft with the row version the page knows. `Checks/CheckPrescription` is the one checker (9): never by telemedicine, words, rules, allergies, pairs, amounts. It writes nothing and runs at the save, in the preview and once more inside the signing; only the last one counts.
- **Sign.** `Actions/SignPrescription` signs exactly the words the preview showed (`wordsHash`), as a change in one transaction: the old version is superseded, then the new one is signed, then `prescriptions.current_version_id` follows. `Support/MaySignNow` asks the lock of a real website (`SigningReady`), the doctor and the login; the trigger of the database asks login and doctor again.
- **End.** `Support/ConsultClosing` is the only place that closes a consult. It moves no money and answers nothing about the call: `Consult::waitsForAnswer()` stays true until the office has said whether the call gave care.
- **Locks.** Always through `Support/RxLocks`, in the order person, booking, consult, prescription.
- **Seal.** `Support/WordsSeal` seals words and hashes; `prescriptions:verify` looks every night at the seals and at its own lists (`Support/SealLists`), which lie outside the database (`RX_SEAL_LIST_DISK`), on a server in a store with object lock. `Support/SealListStore` writes a list with the day until which nobody can take it away, tries to delete it at once, and believes only a refusal together with that day; the line `seal_lists` of the health page asks the store again. A signed paper goes lawfully in one way only, with the health record; `Support/EndedPapers` says what that needs, first of all a list outside that is five years old. The answer names how many ended since the last list.

## What it takes from other modules

No model of another module is named here (`tests/Architecture`). Calls: `ConsultStates` reads a consult as plain values, `WriteConsultEnd` writes its end, called by `ConsultClosing` alone. Accounts: `AddAllergyFromDoctor`. Vault: `PapersForDoctor` (earlier prescriptions this doctor can open now). Booking: `BookingAccess::isConsultHiddenFrom()`. Core: `AuditSubjectReader` for the nightly look. Plain columns of the person are read by `Support/Patient`.

## Who comes in by which door

- The doctor of the consult: `/console/consults/{consult}/prescription` and `/console/prescriptions/{prescription}`. `Support/RxAccess` asks whose it is, and every no is a 404.
- A supervisor is a doctor and has no way into the admin area: `/console/office/...`, reading with a written reason and "close for the doctor" with a fresh second step.
- The medical lead: `/admin/prescriptions/...`, `/admin/consults/...` and the contents of medicines at `/admin/contents`, where only another person makes the list weaker.
- Nobody of the office closes for a doctor on their own side, or reads a prescription of it: `Support/OwnSide` (20, 24). A refused reading stands in the audit log as `prescription.read_refused`. A medical lead may cancel on the own side, because a dangerous paper cannot wait (26): the audit line says `own_side`, and the others are told.
- A new door for the office asks `assertOffice()` beside its key: every doctor holds the keys to read and to cancel, for the own ones.

## Traps

- A time that goes through the query builder loses its microseconds: write it out with `format('Y-m-d H:i:s.uP')` when the edge matters.
- The database looks at its own clock when somebody signs: a test begins with `RxFixtures::boot()` or `bootWithRoles()`.
