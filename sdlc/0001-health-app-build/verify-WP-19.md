# Verify: WP-19 The working place of the doctor

- Change folder: `sdlc/0001-health-app-build/`. Reads plan-WP-19.md.
- This file holds part 19a. 19b (cancel, pass, reschedule) and 19c (duty board, danger value, emergency access, incident form) add their own blocks.
- Date: 30 Dec 2026. Branch `wp/19a-workspace`, main a3a5b732a. Everything below ran on the developer PC, PostgreSQL 18.7, in databases of its own. The whole test set runs on GitHub.

## What 19a holds

| Part | Address |
|---|---|
| The workspace: call, patient, notes, prescription | `/console/consults/{consult}/work` |
| Notes that save themselves, are signed with the consult and are corrected with a reason | `.../notes` |
| The record of the patient: profile, medicines now, earlier prescriptions, notes, papers | `.../history` |
| Today, and what is not finished | `/console` |
| Templates and favourites | `/console/templates`, `/console/favourites` |
| Chats | `/console/chats` |
| The own numbers, and those of a doctor for the office | `/console/performance`, `/admin/doctors/{doctor}/performance` |
| What a doctor left open, for a supervisor ("close for the doctor") | `/console/office/unfinished` |
| The chats with a doctor in "my data" | section `doctors.chats` |

## Where it differs from the plan

- **Audit of notes:** a line at the first save, at the signing and at a correction, and not at every automatic save (every two seconds while a doctor types).
- **A template with a medicine this patient must not get:** the line comes into the draft with its stop, and the prescription cannot be signed with it. A medicine that left the list is not taken and is named.
- **Home page:** no block of its own for follow-ups; the label of the visit says it.
- **Own side:** a consult of the supervisor's own side is not in the list of open consults, not only without its button. A line without a button would tell that somebody of the family saw a doctor.
- **Money in the numbers:** counted and stored for the reports, shown on no page of the doctor (plan-WP-13 decision 37).
- **A chat after a consult about a report** (`report_followup`) is not in this inbox; it has the page of WP-17b.

## Open

- The form for a referral (DC-28) waits for WP-12c, which has the action behind it.
- Nobody can buy a chat before WP-21. The page of the patient, the notice of an answer (`DoctorChatAnswered`) and a sound for a new chat come with it.
- WP-17b changes the rule for what is hidden (`PrivacyFilter`, `HideItem`, `VaultAccess`). `ReadPatientHistory` asks that filter at every call; whoever joins second runs `HistoryTest` again.

## Checks

