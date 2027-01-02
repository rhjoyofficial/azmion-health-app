# Spec part 03: Permissions, security and privacy

- Change: `sdlc/0001-health-app-build/` · Tier T2 · Stage 2 Design · owner of this file: A2 (spec-security-api)
- Inputs: `requirements.md` (accepted 5 Dec 2026; CR-03..CR-14 of the spec review 6 Dec in its section 12), `intent.md`, `DESIGN-PLAN-0001.md`, research R1 (law), R2 (tech), R4 (local infra), R5 (BMDC guideline), audit folder `audit-2026-12-04/`.
- Related parts: `05-api.md` (endpoints, webhooks, realtime, push), `07-ai.md` (AI service). Table and column names follow `02-data-model.md` and setting names follow `08-settings-rules.md` (A1 is canonical for both). This file is canonical for permissions and security wording; `05-api.md` is canonical for endpoints and realtime channels.
- Nothing here is legal advice. Every law point is a concern for Joy and the adviser, not a decision.
- Doc facts checked on 5 Dec 2026 (context7 or official pages) are marked "checked 5 Dec". Exact versions are fixed later in build readiness.

## 1. Principles

1. Deny by default. Every API call and every Inertia page action passes two checks at the server: (a) the role has the permission, (b) the actor may touch THIS record (policy). A UI that hides a button is never the control.
2. Every role is a permission set stored as data (FR-FND-01, FR-ADM-02). The matrix below is the seed for those sets. Admin can change a set; each change is audited.
3. Permissions add up. One user may hold several roles (for example doctor + duty doctor on a shift). The union applies, but record rules still apply per record.
4. Public ids are UUID v7 (design plan section 3). A wrong or guessed id returns 404, never 403, so record existence does not leak.
5. Health data is sensitive personal data (PDPA 2026 s.2(21)-(22), R1 5.2). It is kept away from marketing, partners, content editors and logs.
6. Every business number in this file (limits, windows, timeouts) is a SETTING with the default given here (BR-08, settings catalogue). Names of settings are in `code` style; A1 owns the full settings list in `08-settings-rules.md`.

## 2. Roles and short codes

| Code | Role | Login | Signs in to |
|---|---|---|---|
| PAT | Patient (account holder) | phone + one-time code + account PIN (or device biometric) | patient app, patient web |
| FAD | Family adult | same as PAT | patient app, patient web |
| DEP | Dependant profile | none (acted for by PAT/FAD of its family) | none |
| CG | Caregiver (linked adult) | same as PAT | patient app, patient web |
| DOC | Doctor | staff login (below) | doctor app, doctor console |
| DUT | Duty doctor (doctor on a rostered shift) | as DOC | doctor app, doctor console |
| SUP | Duty supervisor (senior doctor of a shift) | as DOC | doctor app, doctor console |
| HW | Health worker (assisted consults) | staff login | admin web, "Health worker" menu only (lead G8); never the patient app |
| PU | Partner user (lab, pharmacy, nursing, clinic, insurer) | staff login | admin web, "Partner" menu only (lead G9) |
| OPS | Operations staff | staff login | admin panel |
| FIN | Finance staff | staff login | admin panel |
| CE | Content editor | staff login | admin panel (CMS menus only) |
| ML | Medical lead (Admin holds it now, CR-02) | staff login | admin panel, doctor console (read) |
| ADM | Admin (super) | staff login | admin panel |
| APR | Approver (read only, management) | staff login | admin panel (dashboards, reports) |

"Staff login" = phone + one-time code, then a second step: authenticator app code (TOTP) or the staff PIN (lead decision G2, 5 Dec), see section 5. No role has a password; there is no password field, no password reset and no SMS second step (RT-18).

## 3. Permission matrix (seed for the permission sets)

Legend: **A** allow · **O** own only (own account, own family's dependants, own consults, own schedule) · **S** scoped (only records assigned to the actor: the consult they serve, items shared with them, their partner's orders, their shift, the caregiving scope the patient chose) · **R** allowed only with a written reason (stored, audited, reviewable) · **N** never · **-** not applicable (DEP has no login; a family adult acts for it).
`*` after a letter = see the note under the table.

### M01 Foundation and security
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| See own menus and permissions | A | A | - | A | A | A | A | A | A | A | A | A | A | A | A |
| See who opened my record (my access log) | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Read the audit log | N | N | - | N | N | N | N | N | N | N | N | N | R | A | N |
| Manage roles, permission sets, role assignment | N | N | - | N | N | N | N | N | N | N | N | N | N | A | N |
| Open a record by emergency access (break-glass) | N | N | - | N | N | R* | R* | N | N | N | N | N | N | N | N |
| Review emergency access entries | N | N | - | N | N | N | N | N | N | N | N | N | A* | A* | N |
| Work the fraud queue | N | N | - | N | N | N | N | N | N | A | S | N | N | A | N |
| See deletion log, backup and restore status | N | N | - | N | N | N | N | N | N | N | N | N | N | A | N |
| See service status (uptime, queues) | N | N | - | N | N | N | N | N | N | A | N | N | N | A | N |
| Seed or reset sample data (server shell only: `sample:seed`, `sample:reset`) | N | N | - | N | N | N | N | N | N | N | N | N | N | A* | N |
| See the read-only "Sample data" status page | N | N | - | N | N | N | N | N | N | A | N | N | N | A | N |
| Export one consult as FHIR-shaped bundle | O | O | - | S | S | S | N | N | N | N | N | N | R | N | N |
Notes: ADM* = only the artisan commands on the server shell, refused unless `APP_ENV` is local/testing (or the named sample server) AND `SAMPLE_MODE=true`; no HTTP endpoint, job or button can seed or reset (lead RT-07, FR-FND-11). FIN S = refund and coupon signals only. Break-glass R* = lead RT-04: only the duty doctor or duty supervisor of an active shift, only for a patient in an open consult, queue entry or danger alert of that shift, reason required, 30 minutes, instant alert to admin, patient told afterwards (RL-03). Review A* = never the person who opened it.

### M02 Accounts, family and consent
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Self sign-up | A | A | - | A | A* | N | N | N | N | N | N | N | N | N | N |
| Edit own profile | O | O | - | O | O | O | O | O | O | O | O | O | O | O | O |
| Create or edit a dependant profile | O | O | - | S | N | N | N | N | N | R | N | N | N | N | N |
| Invite or remove a family adult | O* | O* | - | N | N | N | N | N | N | R | N | N | N | N | N |
| Link a caregiver and set the sharing scope | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Act for a patient ("acting for" bar) | - | O | - | S | N | N | N | S* | N | N | N | N | N | N | N |
| Check one exact phone number (yes/no + initials) and open an assist session by the patient's code | N | N | - | N | N | N | N | S* | N | N | N | N | N | N | N |
| Register a new patient for assisted care (patient's own code and ticks) | N | N | - | N | N | N | N | S* | N | N | N | N | N | N | N |
| Give the doctor onboarding consent (own voice, face, AI) | N | N | - | N | O | O | O | N | N | N | N | N | N | N | N |
| Withdraw AI listening alone for own or dependant's consults (keep the service) | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Give or withdraw own consent | O | O | - | O | O | O | O | O | O | O | O | O | O | O | O |
| Give consent for a dependant (guardian) | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Read a user's consent history | O | O | - | O | O | O | O | O | O | R | N | N | N | A | N |
| Publish a new consent text version | N | N | - | N | N | N | N | N | N | N | N | N | N | A | N |
| Make a data rights request (export, correct, delete) | O | O | - | O | O | O | O | O | O | O | O | O | O | O | O |
| Process data rights requests | N | N | - | N | S* | N | N | N | N | A | N | N | S* | A | N |
| See own devices, sign a device out | O | O | - | O | O | O | O | O | O | O | O | O | O | O | O |
| Sign out another user's devices (lock account) | N | N | - | N | N | N | N | N | N | R | N | N | N | R | N |
| Turn own two-step login off | O* | O* | - | N* | O* | O* | N | N | N | N | N | N | N | N | N |
| Move own account to a new phone number | O | O | - | O | O | O | O | O | O | O | O | O | O | O | O |
| Approve a support-checked number move (old SIM lost) | N | N | - | N | N | N | N | N | N | R* | N | N | N | R | N |
| Switch between family accounts on one phone | O | O | - | O | N | N | N | N | N | N | N | N | N | N | N |
Notes: DOC A* = applicant registration (FR-DOC-01); the account holds no role until it is approved, and reaches only its own application (CR-11-10). Invite/remove O* = family holder invites and removes; a family adult may only leave (Gap G-01). Data rights S* = a doctor or the medical lead handles correction requests about their own clinical notes (by amendment, never by silent edit). Two-step O* = only when EVERY role the user holds is in `two_step.roles_may_disable` (default PAT, FAD, DOC, DUT; staff codes cannot be saved there; CR-05, section 5.1). N = the off switch is not shown; the screen says "Required by your role". CG N* = caregiver is not in his CR-05 list, so a patient account that also holds the caregiver role keeps two-step on (owner question, spec.md section 8). Number move R* = needs a second person (OPS or ADM) to confirm (proposal, Concern C-07). HW S* = only inside an active assist session (RL-06); no patient search, no list. Withdraw AI listening = FR-ACC-18, CR-07 (D1 unchanged: consent at registration, silent listening; this is a withdrawal, not a per-call prompt).

### M03 Doctors and schedules
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| View a doctor's public profile and free slots | A | A | - | A | A | A | A | A | A | A | A | A | A | A | A |
| Apply as a doctor, upload documents | N | N | - | N | O | N | N | N | N | N | N | N | N | N | N |
| Approve or reject a doctor (checklist + reason) | N | N | - | N | N | N | N | N | N | N | N | N | A | A | N |
| Suspend or hide a doctor | N | N | - | N | N | N | N | N | N | R | N | N | A | A | N |
| Upload a credential renewal | N | N | - | N | O | O | O | N | N | N | N | N | N | N | N |
| Approve a credential renewal | N | N | - | N | N | N | N | N | N | N | N | N | A | A | N |
| Edit own schedule, slot length, breaks, leave | N | N | - | N | O | O | O | N | N | N | N | N | N | N | N |
| Edit another doctor's schedule | N | N | - | N | N | N | N | N | N | R | N | N | N | R | N |
| Manage the duty roster | N | N | - | N | N | N | S | N | N | A | N | N | A | A | N |
| Set own duty status (on duty, short break, off) | N | N | - | N | N | O | O | N | N | N | N | N | N | N | N |
| Ask to swap an own duty shift, or take a request back | N | N | - | N | N | O | O | N | N | N | N | N | N | N | N |
| Manage departments and specialities | N | N | - | N | N | N | N | N | N | N | N | N | A | A | N |
| See a doctor's bank and payout details | N | N | - | N | O | O | O | N | N | N | A | N | N | R | N |
Notes: Doctor approval by operations = N here, because no operations user holds it from the start: an admin gives the two approval permissions to chosen users, on a copy of the operations role (requirements section 2; CR-11-11). SUP S = reassign within own shift. Duty status and shift swaps = the two duty roles, each for the own shift (CR-11-12).

### M04 Find and book
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Search and filter doctors | A | A | - | A | A | A | A | A | A | A | A | A | A | A | A |
| Answer the danger-sign check | O | O | - | S | N | N | N | S | N | N | N | N | N | N | N |
| Book a scheduled consult | O | O | - | S | N | N | N | S | N | N | N | N | N | N | N |
| Join the instant GP queue | O | O | - | S | N | N | N | S | N | N | N | N | N | N | N |
| Reschedule or cancel a booking (patient side) | O | O | - | S | N | N | N | S | N | R | N | N | N | N | N |
| Fill the intake form, record a voice note | O | O | - | S | N | N | N | S | N | N | N | N | N | N | N |
| Read the intake form and voice note | O | O | - | S | S | S | R | S | N | N | N | N | R | N | N |
| Refer or ask for a second opinion | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| Consent to a referral | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Book an in-person visit at a partner clinic | O | O | - | S | N | N | N | S | S* | N | N | N | N | N | N |
| Override a no-show result | N | N | - | N | N | N | N | N | N | R | R | N | N | N | N |
| Doctor emergency cancel, pass, reschedule | N | N | - | N | R | R | R | N | N | R | N | N | N | N | N |
Notes: PU S* = the clinic sees bookings made at its own clinic only.

### M05 Calls
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Give the per-consult consent | O | O | - | S* | N | N | N | S* | N | N | N | N | N | N | N |
| Record the patient's spoken consent at call start | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| End the call (always allowed) | O | O | - | S | S | S | N | S | N | N | N | N | N | N | N |
| Get a call join token | O | O | - | S | S | S | N* | S | N | N | N | N | N | N | N |
| Invite another registered user into the call | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Chat and share files in the call | O | O | - | S | S | S | N | S | N | N | N | N | N | N | N |
| Fill the in-call checklist, record the drop outcome | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| Watch a call recording (stream only) | O* | O* | - | N* | S | S | R* | N | N | R* | N | N | R | R | N |
| Download a recording file | N | N | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Ask for a recording older than the replay window | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Approve a recording request | N | N | - | N | N | N | N | N | N | N | N | N | A | A | N |
| Deliver an approved recording request | N | N | - | N | N | N | N | N | N | A | N | N | N | N | N |
| See call quality numbers | N | N | - | N | S | S | S | N | N | A | N | N | N | A | N |
| Change the recording mode for a speciality, a consult type or both (CR-10) | N | N | - | N | N | N | N | N | N | N | N | N | A | A | N |
Notes: CG S* = only with the caregiver scope `consult_on_behalf` that the patient chose (lead RT-03); without it the patient consents in the app, or the doctor records the spoken consent at call start. HW S* = only with a `consent_proof` code sent to the patient's own phone and read back (method `patient_otp`, RT-40); the consent row names the patient, not the HW. SUP N* = no silent joining of a live consult (Concern C-10). PAT/FAD O* = within `recordings.patient_replay_days` (default 7) for own or dependant consults. CG N* = default; the patient may add "recordings" to the caregiver scope (setting `caregiver.may_share_recordings`, default false). Staff views (SUP, OPS, ML, ADM) need a purpose + reason and leave a log row (FR-CALL-09, DR-23). R* (RT-41) = OPS only for a linked complaint or an approved recording request, SUP only for an incident on own shift, both AUDIO ONLY; video for them only through an approved recording request (ML or ADM). ML and ADM only for a quality-sample consult, a complaint or an incident (section 13).

### M06 Prescription
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Draft or edit a prescription (unsigned) | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| Sign a prescription | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| Amend a signed prescription (new version + reason) | N | N | - | N | S* | S* | N | N | N | N | N | N | N | N | N |
| Cancel a signed prescription (reason) | N | N | - | N | S* | S* | N | N | N | N | N | N | R | N | N |
| View a prescription | O | O | - | S | S | S | R | S | S* | N | N | N | R | N | N |
| Verify a prescription by QR (public page) | A | A | - | A | A | A | A | A | A | A | A | A | A | A | A |
| Send a prescription to a pharmacy (consent tap) | O | O | - | S | N | N | N | S | N | N | N | N | N | N | N |
| Search the medicine database | N | N | - | N | A | A | A | N | N | N | N | N | A | A | N |
| Edit medicine rule data, import the medicine list | N | N | - | N | N | N | N | N | N | N | N | N | A | N* | N |
| Keep own templates and favourites | N | N | - | N | O | O | O | N | N | N | N | N | N | N | N |
Notes: S* amend/cancel = only the signing doctor. PU S* = a pharmacy sees a prescription only after the patient sent it there with consent (FR-RX-13). ADM N* = admin edits medicine data only while holding the medical lead role (CR-02); the action is logged under the ML role.

### M07 Health record vault
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Upload a report or image | O | O | - | S | S | S | N | S | S* | N | N | N | N | N | N |
| View a health record (vault, timeline, history) | O | O* | - | S | S | S | R | S | N | N | N | N | R | N | N |
| Share chosen items with a doctor, time-limited | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Revoke a share | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Delete an own upload (not signed clinical documents) | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Keep a wellness log | O | O | - | S | N | N | N | N | N | N | N | N | N | N | N |
| Confirm values read from a report | O | O | - | N | S | S | N | N | N | N | N | N | N | N | N |
| Receive and acknowledge a critical value alert | N | N | - | N | N | S | S | N | N | N | N | N | N | N | N |
Notes: PU S* = a lab uploads the report for its own order. FAD O* = dependants of the own family; another adult's record only through that adult's share (FR-ACC-10).

### M08 Payments
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Pay (sandbox) | O | O | - | S | N | N | N | S | N | N | N | N | N | N | N |
| See own payments, receipts, invoices, wallet | O | O | - | S | O | O | O | N | N | N | N | N | N | N | N |
| Ask for a refund | O | O | - | S | N | N | N | N | N | R* | N | N | N | N | N |
| Issue a manual refund | N | N | - | N | N | N | N | N | N | N | R* | N | N | R* | N |
| Reconcile gateway reports | N | N | - | N | N | N | N | N | N | N | A | N | N | A | N |
| Create a payout run from APPROVED withdrawal requests only | N | N | - | N | N | N | N | N | N | N | A | N | N | N | N |
| Approve a payout run (second person) | N | N | - | N | N | N | N | N | N | N | A* | N | N | A | N |
| Mark payout items paid (bank / MFS reference) | N | N | - | N | N | N | N | N | N | N | A | N | N | N | N |
| Ask to withdraw earnings | N | N | - | N | O | O | O | N | N | N | N | N | N | N | N |
| Decide a withdrawal | N | N | - | N | N | N | N | N | N | N | A | N | N | N | N |
| Adjust a wallet or token balance by hand | N | N | - | N | N | N | N | N | N | N | R* | N | N | N | N |
| Accept or decline a pass to a dearer doctor; pay the difference or keep it as a due (CR-08) | O | O | - | S | N | N | N | N | N | N | N | N | N | N | N |
| See and pay own open dues | O | O | - | S | N | N | N | N | N | N | N | N | N | N | N |
| See the dues list | N | N | - | N | N | N | N | N | N | S | A | N | N | A |A* |
| Waive a patient due (reason required) | N | N | - | N | N | N | N | N | N | N | R* | N | N | R* | N |
| See the ledger and money reports | N | N | - | N | N | N | N | N | N | N | A | N | N | A |A* |
| Change money settings (fees, model, refund rules) | N | N | - | N | N | N | N | N | N | N | N | N | N | A | N |
Notes: OPS R* = opens a refund request for a patient (support case). APR A* = without people (RL-12): sums, numbers, days, states and the kind of a line; never the name, the phone or the wallet of whoever paid. R* refunds and adjustments = above `money.two_person_threshold_taka` (default BDT 2,000) a second FIN or ADM user must approve. FIN A* = never the same user who created the batch. One payout mechanism (lead RT-10): a doctor asks to withdraw when the AVAILABLE balance is at least `payouts.min_withdrawal_taka`; FIN approves (balance re-checked under a lock); a finance batch (`payout_runs` + `payout_items`, 05 `/admin/payout-batches`) holds approved requests only; there is no payout-run job that pays "all balances"; a negative doctor balance (refund clawback, RT-01/02) is netted from later earnings and never paid.

### M09 Notifications, trust and support
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Read own notification centre | O | O | - | O | O | O | O | O | O | O | O | O | O | O | O |
| Edit message templates | N | N | - | N | N | N | N | N | N | N | N | A | N | A | N |
| File a complaint | O | O | - | O | O | O | O | O | O | N | N | N | N | N | N |
| Handle a complaint | N | N | - | N | N | N | S | N | N | A | N | N | S* | A | N |
| Use support chat, ask for a call-back | O | O | - | O | O | O | O | O | O | N | N | N | N | N | N |
| Answer support chats | N | N | - | N | N | N | N | N | N | A | N | N | N | A | N |
| Give a rating or consult feedback | O | O | - | N | S | S | N | N | N | N | N | N | N | N | N |
| Moderate reviews | N | N | - | N | N | N | N | N | N | A | N | N | N | A | N |
| Edit helplines and hospital lists | N | N | - | N | N | N | N | N | N | A | N | N | A | A | N |
| Work customer-care call tasks | N | N | - | N | N | N | N | N | N | A | N | N | N | A | N |
Notes: ML S* = complaints tagged clinical.

### M10 Doctor portal
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| See own queue | N | N | - | N | O | S | S* | N | N | N | N | N | N | N | N |
| Accept or decline an instant offer made to me | N | N | - | N | N | S* | N | N | N | N | N | N | N | N | N |
| Assign a queue entry by hand (manual assign) | N | N | - | N | N | N | R | N | N | N | N | N | N | N | N |
| Claim a duty-queue doctor-reviewed chat case | N | N | - | N | N | S | N | N | N | N | N | N | N | N | N |
| See patient history for the consult | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| Close a consult (after sign or "no prescription") | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| See own earnings and payouts | N | N | - | N | O | O | O | N | N | N | A | N | N | N | N |
| See doctor performance | N | N | - | N | O | O | O | N | N | N | N | N | A | A | A |
| Answer doctor-reviewed chats | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| Publish own health videos (upload, edit, withdraw own; CR-11) | N | N | - | N | O | O | O | N | N | N | N | N | N | N | N |
Notes: SUP S* = the whole shift queue with patient name, consult type and wait time; clinical detail only by opening the consult with a reason (R). DUT S* = lead RT-06: the server offers each waiting patient to ONE free duty doctor at a time for `queue.instant.accept_seconds`, then the next; only the offered doctor can accept; no broadcast list to all doctors.

### M11 Admin and settings
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| See the admin dashboard | N | N | - | N | N | N | N | N | N | S | S | N | S | A | A |
| Edit business settings | N | N | - | N | N | N | N | N | N | N | N | N | S* | A | N |
| Manage medicine rule data and the danger-sign list | N | N | - | N | N | N | N | N | N | N | N | N | A | N* | N |
| Manage coverage areas | N | N | - | N | N | N | N | N | N | A | N | N | N | A | N |
| Run a quality review of sampled consults | N | N | - | N | N | N | N | N | N | N | N | N | A | N | N |
| Edit website pages and blog | N | N | - | N | N | N | N | N | N | N | N | A | N | A | N |
| Run reports and exports | N | N | - | N | N | N | N | N | N | S | S | N | S | A | A* |
| Set brand (name, Bangla display name, logo, colour tokens; step-up, CR-12) | N | N | - | N | N | N | N | N | N | N | N | N | N | A | N |
| Report a clinical incident | N | N | - | N | A | A | A | A | A | A | N | N | A | A | N |
| Investigate and close an incident | N | N | - | N | N | N | S | N | N | N | N | N | A | A | N |
Notes: ML S* = clinical keys only (danger list, medicine rules, AI rule text, clinical AI switches). ADM N* = only while holding ML (CR-02). Rule data publish (lead RT-14): the publisher must differ from the author; single-person publish only while `SAMPLE_MODE=true`, and every such version carries the flag `rule_sets.sample_mode`; a named medical lead (ML role, BMDC number on file) and a second clinician are required before real use. Content editors may not edit `ai.helper.rule_text` alone: CE drafts, ML approves. APR A* = aggregate reports; no patient-level health data. OPS/FIN/ML S = tiles and reports of their own area; ML reports are de-identified.

### M12 The two AIs
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| See AI brief, live transcript, drafts, doctor prompts | N | N | - | N | S | S | N | N | N | N | N | N | R | N | N |
| Accept or edit AI drafts | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| See what the doctor changed in AI drafts | N | N | - | N | O | O | N | N | N | N | N | N | A | N | N |
| Use the patient helper | O | O | - | S | N | N | N | N | N | N | N | N | N | N | N |
| Send a helper chat to the duty doctor | O | O | - | S | N | N | N | N | N | N | N | N | N | N | N |
| Change AI switches and vendor | N | N | - | N | N | N | N | N | N | N | N | N | S* | A | N |
| See AI usage and cost | N | N | - | N | N | N | N | N | N | N | S | N | A | A | N |
| Run the AI evaluation set | N | N | - | N | N | N | N | N | N | N | N | N | A | A | N |
Notes: ML S* = clinical capability switches and rule text; vendor and cost switches are ADM. FIN S = cost only.

### M13 Services
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Order lab collection, medicine, nursing | O | O | - | S | N | N | N | S | N | N | N | N | N | N | N |
| See and update orders of own partner | N | N | - | N | N | N | N | N | S | N | N | N | N | N | N |
| Upload a lab report for an order | N | N | - | N | N | N | N | N | S | N | N | N | N | N | N |
| Manage partners and partner users | N | N | - | N | N | N | N | N | N | A | N | N | N | A | N |
| Track all orders | N | N | - | N | N | N | N | N | N | A | S | N | N | A | N |
| Buy a package or plan | O | O | - | S | N | N | N | N | N | N | N | N | N | N | N |
| Manage packages and plans | N | N | - | N | N | N | N | N | N | N | N | N | N | A | N |
| File an insurance claim (sample) | O | O | - | N | N | N | N | N | S* | N | N | N | N | N | N |
Notes: FIN S = money fields only. PU S* = the partner insurer of that claim.

### M14 Bionic perks
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Link a Bionic customer account (consent) | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Use coupon, reward tokens, wallet at checkout | O | O | - | S | N | N | N | N | N | N | N | N | N | N | N |
| See own reward token ledger | O | O | - | N | N | N | N | N | N | N | A | N | N | A | N |
| See own loyalty tier and discount | O | O | - | N | N | N | N | N | N | N | A | N | N | A | N |
| Manage perk tiers, coupons, invite rewards, token value, earn rules, loyalty tiers, customer types (step-up for token value, earn rules and tiers, CR-09) | N | N | - | N | N | N | N | N | N | N | S | N | N | A | N |
| Shop side reads any health data | N | N | - | N | N | N | N | N | N | N | N | N | N | N | N |
Notes: FIN S = view only. The last row is enforced by design: no endpoint returns health data to the shop side (FR-BNC-03).

### M15 Website and apps
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Read public website, blog, legal pages | A | A | - | A | A | A | A | A | A | A | A | A | A | A | A |
| Edit pages, blog, legal drafts | N | N | - | N | N | N | N | N | N | N | N | A | N | A | N |
| Sign in to the patient app or patient web | A | A | - | A | N | N | N | N | N | N | N | N | N | N | N |
| Sign in to the doctor app | N | N | - | N | A | A | A | N | N | N | N | N | N | N | N |
| Sign in to the doctor console | N | N | - | N | A | A | A | N | N | N | N | N | A | N | N |
| Sign in to the admin panel | N | N | - | N | N | N | N | S* | S* | A | A | A | A | A | A |
Notes: HW S* = admin web "Health worker" menu only (lead G8). PU S* = admin web "Partner" menu only (lead G9). A doctor who is also a patient uses a separate patient account in the patient app; the doctor app refuses any login without DOC, DUT or SUP (lead RT-17 / G-05, RL-13).

### M16 Health videos (CR-11)
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Watch health videos (patient app, patient web) | A | A | - | A | N | N | N | N | N | N | N | N | N | N | N |
| Report a video | O | O | - | O | N | N | N | N | N | N | N | N | N | N | N |
| Upload, edit and withdraw own videos | N | N | - | N | O | O | O | N | N | N | N | N | N | N | N |
| Upload company videos (publish at once) | N | N | - | N | N | N | N | N | N | N | N | A | A | A | N |
| Approve or reject doctor videos | N | N | - | N | N | N | N | N | N | N | N | N | A | A | N |
| Unpublish any video, handle reports | N | N | - | N | N | N | N | N | N | N | N | S* | A | A | N |
| Manage topics and video settings | N | N | - | N | N | N | N | N | N | N | N | A* | A* | A | N |
| See video reports and play numbers | N | N | - | N | O | O | O | N | N | N | N | A | A | A | A |
Notes: doctor videos need approval while `videos.doctor_needs_approval` is true (ASSUMPTION); a doctor can never approve own videos. CE S* = company videos only; doctor videos are unpublished by ML or ADM. CE A* = topics only; ML A* = `videos.disclaimer_text` (safety text). DOC O on play numbers = own videos. A suspended doctor or one whose BMDC expired has the videos hidden automatically.

## 4. Record-level rules (the policy check after the role check)

| ID | Rule | FR / source |
|---|---|---|
| RL-01 | A doctor may open a patient's record only while one of these holds: (a) the doctor is assigned to a consult with that person, from booking until `access.consult_window_days` after the consult closes (default 14, so the free report follow-up of FR-RX-12 works); (b) the patient shared items with the doctor and the share has not expired or been revoked (only those items); (c) an emergency access entry under RL-03, valid for `access.emergency_minutes` (default 30). | FR-DPT-02, FR-VLT-04, FR-FND-14, A16 |
| RL-02 | Inside a consult the doctor sees the profile, intake, voice note, current medicines and allergies, prescriptions and notes of the same person, minus items the patient hid (FR-ACC-10). Hidden items are never sent, not just greyed out. | FR-DPT-02, FR-ACC-10 |
| RL-03 | Emergency access (lead RT-04): only a duty doctor or duty supervisor of an ACTIVE shift (`emergency_accesses.actor_role` = `duty_doctor` or `duty_supervisor`); only for a person linked to the actor's OWN shift by an open consult, an instant queue entry, an open danger alert or a chat case of the shift (`context_type` + `context_id` checked by the policy, else 404); reason required (minimum 20 characters); window `access.emergency_minutes` (default 30); an instant alert to every admin (push + `emergency_access.opened` on `private-governance`); the patient sees it in "who opened my record" and gets a notice afterwards (`access.emergency_notify_patient`, default true); ML or ADM (never the opener) reviews it within `access.emergency_review_days` (default 1 day). Everyone else (any doctor off shift, ML, ADM, OPS) has no break-glass. | FR-FND-14 |
| RL-04 | Family: each adult of a family group sees and manages the family's dependant profiles. An adult never sees another adult's record unless that adult shares it. A dependant who reaches `accounts.own_account_age` (default 16) is offered a move to an own account; after the move, the former family adults lose access unless the new account holder shares. | FR-ACC-03, FR-ACC-05, FR-ACC-16, DR-01, DR-05 |
| RL-05 | Caregiver: acts only within the scope the patient chose (scopes: book, join calls, see prescriptions, see vault, pay, see recordings). Every caregiver action stores `acting_for_person_id` (02) and shows the "acting for" bar. Scope `consult_on_behalf` lets the caregiver give the per-consult consent (method `caregiver_on_behalf`, lead RT-03); `act_for` alone does not. The patient can end the link at any time; the caregiver's tokens lose that scope at once. | FR-ACC-04, FR-ACC-10 |
| RL-06 | Health worker (lead G8, RT-08): works in the admin web. Scope = an ASSIST SESSION (table `assist_sessions`, 02): it opens only after the patient (or the owner of the phone) reads back an `assist_session` code sent to their own phone, after an exact-phone lookup that returns only yes/no + initials (`opened_by` = `lookup_code`), or when the HW registers the patient with them present (`opened_by` = `registered_here`); the policy reads only persons with an `open` session; it covers booking, intake, checkout, payment and joining the assisted consult for that one person; it ends when the assisted consult closes, when the HW or the patient ends it, or at `expires_at` (`hw.assist_session_hours`, default 4, without a booking; key to add in 08). No patient search or list exists for HW. The consult record shows "assisted by". | FR-BKG-14 |
| RL-07 | Duty doctor: is offered one waiting patient at a time by the server (RT-06) and sees that entry's intake only after accepting it; sees doctor-reviewed chats routed to the duty queue of the current shift; sees critical value alerts of the shift. | FR-BKG-03, FR-AIP-06, FR-VLT-09 |
| RL-08 | Duty supervisor: sees the shift queue as a list (name, consult type, wait time, assigned doctor). Opening clinical content needs a reason (R). | FR-DOC-05 |
| RL-09 | Partner user: sees only orders whose `partner_id` equals the user's partner, and only the order fields in section 9.4. A partner user never searches patients. | FR-SVC-09 |
| RL-10 | Content editor: no permission touches a table marked sensitive. The CMS and template screens carry no patient data. Message templates hold placeholders only, never sample patient values. | F83, BR-09 |
| RL-11 | Operations and finance: see the person's name and contact, booking times, amounts and statuses; never clinical content (intake, notes, prescriptions, vault, transcripts) except an AUDIO-ONLY recording view for a linked complaint or an approved recording request, with a reason (OPS, FR-CALL-09, RT-41). Support threads hold only what the user typed there. | NFR-02 |
| RL-12 | Approver: aggregates only; any count under `reports.min_cell_size` (default 5) is shown as "under 5" so small groups cannot be re-identified. | FR-ADM-08 |
| RL-13 | Doctor app accepts only tokens with the `app:doctor` ability; patient app only `app:patient`. A patient account signing in to the doctor app gets a clear refusal. | FR-WEB-08 |
| RL-14 | Lists filter at the database query by the same policy (no fetching then filtering in memory). Every list is paginated. | NFR-01, NFR-03 |
| RL-16 | Consult consent paths (lead RT-03, RT-40, RT-13): the consult needs one `consent_records` row (context `consult`) by one of the four `method` values of 02: (a) `in_app_tick` by the patient or guardian; (b) `caregiver_on_behalf` by a caregiver with scope `consult_on_behalf`; (c) `patient_otp` in an assisted consult (the patient's `consent_proof` code; a health worker never ticks for the patient); (d) `doctor_verbal`, the doctor-recorded spoken consent at call start, allowed only when the booking was made by a caregiver, HW or acting-for adult. For (d) the call joins in `pending_spoken` mode: the recorder starts on the doctor's "agreed", the row (with `recording_offset_ms`) is written when the doctor confirms the yes on the recording, and only then does the consult go `in_progress` and the AI listener start; no confirmation within 2 minutes or a refusal deletes that recorded part. The doctor's own onboarding consent and an invited person's own call-terms tick are needed for them to join. | FR-ACC-07, FR-CALL-08 |
| RL-15 | Coverage (lead decision G20): emergency help (danger-sign check, emergency screen, helplines, nearest hospitals, AI danger path) works for everyone everywhere, signed in or not, inside or outside the coverage area. Only booking and paid services stop outside coverage, with a message. | FR-ADM-04, BR-14, FR-BKG-11, FR-NTF-07 |

## 5. Two-step login (FR-FND-04)

### 5.1 How it works per group (lead decisions G1, G2, G3 of 5 Dec applied)
| Group | First step | Second step | Library (checked 5 Dec) |
|---|---|---|---|
| Patient side (PAT, FAD, CG) | one-time code (OTP) by SMS to the phone number (in testing the code shows on the message log screen, K6) | account PIN (6 digits, set at sign-up, stored as a slow hash, checked on the server) OR device biometric; the account PIN is the same PIN as the app lock (G1) | own code for OTP and PIN; tokens by Laravel Sanctum |
| Staff side (DOC, DUT, SUP, HW, PU, OPS, FIN, CE, ML, ADM, APR) | phone + one-time code (G2; no password anywhere, RT-18) | authenticator app code (TOTP) or the staff PIN; one-time recovery codes for a lost authenticator | TOTP part: Laravel Fortify two-factor pieces (enable, confirm with a code, challenge taking `code` or `recovery_code`, used recovery codes replaced; checked 5 Dec, context7 `/laravel/fortify`). Fortify's login flow assumes a password, so the OTP first step and the PIN option are our own code reusing Fortify's TOTP provider |

- How biometric counts as the second step: the server cannot see a fingerprint or face. After a sign-in with OTP + PIN on a device, the app may enrol a device key kept in the phone's secure hardware and unlocked by biometric; later sign-ins on THAT device prove the key (signed challenge). On a brand new device the second step is always the PIN.
- ON by default for every new user of every role. The "turn off" screen asks for the current second step first and writes an audit row; turning it on again also writes a row (FR-FND-04 acceptance).
- Two-step OFF means: sign-in with the phone code only on a KNOWN device; a NEW device ALWAYS asks the account PIN (patients) or the second step (staff), even with two-step off (lead RT-22; this keeps FR-ACC-13 whole and replaces the earlier "phone code only, also on a new device" reading of G1). Decision D-SEC-2 for Joy: confirm this. Remaining RISK, stated plainly: on a device already trusted, anyone who holds the phone and receives the SMS can sign in (Concern C-15).
- Setting `two_step.roles_may_disable`: default PAT, FAD, DOC, DUT (CR-05, Joy's answer to JQ-01 on 6 Dec: "doctors and patients can do turn off, others are not, cause their roles if too important"). Only those four codes can ever be saved; every other staff role keeps two-step on.
- Rule (CR-05): a user may turn two-step off only when EVERY role the user holds is on the list. A doctor who also holds a staff role (for example SUP, ML or ADM) cannot. Adding a role that is not on the list turns two-step back on at once and asks for setup at the next sign-in (02 `user_two_factor` trigger). Staff screens show "Required by your role" instead of the switch (06 AD-01, AD-08 changes). D-SEC-1 is closed by CR-05.
- The second step stored per user is `totp` or `pin` only (`user_two_factor.method`; no `sms_code`, because an SMS second step repeats the SMS first step, RT-18).
- Forgotten PIN (G3): re-verify by phone code, then set a new PIN. Same for the app lock PIN (it is the same PIN). RISK: the reset itself is then one factor (the SMS), so a SIM swap can reset the PIN; controls: the reset signs out all other devices, sends a notice to every signed-in device, and a new device after a PIN reset cannot see recordings or download data exports for `security.pin_reset_cooloff_hours` (default 24) (proposal, Concern C-16).
- Staff with a lost authenticator: recovery code, or an ADM reset with a reason (logged, second admin for ADM accounts).

### 5.2 Brute force and lockout (all values are settings)
| Item | Default |
|---|---|
| OTP sends per phone number | 5 per 60 minutes, then refused with the wait time (FR-FND-05 acceptance: the 6th is refused) |
| OTP sends per device id and per IP | 10 per 60 minutes |
| OTP validity | 5 minutes, one use, 6 digits |
| OTP wrong attempts per code | 5, then the code is void |
| PIN wrong attempts | 5, then the account is locked for 30 minutes and the user is told by SMS log; 10 in 24 h = locked until a PIN reset by phone code |
| PIN resets per account | 3 per 7 days; more = support check |
| TOTP wrong attempts | 5 per 5 minutes (our `two_factor` limiter; Fortify's own is named `two-factor`) |

## 6. Sessions, devices and app lock

### 6.1 Tokens and sessions
- Mobile apps: one Laravel Sanctum personal access token per device install. `createToken(name, abilities, expiresAt)` stores only a SHA-256 hash; the plain token is shown once (checked 5 Dec, context7 `/laravel/sanctum`). Name = device id; abilities = `app:patient` or `app:doctor` plus scope abilities; `expires_at` = sign-in time + `sessions.mobile_max_days` (default 90 patient, 30 doctor). Idle limit: a token unused for `sessions.mobile_idle_days` (default 30 patient, 7 doctor) is refused (checked against `last_used_at`).
- Token storage on the phone: iOS Keychain / Android Keystore-backed secure storage only. Never in shared preferences, logs or crash reports.
- Web (Inertia: patient web, doctor console, admin): Laravel session cookie, `Secure`, `HttpOnly`, `SameSite=Lax`, CSRF on every form. Staff idle timeout `sessions.staff_idle_minutes` (default 30, NFR-01); patient web idle 60 minutes.
- Step-up (fresh proof) before sensitive actions: watch a recording, download a data export, change phone number, turn two-step off, emergency access, approve a payout batch or refund, publish rule data. Web and mobile: re-enter the PIN or TOTP (or device biometric key on an enrolled device), checked by the server, valid `sessions.step_up_minutes` (default 10). Laravel's own `password.confirm` middleware (checked 5 Dec) assumes a password, so we write an equal "confirm second step" middleware.
- Sign-out: deletes the current token (Sanctum `currentAccessToken()->delete()`, checked 5 Dec) and the device's push tokens.

### 6.2 Device list (FR-ACC-13)
- Each sign-in creates a `device_sessions` row (02): app, platform, device name, fingerprint hash, push and VoIP tokens (encrypted), trusted time (after code + PIN), last seen, last IP (truncated to /24 for display). The Sanctum token row carries `device_session_id`, so revoking a device revokes its tokens.
- The device list shows all rows; "sign out" revokes that device's tokens and push tokens. A new device sends a "new sign-in" notice to the other devices (push + SMS log).
- Several family accounts on one phone (FR-ACC-16): each account keeps its own token in secure storage; switching needs the app lock, not a new sign-in. Fraud rules must not count them as abuse (FR-FND-12): one device with accounts that all belong to one family group is allowed up to `family.max_members` for the ACCOUNT COUNT only; coupon, first-purchase and invite rewards stay one per device per period (RT-49).

### 6.3 App lock (FR-ACC-12; doctor app by CR-03)
- The account PIN (6 digits, same PIN as the second step, G1) or fingerprint / face (platform biometrics). Asked on cold start and when returning from background after `app_lock.background_seconds` (default 60). Forgotten PIN: phone code, then a new PIN (G3, section 5.1).
- CR-03 (Joy, 6 Dec, JQ-05): the doctor app gets the same app lock (PIN or biometric), screens DA-53 App lock and DA-54 Set/reset PIN (lead G16; drawn by A3). Prescription signing by session (section 12) leans on it.
- Offline cache (RT-39): health data kept for offline use (prescriptions, reminders, emergency info, the last vault list) is stored encrypted with a key held in Android Keystore / iOS Keychain, released by biometric or by a local PIN check with hardware-backed attempt limits; the server PIN hash never leaves the server. Exact cached items are listed in 06 (A3).
- The app lock protects the device session only; it does not replace the server checks. Screens with health data set "secure" flags (Android FLAG_SECURE, iOS blur on app switcher) so the task switcher does not show content. Exact packages are chosen in build readiness.

### 6.4 Account move to a new phone number (FR-ACC-14)
1. Normal path: signed in, step-up PIN, OTP to the OLD number and OTP to the NEW number, then the switch. Both numbers get a notice; the old number gets a 72-hour "this was not me" link that freezes the account.
2. Old SIM lost (lead decision G11): OTP to the new number opens a support check task in operations. Evidence: a photo of the NID or birth certificate + a video selfie check with support, matched against the profile (name, birth date) and one recent consult or payment detail. Proposal on top: a second OPS or ADM user approves. All existing tokens are revoked at the switch. The evidence photos and video are identity data: kept encrypted, seen only by OPS on that task, deleted `accounts.phone_move_evidence_days` (default 30) after closure (Concern C-07, owner Joy + operations).
3. A phone number freed by a move is blocked from new sign-ups for `accounts.number_reuse_block_days` (default 90), against recycled-number takeover (A0 M5).

## 7. Threat model (STRIDE per asset)

S spoofing · T tampering · R repudiation · I information disclosure · D denial of service · E elevation of privilege. Each threat has its control; "Test" names how the control is proven in Stage 4.

### 7.1 Accounts and sessions
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T01 | S | SIM swap or recycled number gives a stranger the OTP | OTP + account PIN while two-step is on; new-device notice; number reuse block; after a PIN reset by phone code, a cool-off on recordings and exports (5.1); residual risk for users who turned two-step off (C-15) | new phone with OTP only cannot open an account that has two-step on |
| T02 | S | OTP or PIN guessed by brute force | limits in 5.2; codes one-use, 5 minutes | 6th OTP send refused; 6th PIN try locks |
| T03 | S | Staff account taken over by SIM swap (staff first step is the phone code, G2) | TOTP or PIN second step on by default; C-01 recommends staff cannot turn it off; new-device notice; admin sees staff sign-ins from new devices | staff sign-in with phone code only fails while two-step is on |
| T04 | I | Token stolen from a phone backup or log | secure storage only; no tokens in logs; idle expiry; device list sign-out | log scan test finds no token pattern |
| T05 | E | Patient token used against doctor endpoints | token abilities (`app:patient` vs `app:doctor`) + role check | patient token on a doctor route returns 403 |
| T06 | R | User denies changing consent or two-step | audit + consent log rows with version and device | rows exist for each change |
| T07 | S | Shared family phone: one adult opens another adult's data | each account own token + app lock on switch; no shared session | switching asks the app lock |

### 7.2 Health records (profiles, vault, notes, timeline)
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T08 | I | Id guessing (IDOR) | UUID v7 + policy on every record; 404 for not allowed | 10 sampled cross-user ids return 404 |
| T09 | I | Doctor browses patients without a consult, or uses break-glass on a neighbour or a known person | RL-01; break-glass only for DUT/SUP on an active shift and only for a person linked to that shift (RL-03), 30 minutes, instant admin alert, patient told | doctor without consult gets 404; break-glass on an unlinked person gets 404 |
| T10 | I | Caregiver sees beyond the chosen scope | scope abilities checked per request | out-of-scope item hidden |
| T11 | I | Health data in logs, errors, analytics | log allowlist (section 8.6); no ad pixels or analytics SDKs on patient pages (BR-09) | log grep of a full journey finds no clinical text |
| T12 | T | Malicious file (malware, script in PDF, image exploit) | type check by content, re-encode images, antivirus scan before the file is usable (section 8.5) | EICAR test file is refused |
| T13 | I | Push or SMS text reveals a diagnosis | notification text policy: no clinical content in any push, SMS or email; deep link behind sign-in (A0 M13) | template lint refuses clinical placeholders |
| T14 | I | Database or disk copy leaks | sensitive fields encrypted at rest (section 8.4), encrypted backups, disk encryption on the host | DB column holds ciphertext |
| T15 | T | Silent change of a past clinical note | notes and prescriptions versioned; audit before/after; signed items immutable (BR-13) | update attempt on a signed row fails |

### 7.3 Call recordings and transcripts
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T16 | S | Outsider joins a consult room | LiveKit token minted per user per consult, room name = consult public id, short TTL, explicit grants (section 11) | token for another room fails |
| T17 | I | Recording downloaded and shared | stream-only (HLS with short-lived signed segment URLs), no download endpoint; watermark with viewer id (proposal) | download route does not exist; URL expires |
| T18 | I | Staff watch recordings out of curiosity | purpose tied to a complaint, incident, quality sample or approved request; OPS and SUP audio only; video for them only with a second person's approval; reason + log row; monthly staff-view report (RT-41) | view of an unlinked consult = 404; OPS video request refused |
| T19 | I | Patient replay after the window | server checks `recordings.patient_replay_days` per request | day 8 refused (FR-CALL-09) |
| T20 | T | Recording file replaced or edited | object key per track, SHA-256 stored at `egress_ended`, object lock / versioning on the bucket | hash check job |
| T21 | I | Transcript published to the patient by accident | AI agent token: `canPublish=false`, `canPublishData=false`, `hidden=true` set explicitly (omitted grants are allowed by LiveKit, checked 5 Dec); transcript goes only to the doctor channel | patient client receives no transcript data |
| T22 | D | Recording storage fills the disk | per-track egress, no compositing by default, size alerts, retention job (A2 tech fact-check item 1) | alert fires at 80% |

### 7.4 Prescriptions
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T23 | S | Someone signs as a doctor on an unattended device | session sign + app lock on the doctor app (CR-03, screens DA-53, DA-54) + recent-activity rule (section 12) | expired session cannot sign |
| T24 | T | Signed prescription changed after signing | canonical JSON hashed and sealed with the platform signing key; amend = new version; QR verifies the seal | edited row fails QR verify |
| T25 | S | Forged paper or PDF prescription | QR verify page shows valid / cancelled / not found with doctor name, BMDC no., date; never the medicines (A0 M16) | fake code shows "not found" |
| T26 | I | QR codes enumerated to harvest data | verify code = random 128-bit; rate limit per IP; page shows no patient name in full (initials + age band) | 31st call/min refused |
| T27 | E | AI or a non-doctor puts a medicine on a signed prescription | only DOC/DUT with the consult may sign; AI drafts are suggestions until the doctor applies and signs (BR-02) | API refuses sign from any other role |
| T28 | T | Rule engine bypassed (blocked drug, List A in audio) | rule check runs again at sign time on the server, not only in the UI | blocked drug sign fails (FR-RX-03) |
| T29 | R | Doctor denies signing | signature row: doctor id, session id, device id, time, IP, hash, optional local biometric flag | row present |

### 7.5 Money (payments, ledger, refunds, payouts, wallet, tokens)
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T30 | S | Forged payment success (fake IPN or edited return URL) | IPN never trusted alone: server calls the SSLCommerz validation API with `val_id` and checks status, `tran_id`, amount and currency against our row (section 10) | forged IPN leaves the payment unpaid |
| T31 | T | Amount tampered on the client | server prices every checkout from settings; client sends ids only | modified amount ignored |
| T32 | T | Double charge or double refund on retry | idempotency keys; unique `tran_id`; refund state machine | repeated request returns the first result |
| T33 | E | Finance user pays themselves or refunds a friend | two-person rule above threshold; creator cannot approve; payout to verified bank details only; audit | same-user approve refused |
| T34 | R | Ledger edited to hide a loss | ledger rows insert-only (no update/delete grant); every posting balances against a named account; refunds are NEW balanced entries (partial allowed, total refunded never above the amount paid), the doctor's share comes back by a clawback line (lead RT-01/02) | update on ledger fails; posting-map table test sums to zero |
| T35 | T | Rounding drift (floats) | integer whole taka everywhere, one money helper, half up (BR-11) | 7.5% of BDT 499 = BDT 37 |
| T36 | E | Coupon, invite or token abuse | fraud signals (FR-FND-12); per-user caps; tokens expire; ledger | seeded abuse shows in queue |
| T37 | S | Withdrawal below minimum, double payout, or payout to a changed bank account | one payout mechanism (RT-10): request allowed when the AVAILABLE balance is at least the minimum, re-checked under a lock at approval and at the run; runs pay approved requests only; bank detail change needs step-up and `payouts.bank_change_cooloff_hours` before payout | below-minimum refused; second payout of the same request refused |

### 7.6 AI
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T38 | E | Prompt injection in patient text makes the helper prescribe | refusal rules enforced by output checks, not only by the prompt; deterministic danger matcher first; no tools that act (07-ai.md) | dose-change prompts refused 100% |
| T39 | I | Identifiable health data sent to a vendor that keeps or trains on it | stated honestly (RT-12): call audio and transcripts carry spoken identity; only the structured job fields are pseudonymised; vendor adapter only after no-retention, no-training terms and a DPA (C-05, C-19); self-hosted STT preferred for real audio; test data only now | payload inspector shows no name/phone/NID in the structured fields |
| T40 | T | AI invents a medicine or finding (hallucination) | every draft item needs a source transcript line; items without one are marked; doctor signs | item without source flagged |
| T41 | D | AI service down blocks care | "AI unavailable" path; doctor works manually; no clinical step waits on AI | stop AI service, consult completes |
| T42 | I | AI service reached from the internet | private network only; service token; no public port | port scan shows nothing |
| T43 | E | Missed danger sign in the patient helper | deterministic phrase list (ML data) runs before any model; evaluation gate = 100% recall on the set | evaluation report |

### 7.7 Admin settings, roles, audit and consent logs
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T44 | E | Admin account takeover changes roles or fees | TOTP; step-up for role and money settings; new-admin-device notice; audit | role change without step-up refused |
| T45 | T | Audit or consent log edited | DB role of the app has INSERT and SELECT only on these tables + a trigger refusing UPDATE/DELETE; `row_hash` per row and a daily `audit_seals` row (02 design, RT-19) | UPDATE fails; seal check alerts |
| T46 | R | "I did not change that setting" | settings history with who, when, before, after (FR-ADM-02) | history row |
| T47 | T | A clinical rule (danger list, medicine rule) changed silently | versioned data, publish step by ML, new version applies to new prescriptions only (FR-ADM-03) | old prescriptions keep their version |

### 7.8 Partner APIs and the Bionic link
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T48 | I | Partner sees other partners' orders or searches patients | RL-09; partner tokens carry `partner_id`; no patient search endpoint | other partner's order = 404 |
| T49 | I | Bionic shop learns who uses the health app | perks flow in only: the shop pushes a signed tier feed of hashed phones, or the patient brings a one-time code; nothing flows out (FR-BNC-03, A0 M14) | no outbound call to the shop exists |
| T50 | S | Fake partner report uploaded to a patient vault | partner upload only against an open order of that partner; file scan; patient sees "from partner X" | upload on a closed order refused |

### 7.9 Webhooks in and out
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T51 | S | Fake LiveKit webhook ends a call or marks a recording done | verify the `Authorization` JWT and the SHA-256 of the raw body (checked 5 Dec, LiveKit docs) | unsigned call returns 401 |
| T52 | S | Replay of an old webhook | event id stored, duplicates ignored; for our outgoing webhooks, timestamp in the signature and a 5-minute window | replayed event ignored |
| T53 | D | Webhook flood | per-source rate limit; queue the work, answer fast | flood does not slow the API |
| T54 | I | Our outgoing webhook leaks data to a wrong URL | partner webhook URLs set by ADM only, HTTPS only, payload = ids + status, never clinical text | payload contract test |

| T55 | S | Health worker uses the lookup to find out who is a patient, or acts without the patient agreeing | exact phone only, yes/no + initials, rate limit `hw_lookup`, every lookup in `access_logs`; nothing happens without the patient's own code (RL-06) | lookup returns no data beyond initials; booking without an active session = 404 |
| T56 | S | Caregiver or HW creates consent the patient never gave | consent paths in RL-16: caregiver only with `act_for`; HW only with the patient's own code; spoken consent recorded by the doctor and confirmed on the recording | join token refused without one of the four paths |
| T57 | T | Late payment after the slot hold creates a paid booking with no slot or a double booking | late-payment rule in section 10 (re-take if free, else automatic full refund) under a slot row lock (RT-09) | late IPN on a taken slot gives a refund, not a second booking |
| T58 | E | Seed or reset wipes a live system | commands only, refused outside local/testing or without `SAMPLE_MODE=true`; no HTTP route (RT-07) | route-coverage test finds no seed/reset route; command refuses with production env |

Total: 58 threats, each with a control and a test.

### 7.10 Spec review additions (6 Dec)
| Id | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T57 | T | A doctor uploads unsafe or wrong medical content as a health video | admin approval before patients see it (ASSUMPTION), disclaimer on every video, patient reports, unpublish, publisher name + BMDC shown | an unapproved doctor video returns 404 to a patient |
| T58 | E | A video upload carries malware or a huge file | type sniffing, `videos.max_upload_mb` and `videos.max_minutes`, transcode in the isolated media worker, only renditions are served | an oversized or non-video file is refused |
| T59 | T | A patient changes the fee difference or skips a due | difference computed on the server from `fee_schedules`; the decision endpoint is idempotent; a booking with open dues cannot confirm without paying them | a crafted lower amount is ignored; the next booking stays unconfirmed |
| T60 | S | Brand change makes the app look like another service, or unreadable | ADM only, step-up, contrast check, audit row, `brand_version` history | a low-contrast colour is refused |
| T61 | E | A staff member turns two-step off through an old patient-side habit | the off endpoint checks every role of the user against the list; a staff role added later turns it back on | a doctor with SUP gets 403 |

## 8. Controls

### 8.1 Input validation
- Every write goes through a Laravel Form Request (server) with explicit rules; unknown fields are dropped. Mobile and web validation is for usability only.
- Phone numbers normalised to E.164 (+880). Free text limited (`text.max_chars` per field). Bangla text allowed; control characters stripped.
- Output encoding by the frameworks (React escapes; Blade not used for user HTML). CMS rich text sanitised with an allowlist on save.

### 8.2 Server authorisation
- Laravel Gates for role permissions (from the permission set table) + Policies for record rules (section 4). One `authorize()` per action in the Actions/Services layer, so the API and Inertia share it.
- Automated check: a test walks every route and fails if a route has no policy or permission middleware (route coverage test).
- Broadcast channels authorised by the same policies (05-api.md section 5).

### 8.3 Rate limits (defaults; all are settings)
Laravel named rate limiters keyed by user id, or by IP for guests (pattern checked 5 Dec, context7 `/laravel/docs`).
| Limiter | Default |
|---|---|
| `otp_send` | 5 per phone per 60 min; 10 per device and per IP per 60 min |
| `otp_verify`, `pin_verify` | 5 per code / per 30 min per account |
| `second_step` (PIN or TOTP after the phone code, all roles) | 5 per 30 min per account |
| `two_factor` | 5 per 5 min |
| `api` (signed in) | 120 per minute per user |
| `public` (guest: doctor search, CMS) | 60 per minute per IP |
| `qr_verify` (guest: prescription QR check) | 30 per minute per IP |
| `booking_write` | 10 per hour per user |
| `upload` | 30 per hour per user |
| `ai_helper` | 30 messages per hour per user; 200 per day |
| `hw_lookup` | 20 per hour per health worker; 3 per phone number per day (RT-08) |
| `webhooks` | 300 per minute per source |
| `exports` | 5 per day per user (data export, reports) |
| `doctor_registration` (guest: a new doctor application) | 10 per day per IP (plan-WP-11 decision 5, R7) |
Responses over the limit: HTTP 429 with a problem body and `Retry-After` (05-api.md).

### 8.4 Encryption
- In transit: HTTPS (TLS 1.2+) for web and API, WSS for Reverb, DTLS-SRTP for LiveKit media (WebRTC standard). HSTS on all hosts. Mobile apps refuse plain HTTP (FR-FND-03).
- At rest, layer 1: host disk encryption + encrypted database backups + bucket server-side encryption.
- At rest, layer 2 (application): Laravel `encrypted` casts on sensitive columns (checked 5 Dec: values are encrypted with the app key, need TEXT columns, and cannot be queried or searched). Key rotation with `APP_PREVIOUS_KEYS` (checked 5 Dec). Proposal: a separate data key (`DATA_ENCRYPTION_KEY`) for health columns, not the cookie key, so rotating one does not touch the other (build readiness decides).

02 section 1 Conventions, row "Encryption per field", is the AUTHORITY for which column is encrypted and which stays plain (RT-20); the table below is a security summary of it and must not differ. Where it seems to, 02 wins and this table is corrected.

| Encrypted field (column-level) | Why |
|---|---|
| NID number (+ a keyed hash "blind index" if search is needed) | restricted class in the government's own framing (R4 4.3) |
| address lines | personal data, not needed for queries |
| conditions free text, allergy notes (free text), intake answers, voice-note transcript | health data |
| consult notes (SOAP), care plan text, doctor-reviewed chat text, in-call chat text | health data |
| diagnosis free text on prescriptions | health data (a coded diagnosis, if added later, stays plain for reports) |
| AI drafts, AI live transcript lines, helper conversations | health data |
| doctor bank account numbers | money |
| two-factor secrets and recovery codes | Fortify stores them encrypted |
| OTP and PIN | never stored plain: OTP as a short-lived hash, PIN as a slow password hash (not reversible) |
Kept plain (needed for queries; decided per field, RT-20): ids, phone hash (login lookup; the phone itself is encrypted with a blind index, 02), names, birth date, sex, district/upazila, drug codes and names on prescription items, allergy substance generic (`person_allergies.substance_generic`, needed by the allergy rule check), condition codes (`person_conditions.code`), numeric observation values and units (`observations.value_num`, needed by critical-value checks and trends), statuses, amounts, timestamps. These plain health columns are protected by disk and backup encryption, the record policies and `access_logs`, not by column encryption.
- Files: every object (reports, voice notes, recordings per track, exports, PDFs) uses bucket encryption plus an application envelope key per object for recordings and voice notes (proposal; build readiness picks the method).

### 8.5 File uploads (FR-VLT-01, FR-CALL-06, FR-BKG-08)
1. The client reduces large files first (image re-encode, PDF compression to `uploads.target_kb`), shows the preview, the user confirms (FR-VLT-01).
2. Server issues a short-lived upload URL limited to the declared size and type (`uploads.allowed_types`, default JPEG, PNG, HEIC, PDF; audio AAC/OPUS/M4A for voice notes).
3. On completion: type check by file signature (magic bytes), not by extension or client MIME; size check; images re-encoded server-side and stripped of EXIF (GPS); PDFs checked for active content (JavaScript, embedded files) and refused if present.
4. Antivirus scan (ClamAV in a container of its own that reaches nothing; its signatures come through a second container that never sees a file) in a queue, for every file that is kept as it came: PDFs of doctors, original PDFs of reports, voice notes, files of the bank. Until the scanner said clean the file is "being checked" and leaves by no way: `FileStore` refuses it. Scanner away, slow, or its signatures older than `uploads.scan_signatures_days`: files wait, the health line is red, nothing passes. A file past a limit (size unpacked, layers, number of files, time) was not read to the end: it is `unchecked`, goes to nobody and is treated as a refused one, with other words. The scanner has to prove this (EICAR found, a file with too many layers reported, a good one passed) to each worker at its start, every ten minutes and with new signatures; else it counts as away. A clean file is scanned again when it is asked for and its signatures are older than `uploads.scan_again_days`. A refused file is never opened again; its content goes after `uploads.refused_keep_days`; the uploader and the admins hear of it. What we draw again from its pixels or make ourselves is not scanned.
5. Stored under a random key in a private bucket; served only by signed URLs that expire in `files.url_minutes` (default 5), with `Content-Disposition` and a separate file domain (no cookies).

Documents of a doctor (application, credential renewal; CR-11-13): JPEG, PNG or PDF, never HEIC. A picture is drawn again by the server and skips the antivirus scan. A PDF is refused when it is encrypted, holds active content (an open action included), is longer than `doctors.document_max_pages`, or its pages cannot be counted; a kept PDF waits for the scanner (4). The doctor may open an own PDF only within `doctors.own_document_open_hours` of the upload, and no link outlives that end (CR-32). Views of these documents are recorded in `audit_logs`, not `access_logs`.

### 8.6 Logging without health data
- Logs carry: request id, route name, actor id, role, record public ids, status, timing. Never: request bodies, OTPs, PINs, tokens, names, phone numbers (masked to last 3 digits), clinical text, file names given by users, AI prompts or outputs.
- A log processor with an allowlist of context keys drops anything else; a test feeds a full journey and greps the logs for seeded clinical phrases.
- Crash reporting (if used) runs with the same scrubbing and with no request bodies; the vendor choice waits for build readiness and goes on the processor list (Concern C-04).

### 8.7 Audit log (FR-FND-02, NFR-09)
- One `audit_logs` row per create, change and delete of health, money, consent, role and settings data, and per sensitive READ (record opened by staff or a doctor, recording view, export, emergency access).
- Fields as `audit_logs` in 02: time (UTC), actor id, actor role, `acting_for_person_id`, `device_session_id`, action, subject type and id, before and after, reason, request id, IP. Before/after hold CHANGED FIELD NAMES and non-personal values only; a personal or health value is written as "<changed>" plus a keyed hash, never the raw value, so the audit log never blocks erasure (RT-11).
- Reads of sensitive records go to `access_logs` (basis: own, acting_for, consult, share, emergency, partner_order, staff_permission); recording plays go to `recording_access_logs` (RT-19).
- Append-only: the app's DB user has INSERT and SELECT only, plus a trigger that refuses UPDATE and DELETE; each row stores `row_hash`; a daily `audit_seals` row hashes that day's rows in order and links to the previous seal; a daily job re-checks the seals and alerts on a difference (one tamper design, RT-19). Same append-only rule for `consent_records`.
- Retention: longer than the data it proves (`retention.audit_logs.years`, default 7) (A0 M2, PDPA s.19 processing records at least 5 years).

### 8.8 Backup and restore (FR-FND-06)
- Database: nightly full dump + continuous WAL archive; files: bucket versioning + nightly copy to a second bucket. All encrypted; keys not stored with the backups.
- Restore proof: a scheduled job restores the last backup into a scratch database and compares row counts and the audit hash chain (FR-FND-06 acceptance); result shown on the admin status page.
- Deletion propagation (PDPA s.14): erasures are recorded in `deletion_logs` AND each entry is copied on write to a separate append-only store (a bucket with object lock, outside the database backups), because a restore of last week's database also restores last week's deletion log (RT-34). Any restore replays that external log before the system goes live again.

### 8.9 Secrets
- Secrets only in `.env` files on the server, filled by Joy (NFR-01, intent: "I never type secrets"). `.env` is git-ignored; a `.env.example` lists keys with empty values.
- Mobile apps hold no server secrets (only public config). LiveKit API secret, SSLCommerz store password, FCM service account, APNs key, AI vendor keys live only on the server.
- CI scans for secrets on every push (tool chosen in build readiness).

### 8.10 Platform hygiene
- Security headers: CSP (no inline scripts except Inertia's with nonce), HSTS, `X-Content-Type-Options`, `Referrer-Policy: same-origin`, `Permissions-Policy` limiting camera/microphone to the call pages.
- No third-party scripts, pixels or tag managers on patient pages, the patient app or the doctor app (BR-09, A3 D6). The public marketing pages may hold none either in this build (FR-WEB-01 acceptance: "no ad pixels").
- Dependency checks (composer audit, npm audit, pub outdated, pip-audit) in CI; OWASP ASVS level 2 checklist (NFR-01) is the Stage 4 security review list.

## 9. Privacy

### 9.1 Data types, purpose and retention (all retention values are settings; defaults proposed)
| Data class | Examples | Purpose | Default retention | Clock starts |
|---|---|---|---|---|
| Account and contact | name, phone, birth date, sex, area, language | run the account, identify the patient (BMDC 5.2) | account life + 1 year | account closed |
| Identity extras | NID number, address | optional identity, home services | account life | account closed |
| Consent records | ticks, text versions, consult consents | prove consent (PDPA s.5(4)) | longer of 7 years or the data it covers | record created |
| Clinical record | intake, notes, prescriptions (all versions), referrals, vault items, observations | care, doctor's duty to keep records (BMDC 5.2.5, 5.8.2) | 5 years (BR-07, open: Concern C-03) | last activity of that person |
| Call recordings (per track) | audio + video | quality, safety, disputes, patient replay | 5 years (BR-07) | call end |
| Transcripts and AI drafts | live lines, SOAP draft, prescription draft, diff | help the doctor, quality of the AI | transcript and drafts 1 year; diffs (no raw text) 5 years | consult closed |
| Patient helper chats | messages, triage level | answer, safety review | 1 year | last message |
| Payments and ledger | payments, refunds, invoices, payouts, tokens | money, tax | 7 years (accountant to confirm) | transaction |
| Support and complaints | threads, complaints, incidents | service, BMDC 7.5 grievance | 5 years | closed |
| Device and security logs | devices, sign-ins, OTP log | security | 1 year; OTP message log 30 days | event |
| Audit log | see 8.7 | accountability | 7 years | event |
| Marketing-type data | tick 2 (offers), invite codes | offers, only with tick 2 | until withdrawn | withdrawn |
The retention job deletes on expiry and writes `deletion_logs` (FR-FND-09). Where a row must legally stay (finance 7 years, consent proof, audit), the person is PSEUDONYMISED instead: the `persons` / `users` row becomes a tombstone (status `pseudonymised`; name, phone, NID, address, photo removed; a keyed hash kept so a later legal request can be matched); finance, consent and audit rows keep pointing at the tombstone id (lead RT-11). The sweep order: files, clinical rows past retention, then contact and identity fields, then the tombstone. A legal hold flag on a person or consult stops deletion (complaint, incident, court request) and is set only by ADM with a reason.

### 9.2 Consent model
- Sign-up: at most two ticks (DR-02). Tick 1 (required): terms + privacy + call recording + AI listening (D1). Tick 2 (optional): product improvement + offers. Each stored with text version and text hash. The consent list is data so it can be split later (FR-ACC-06).
- Per consult: explicit consent row before the call token is issued (FR-ACC-07, BMDC 5.4), by one of the four `consent_records.method` paths in RL-16 (`in_app_tick` by patient or guardian; `caregiver_on_behalf` with scope `consult_on_behalf`; `patient_otp` in an assisted consult; `doctor_verbal` at call start, confirmed on the recording) (lead RT-03, RT-40).
- At every call start everyone sees and hears the plain note "this call is recorded" (independent of the AI indicator switch), so people who sit beside the patient are told (RT-13).
- Invited family members and other invited users tick the call terms (recording + AI) in their own words before they join; family adults give their own consents at their own sign-up (RT-13).
- AI listening can be withdrawn alone (lead RT-42, see 9.3); the consent data therefore keeps `ai_listening` as its own purpose inside the tick-1 bundle (02 `consent_records.purpose`, FR-ACC-18).
- Re-consent at next sign-in after a text version bump (FR-ACC-08).
- Doctors: a REQUIRED onboarding consent for their own voice and face being recorded and AI-processed, given in the doctor application and re-given after a text change; without it the doctor cannot get a join token (lead RT-13; A0 M20; biometric data, PDPA s.2(21)). Stored in `consent_records` (02 to add the context `doctor_onboarding` and the document key).
- Children: guardian consents for a dependant (FR-ACC-05).

### 9.3 Data rights flows (FR-ACC-11)
| Request | Flow | Result |
|---|---|---|
| Download my data | patient asks (step-up) > job builds a zip: JSON (FHIR-shaped) + PDFs of prescriptions + vault files + consent history (recordings excluded; they go through the recording request) > notice > signed link valid 24 h, 3 downloads | file, logged |
| Correction | patient asks with text > OPS routes: profile fields fixed by OPS with audit; clinical content routed to the authoring doctor, who amends (never edits) | amended version or a reasoned refusal, in 30 days (PDPA s.12 notice) |
| Deletion | patient asks > OPS checks holds and records the doctor must keep (BMDC 5.8.2) > deletes what may be deleted, restricts the rest (hidden from all but legal hold), pseudonymises the person to a tombstone where finance, consent or audit rows must stay (RT-11), closes the account if asked | deletion log row (also in the external append-only log); the patient gets a list of what was kept and why |
| Withdraw tick 2 | any time in settings | offers stop at once |
| Withdraw AI listening only | FR-ACC-18, CR-07 (Joy, 6 Dec; D1 unchanged): from privacy settings, for self or a dependant; AI off for that person's consults (no listener, transcript, drafts or model brief); recording and the service go on; give it back any time | consent row `withdrawn` for the `ai_listening` purpose; doctor sees "AI off for this patient" (Concern C-18) |
| Withdraw tick 1 | lead decision G4: withdrawing the required consent opens the account close / deletion request (the service needs recording + AI under D1); the deletion row above then applies | deletion request created, user told what is kept and why (Concern C-02) |
| Who opened my record | the access log screen (section 3, M01) | list of staff and doctor openings |

### 9.4 Minimum data to partners and outside services
| Receiver | Gets | Never gets |
|---|---|---|
| Partner lab | order id, patient name, phone, collection address and time, tests ordered, age and sex (needed for reference ranges) | diagnosis, notes, other reports |
| Partner pharmacy | the sent prescription (after the consent tap), patient name, phone, delivery address | other prescriptions, vault, notes |
| Nursing / physio partner | name, phone, address, service, the patient's own note for the visit | clinical record |
| Partner clinic | booking, name, phone, reason typed by the patient | clinical record unless the patient shares |
| Partner insurer (sample) | claim fields the patient filed | anything else |
| Bionic shop | nothing (inbound tier data only) | any health or usage data |
| SSLCommerz | amount, transaction id, customer name, phone, email as the gateway requires | anything clinical; product name sent as a generic "Health service" |
| FCM / APNs | device token, generic notification text, ids | clinical text |
| AI vendor (only when switched on, test data now) | the consult's audio and transcript, which ARE identifiable (spoken names, ages, places, sometimes numbers; RT-12), plus pseudonymised structured fields (alias, age band, sex, medicine list) | name, phone, NID, address as structured fields; anything for training or retention (written terms + DPA, C-05, C-19) |
| SMS gateway (later) | phone, generic text, OTP | clinical text |

### 9.5 Data Protection Act 2026: points to check (concern list, not legal advice; source R1 section 5)
| # | Point | What the design does now | Open for |
|---|---|---|---|
| P1 | Health, biometric (voiceprint, face) data are sensitive; need specific explicit consent or another s.7 ground | tick 1 names recording + AI explicitly; per-consult consent | adviser: is one bundled required tick "specific" enough? (Concern C-02) |
| P2 | Burden of proof of consent on us (s.5(4)) | consent rows with text version + hash, append-only | none |
| P3 | Child = under 18 (s.2(19), s.9); our own-account age is 16 | age is a setting; guardian path exists | adviser: 16 vs 18 (Concern C-06) |
| P4 | Rights: access, portability, correction (30-day notice), erasure, propagation incl. backups with an immutable log (ss.10-14) | flows in 9.3; deletion log re-applied after restore | none |
| P5 | Explanation of automated decisions (s.11(3)); notice before automated processing | AI never decides; triage shown as "AI suggestion"; doctor decides | adviser: is triage an automated decision? |
| P6 | Processors under contract; fiduciary stays liable (s.8) | processor list kept (hosting, FCM/APNs, SSLCommerz, AI vendor, SMS, email) | Joy: contracts before real data |
| P7 | Security measures incl. encryption, pseudonymisation, restore testing (s.17) | sections 8.4, 8.8; AI pseudonymisation of structured fields only (audio stays identifiable, RT-12) | none |
| P8 | Retention no longer than needed (s.18); processing records 5 years (s.19) | retention per class (9.1); audit 7 years | adviser: clinical retention period (Concern C-03) |
| P9 | Breach notice to the Authority (s.20), form and time set by rules not yet made | incident runbook with a 72-hour internal target (proposal) | adviser |
| P10 | Cross-border transfer conditions; transfers can be stopped; classification rules may force local storage (s.29) | config-only move to a Bangladesh server (FR-FND-10); NID kept in its own table so it can be mirrored alone (R4 4.3) | adviser + Joy (hosting decision) |
| P11 | Cyber Security Act 2026: prompt incident report to National CERT | incident runbook names it | adviser |
| P12 | Telecom Act s.71 eavesdropping risk if a platform records without consent (R1 6b) | recording only after tick 1 + consult consent; invited users must be registered (DR-03) | adviser |

## 10. Payment security (summary; endpoints in 05-api.md)
- Checkout prices are computed on the server; the client sends only ids, coupon code and token amount.
- SSLCommerz (checked 5 Dec, context7 `/websites/developer_sslcommerz_doc_v4`): the IPN POST carries `status`, `tran_id`, `val_id`, `amount`, `currency`, `verify_sign`, `verify_key`, `risk_level`. The docs say `tran_id`, `amount`, `currency_type` and `currency_amount` "need to be validated with your system database". Our rule: (1) find our payment by `tran_id`; (2) call the Order Validation API (`validator/api/validationserverAPI.php`, sandbox host for now) with `val_id`; (3) accept only status VALID/VALIDATED with matching amount and currency; (4) `risk_level = 1` puts the payment on hold for FIN review (the docs say to hold the service); (5) idempotent per `tran_id`. Browser return URLs (success/fail/cancel) only show a waiting screen; they never mark a payment paid.
- Late payment (lead RT-09): a valid payment that arrives after the slot hold ended re-takes the slot if it is still free and in the future; otherwise the payment is recorded and an automatic FULL refund starts at once (reason `hold_expired_paid`) with a notice and a one-tap rebook to the same doctor's next free slots; an instant booking joins the queue if a shift is open, else the same refund. All under a row lock on the slot (05 section 3.1).
- Refunds (lead RT-01/02): each refund is its own balanced ledger entry; partial refunds are allowed; the total refunded never exceeds the amount paid (checked under a lock on the payment); the doctor's share comes back by a clawback line and may make the doctor balance negative, which is netted from later earnings and never paid out.
- Wallet use is a ledger movement, never a `payments` row, so reconciliation sees only gateway payments (RT-45).
- Refund API needs our public server IP registered with SSLCommerz (A2 tech fact-check item 9); sandbox only now.

## 11. Call security (LiveKit; details in 05-api.md)
- Room = one per consult, named by the consult public id. Join tokens are minted by Laravel only for participants of that consult (RL rules), TTL `calls.token_minutes` (default 10; reconnects use the live connection).
- Grants set explicitly. LiveKit grants omitted `canPublish`, `canSubscribe`, `canPublishData` by default (checked 5 Dec: "Omitted permissions are granted"). So every token sets all three, plus `canPublishSources` (camera + microphone for video consults; microphone only for audio consults; screen share off).
- AI listener and recorder identities use `hidden=true`, `canPublish=false`, `canPublishData=false`, `canSubscribe=true`; the recorder uses `recorder=true` (checked 5 Dec).
- Server-side only: `roomCreate`, `roomAdmin`, `roomRecord` are never in a client token.
- Consent gate (RL-16): recording egress and the AI listener start only after a consult consent row exists; in the spoken-consent path they start right after the doctor records "agreed"; a refusal ends the call with no recording and a full refund. The AI listener is also skipped when the patient withdrew AI listening (RT-42) or the doctor lacks the onboarding consent (RT-13).
- Recording: per-track egress to our private bucket (A2 tech fact-check item 1), hashes stored when `egress_ended` arrives.

## 12. Prescription signing by session (FR-RX-06, DR-11)
- Sign = one tap by the logged-in doctor. The server checks: valid session/token with `app:doctor` or console session; actor is DOC/DUT assigned to the consult; doctor approved and credentials in date (BR-03); diagnosis present (FR-RX-02); rule check passes for the consult mode and type (FR-RX-03); consult consent row exists (FR-ACC-07).
- Proposed extra guard (Concern C-08, not in requirements): the doctor's last full sign-in (phone code + TOTP or PIN) was within `rx.sign_session_max_hours` (default 12); else the app asks for the TOTP or the device PIN once, then signing is one tap again.
- Optional quick confirm on the phone: fingerprint / face through the platform. The server cannot see the biometric; it only receives "local confirm = yes". It is a guard against a borrowed unlocked phone, not proof of identity.
- Seal: the server builds a canonical JSON of the prescription version (ids, items, doses, diagnosis, advice, doctor id, BMDC no., time), stores its SHA-256, and seals it with a platform key (algorithm chosen in build readiness, for example Ed25519). The QR holds only a random verify code; the verify page recomputes and checks the seal.
- Risk stated plainly: a session signature is a platform-held signature, not a signature "under the doctor's sole control" with a licensed certificate (ICT Act 2006 s.2(1), s.7; law-firm views differ, R1 7a-7c). Anyone with the doctor's unlocked device and live session can sign. Mitigations: app lock, idle timeout, the guard above, the signature row (device, IP, time), the doctor seeing every signed item in their list. Whether this meets the law for real patients is an adviser question (Concern C-09).

## 13. Recordings: access rules (FR-CALL-09, DR-08, DR-23)
| Who | When | How | Logged |
|---|---|---|---|
| Patient; for a dependant's consult, every family adult who manages that dependant (lead decision G15) | within `recordings.patient_replay_days` (default 7) from call end | stream only in the app or patient web, after step-up | yes |
| The consult's doctor | while the recording exists | stream in console or doctor app | yes |
| Medical lead | quality sample, incident, complaint linked to the consult | stream, purpose + reason required | yes, reason |
| Admin | quality sample, complaint or incident linked to the consult | stream, purpose + reason required (DR-23) | yes, reason; monthly report of staff views |
| Operations | a complaint linked to the consult, or delivering an approved recording request | AUDIO ONLY stream, purpose + reason; video only through an approved request (second person ML or ADM) (RT-41) | yes, reason |
| Duty supervisor | incident on own shift | AUDIO ONLY stream, reason required; video only through an approved request (RT-41) | yes, reason |
| Patient, after the window | recording request: request > approve (ML or ADM) > deliver (OPS, a time-limited stream link or a supervised copy) > close (FR-ADM-05) | tracked workflow | yes |
| Anyone else (finance, content, partners, caregivers by default, approver) | never | - | - |
- No download endpoint exists for any role. Deletion at `retention.recordings.years` (default 5) unless on legal hold.
- Mode (CR-10): `recordings.default_mode` = audio + video for every speciality and consult type; ADM or ML may add a `recording_mode_rules` row for any speciality, any consult type, or both (audio only or off), with a reason, audited. No audio-only presets are seeded (his answer to JQ-13). The A0 M8 risk stays: stored video of examinations (skin, women's health) is the highest-harm data (Concern C-11), now handled by his rule changes, not by a preset.

## 14. Concerns (each: my proposed answer, owner)
| ID | Concern | My proposed answer | Owner |
|---|---|---|---|
| C-01 | Two-step may be turned off by staff | CLOSED 6 Dec by CR-05: only PAT, FAD, DOC, DUT may turn it off; staff codes cannot be saved on the list. Open: caregiver (CG) and supervisor (SUP) are not on his list (owner question) | Joy |
| C-02 | One required tick bundles terms, privacy, recording and AI; PDPA asks for "specific" consent for sensitive data; withdrawing it = closing the account | Keep two ticks (DR-02) but show the four items as separate lines under tick 1 with "read more"; ask the adviser if this counts as specific | Joy + adviser |
| C-03 | Clinical record retention: requirements say 5 years for recordings; BMDC gives no period | Clinical record 5 years from last activity as default; adviser to set the real period | Joy + adviser (Dr. Moin for clinical view) |
| C-04 | Foreign processors (FCM, APNs, AI vendor, crash reporting, hosting outside Bangladesh) and PDPA s.29 | No clinical text in pushes; AI test data only; processor list kept; config-only move to Bangladesh hosting | Joy + adviser |
| C-05 | AI vendor may retain or train on audio and text | Only vendors with a written no-retention / no-training term go on the allowlist; fake AI until then | Joy |
| C-06 | Own-account age 16 (DR-05) vs PDPA child under 18 | Keep 16 as the setting default per his decision; flag that 16-17 may still need guardian consent under PDPA | Joy + adviser |
| C-07 | Number move without the old SIM is the easiest takeover path; the evidence (NID / birth certificate photo, video selfie) is itself sensitive identity data (G11) | Support check task in operations per G11 + second staff approval (proposal) + 72-hour freeze link to the old number + evidence deleted 30 days after closure | Joy + operations |
| C-08 | Session signing with no fresh proof (DR-11) | Add the 12-hour last-full-sign-in guard as a setting (can be set to 0 = off) | Joy (+ medical lead later) |
| C-09 | Legal weight of a session signature (ICT Act, CCA certificates) | Fine for test data; adviser answers before real patients | Joy + adviser |
| C-10 | Supervisor silently joining a live consult would break the consent model | Not built; supervisor can only reassign or open after the call with a reason | Dr. Moin (clinical governance) |
| C-11 | Full video recorded by default for every speciality (DR-08), incl. intimate examinations | CLOSED 6 Dec by CR-10: video stays the default everywhere, no presets; admin may change the mode per speciality or consult type. The medical lead may still advise rows for skin and women's health | Joy + Dr. Moin |
| C-12 | Admin holds the medical lead role (CR-02): one person approves clinical rules and reviews their own changes | Lead RT-14: single-person publish only in sample mode, flagged `rule_sets.sample_mode` on every version; before real use a named medical lead (BMDC number on file) and a second clinician publish | Joy / medical lead later |
| C-13 | Medicine explainer (FR-AIP-04) explains the patient's own medicine; BMDC 7.4 may count it as specific advice (R5 B) | CR-06 (Joy, 6 Dec): ON in the test build within his D4 words: general purpose of a medicine on the patient's OWN signed prescription, dose-time reminders from that prescription, never start, stop or change a dose; AI label on every answer; approved content only (07 section 7.2). The adviser and the medical lead check content and wording BEFORE real patients | Adviser + Dr. Moin |
| C-14 | Staff quality review of recordings (admin, operations) reaches very sensitive video | Narrowed by RT-41 (section 13): OPS only for a linked complaint or approved request, SUP only for an incident on own shift, both audio only; ML and ADM only for a quality sample, complaint or incident; reason + log + monthly staff-view report to ML | Joy |
| C-15 | Two-step off = phone code only on a KNOWN device; a new device always asks the PIN (lead RT-22, decision D-SEC-2 for Joy) | Keep; warning on the "turn off" screen; new-device notices; recordings and exports still ask for the PIN as step-up | Joy |
| C-16 | Forgotten PIN reset by phone code only (G3) makes the PIN reset a one-factor path | Reset signs out all other devices, notifies them, and a 24-hour cool-off blocks recordings and exports on the new device | Joy |
| C-17 | Staff sign in with a phone code first (G2), so SIM swap is the main staff threat | Reduced by CR-05 (staff keep two-step on); TOTP rather than PIN still advised for ADM and FIN | Joy |
| C-18 | Withdrawing AI listening alone; tick 1 still bundles four purposes | CR-07 (Joy, 6 Dec): built as a per-person switch with its own consent purpose (FR-ACC-18). Still open for the adviser: whether the rest of tick 1 is "specific" enough (C-02) | Adviser |
| C-19 | Call audio and transcripts are identifiable; an external STT/LLM vendor is a processor of identifiable health data and possibly a cross-border transfer (RT-12) | Written no-retention/no-training terms + DPA before any vendor, even on test data; self-hosted STT for real patients' audio; fake AI until then | Joy + adviser |
| C-20 | Health worker lookup can confirm that a phone number belongs to a patient (RT-08) | Exact number only, initials only, rate-limited, logged; nothing more without the patient's own code; Joy and operations confirm the field-worker rules | Joy + operations |
| C-21 | Break-glass is now narrow (RT-04): a real emergency for a patient who is NOT in the shift's queue, consults or alerts has no in-app record access; the doctor must use the emergency screen and call 999 | Accept for this build (30 minutes, duty doctor or duty supervisor, own shift's case only, review within 1 day); Dr. Moin confirms the clinical view | Joy + Dr. Moin |
| C-22 | Tokens worth part of a taka (CR-09) cannot be carried in a whole-taka money book | token book holds grants and expiry; money book posts the value only at redeem, in whole taka (02 section 9.1); accountant confirms | Accountant + Joy |

## Gaps for the lead
| ID | Gap or contradiction | Where | Proposed resolution |
|---|---|---|---|
| G-01 | Who may invite or remove an adult from a family group is not stated (FR-ACC-16) | requirements section 2, FR-ACC-16 | family holder invites and removes; any adult may leave; a removed adult keeps own records |
| G-02 | FR-FND-04 lets a user turn two-step off, but FR-ACC-13 always needs code + PIN on a new device | FR-FND-04 vs FR-ACC-13 | RESOLVED by lead RT-22: a new device always asks the PIN even with two-step off; FR-ACC-13 stays whole (decision D-SEC-2 for Joy) |
| G-03 | Two-step factor for patients is not named in requirements | FR-FND-04 | RESOLVED by lead G1: account PIN or device biometric, same PIN as the app lock |
| G-13 | Proposed CR-03 (doctor app gets the app lock) is not yet in requirements | FR-ACC-12, FR-WEB-08 | lead raises CR-03 for Joy |
| G-04 | The health worker has no named app or screen | FR-BKG-14, role table | RESOLVED by lead G8: admin web "Health worker" menu; endpoints in 05 M04b; scope = assist session (RL-06) |
| G-05 | A doctor who is also a patient: one account with two roles, or two accounts? | FR-WEB-08 | RESOLVED by lead (RT-17): a separate patient account in the patient app; the doctor app refuses non-doctor logins. Open for A1: `users.phone_hash` is UNIQUE, so the second account needs a second number or a uniqueness per (phone, kind) |
| G-06 | Doctor consent for own voice/face recording and AI processing is not an FR (A0 M20) | FR-DOC-01 | RESOLVED by lead RT-13: required onboarding consent (05 `/doctor-applications`, `/doctor/me/consents`) |
| G-07 | Corporate plans (FR-SVC-07) imply a corporate admin who manages members; no such role among the 15 | FR-SVC-07, roles | members managed by OPS in this build; corporate admin role later by CR |
| G-08 | Medicine explainer default not in DR-09 / P9 list | FR-AIP-04, DR-09 | default ON in the test build (CR-06; Concern C-13) |
| G-09 | FR-NTF-06 lets the doctor give feedback on the consult; who sees it is not stated | FR-NTF-06 | RESOLVED by lead G13: internal note, visible to OPS and ML after admin approval, never public |
| G-10 | Retention of AI transcripts, drafts and helper chats is not a named setting in section 8 | settings catalogue | add `retention.transcripts.years`, `retention.ai_chat.days` (defaults in 9.1) |
| G-11 | "See who opened my record" is not an FR but follows from NFR-02 "access logged" | NFR-02 | add as Should under M02 or drop |
| G-12 | No FR covers the doctor's bank detail change cool-off or the two-person rule on refunds and payouts | M08 | add as settings `money.two_person_threshold_taka`, `payouts.bank_change_cooloff_hours` |

## Red-team fixes (round 2)
Source: `spec/RED-TEAM-0001.md` (53 findings) and the binding lead decisions in `DESIGN-PLAN-0001.md` sections 9 and 10, plus the coordinator add-on of 5 Dec (RT-22, RT-42, RT-17, RT-25). Owner of this list: A2. "05" = `05-api.md`, "07" = `07-ai.md`.

### Fixed in A2 files
| RT | What changed | Where |
|---|---|---|
| RT-01/02 | Refund wording: each refund is its own balanced entry, partial allowed, total never above the amount paid (`refund_exceeds_paid`), doctor share back by a clawback line, negative doctor balance netted and never paid | 03 T34, section 10; 05 M08 `/admin/refunds`, `/doctor/me/earnings` |
| RT-03 | Caregiver scope `consult_on_behalf` (02) may give the per-consult consent (method `caregiver_on_behalf`); new `POST /consults/{id}/spoken-consent` in two steps: "agreed" starts the recorder only, "confirmed" on the recording writes the `doctor_verbal` row with `recording_offset_ms`, sets `consults.consent_record_id`, moves the consult to `in_progress`, then starts the AI listener; refusal or no confirmation in 2 minutes = recorded part deleted, full refund `consent_refused`; join token accepts the four `consent_records.method` values | 03 M05 matrix, RL-05, RL-16, 9.2, 11; 05 M02 `/caregiver-links`, M05 consent, spoken-consent, join-token, checklist, section 4 |
| RT-04 | Break-glass only for DUT or SUP on an active shift (`actor_role`), only for a person linked to the actor's OWN shift (`context_type` consult, queue entry, critical alert or doctor chat + `context_id`), 30 minutes, review within 1 day, instant admin alert on `private-governance` + push, patient told afterwards, reviewer never the opener | 03 M01 matrix + note, RL-01, RL-03, T09, C-21; 05 M01 `/emergency-access` rows |
| RT-05 | Two-step roles: CLOSED by CR-05 (6 Dec): default PAT, FAD, DOC, DUT; staff codes refused | 03 5.1, C-01, C-17, M02 note; 05 `/me/two-factor/disable`; 08 2.10 |
| RT-06 | One instant-queue model: the server offers each entry to ONE free duty doctor for `queue.instant.accept_seconds`, then the next; `/duty/offers/{entry_id}/accept` and `/decline`, `/duty/status`, `/duty/offers/current`; the broadcast accept is removed and the presence channel carries counts only, never offers; supervisor manual assign kept; offer = `queue.offer` on `private-doctors.{doctor_id}` + `instant_offer` push | 03 M10 matrix + note, RL-07; 05 M10, section 5, 6.1 |
| RT-07 | Seed/reset = artisan `sample:seed` / `sample:reset` only, refused outside local/testing or without `SAMPLE_MODE=true`; read-only `GET /admin/sample-data/status`; no button, route or job | 03 M01 matrix + note, T58; 05 M01 |
| RT-08 | Health worker works in the admin web (G8); new 05 group M04b: exact-phone lookup (yes/no + initials, rate limit `hw_lookup`, logged), assist session (`assist_sessions`, 02) opened by the patient's own `assist_session` code or by registering the patient in person, register patient, assisted consult consent (`consent_proof` code); HW scope = an `open` assist session | 03 roles table, M02/M15 matrix, RL-06, 8.3, T55, C-20, G-04; 05 M04b, `/bookings` |
| RT-09 | Late valid payment after the hold: re-take the slot if free and in the future, else automatic full refund (`hold_expired_paid`) + notice + one-tap rebook; instant booking joins an open shift or is refunded; gateway session expiry = hold end where supported | 03 section 10, T57; 05 3.1, `/payments` |
| RT-10 | One payout mechanism: withdrawal allowed when AVAILABLE balance >= minimum (amount any value up to available); FIN approves with a locked re-check; no payout-run endpoints: `/admin/payout-batches` batch approved requests only (stored in `payout_runs` + `payout_items`), re-check again, `mark-paid` per item | 03 M08 matrix + note, T37, 6.1; 05 M08 payout and withdrawal rows |
| RT-12 | Honest AI privacy: audio and transcripts are identifiable; pseudonymisation applies to structured fields only; vendor needs no-retention, no-training terms + DPA; self-hosted STT preferred for real audio | 07 section 2; 03 9.4 AI row, P7, T39, C-19 |
| RT-13 | Required doctor onboarding consent (`/doctor-applications`, `/doctor/me/consents`, `doctor_consent_required`); invited users tick the call terms in their own words; family adults consent at their own sign-up; "this call is recorded" note at every call start | 03 M02 matrix, 9.2, 11, G-06; 05 M02, M03, M05; 07 rule 4 |
| RT-11 | Erasure = pseudonymise to a tombstone where finance, consent or audit rows must stay; audit before/after never hold raw personal values; sweep order | 03 8.7, 9.1, 9.3; 05 `/me/consents/{id}/withdraw` |
| RT-14 | Rule-data publish: publisher differs from author; single-person publish only in sample mode, flagged `rule_sets.sample_mode` on every version; named medical lead + second clinician before real use; CE cannot change `ai.helper.rule_text` alone | 03 M11 note, C-12; 05 M06/M11 publish rows |
| RT-15 | ONE realtime channel list (plural table names), old names listed as banned; `presence-duty-shifts.{duty_shift_id}`, `private-bookings.{booking_id}`, `private-ai-chat-sessions.{session_id}`, `private-governance` added | 05 section 5; 07 7.3 |
| RT-17 / G-05 | Doctor who is also a patient = separate patient account; doctor app refuses non-doctor logins (`not_a_doctor_account`) | 03 M15 note, G-05; 05 `/auth/two-factor/challenge` |
| RT-18 | Staff sign-in = phone code + TOTP or PIN; no password, no password reset, no SMS second step | 03 section 2, 5.1; 05 1.2 |
| RT-19 | Names aligned to 02: `device_sessions`, `acting_for_person_id`, `consent_records`, `access_logs`; one tamper design (`row_hash` + daily `audit_seals`) | 03 RL-05, 6.2, 8.7, T45 |
| RT-20 | 03 8.4 now points to 02 section 1 Conventions ("Encryption per field") as the authority; its summary table follows 02 (`person_allergies.substance_generic`, `person_conditions.code`, observation values plain; free text encrypted) | 03 8.4 |
| RT-22 | A new device always asks the PIN (or staff second step), even with two-step off; FR-ACC-13 stays whole; DECISION D-SEC-2 for Joy | 03 5.1, C-15, G-02; 05 `/auth/pin/verify`, `/auth/staff/otp/verify` |
| RT-23 | FR-AIP-04: CLOSED by CR-06 (6 Dec): explainer ON in the test build within D4; adviser check before real patients | 03 C-13; 07 7.2, 7.4; 08 2.12 |
| RT-24 | `POST /consults/{id}/end-call` always allowed; close needs the checklist or an `unable_to_complete` reason | 03 M05 matrix; 05 M05, M10 close |
| RT-25 | `POST /duty/critical-alerts/{id}/call` (free `report_followup` consult, ring, consent on the ring screen or spoken) and `POST /duty/critical-alerts/{id}/outcome` (follow-up result; `not_reached` escalates) | 05 M07 |
| RT-26 | Doctor "pass" needs a free slot of the target doctor at the same time, booked through the same slot constraint | 05 M10 doctor-action |
| RT-31 | The consult row is created with the booking, so the consent tick at the payment summary has a consult id; consent can be sent on `/bookings` | 05 `/bookings` |
| RT-35 | `critical_alert.escalated` event on `private-ops` and `private-governance` (rule timing owned by 04/08) | 05 section 5, M07 outcome |
| RT-36 | Medicine reminders are local and not silenced by quiet hours (setting text in 08) | 05 6.2 item 8 |
| RT-37 | Instant offer to a doctor = a real CallKit call on iOS (answer = accept), full-screen ring on Android | 05 6.1 `instant_offer` |
| RT-38 | Per-maker background screen, no-Google-services detection with immediate SMS-log fallback, live socket for on-duty doctors, 3-maker + iPhone spike | 05 6.2 item 7 |
| RT-39 | Offline cache encrypted with a Keystore/Keychain key; the server PIN hash never leaves the server | 03 6.3 |
| RT-40 | Assisted consult consent needs the patient's own `consent_proof` code (method `patient_otp`) or the doctor-recorded spoken consent (`doctor_verbal`); a health worker never ticks | 03 M05 note, RL-16, T56; 05 M04b consult-consent |
| RT-41 | Staff recording views tied to complaint, incident, quality sample or approved request; OPS and SUP audio only; their video only via an approved request | 03 M05 matrix + note, RL-11, section 13, T18, C-14; 05 `/consults/{id}/recording` |
| RT-42 | Withdraw AI listening alone and keep the service (`PUT /profiles/{id}/ai-listening`): CLOSED by CR-07 (FR-ACC-18) | 03 M02 matrix, 9.2, 9.3, C-18; 05 M12; 07 rule 4, 4.3 |
| RT-43 | HW registration on a phone that already has an account adds the person to that family after the owner's code; move-to-own-account merges into an existing account | 05 M04b `/hw/patients`, `/profiles/{id}/move-to-own-account` |
| RT-45 | Wallet is a ledger movement, never a `payments` row | 03 section 10; 05 `/payments` |
| RT-46 | Danger phrase set written by someone who did not write the matcher, hidden hold-out half for the gate, "screening, not triage" wording | 07 10.1, 10.2 |
| RT-47 | Paid doctor-reviewed chat: send-to-doctor creates the case in `awaiting_payment` when `doctor_chat.fee_taka` > 0; new pay step `POST /doctor-chats/{id}/checkout`; the paid IPN moves it to `waiting`, an unpaid case expires; danger-level never held for payment | 05 M12 send-to-doctor + pay step; 07 7.3 |
| RT-48 | Switch name `doctor.live_transcript` everywhere | 07 4.3 |
| RT-49 | Family exemption counts accounts only; coupon, first-purchase and invite rewards stay one per device per period | 03 6.2 |
| RT-50 | OTP purposes = exactly the 10 values of `otp_codes.purpose` (02); `consent_proof` and `assist_session` are server-sent only | 05 `/auth/otp/request`, M04b |
| RT-53 | Available balance re-checked under a lock at approval and again when the finance batch is built | 05 M08 |
| Low notes | Confidence bands in basis points (07 6.2); data messages never trusted for call state (05 section 4); CE cannot edit the helper rule text alone (03 M11 note); limiter names aligned to 08 (`otp_send`, `second_step`, ...; `qr_verify` now its own row); 01 section 14.2 names applied (`device_sessions`, `acting_for_person_id`, `consent_records`, row hash + daily `audit_seals`, `payments.gateway` = `sslcommerz` only with wallet and free parts on checkouts, realtime event `assist_session.opened` / `.closed`) | as named |
| G5, G6, G12, G13, G20 | Instant GP paid before the queue with auto refund after max wait; doctor-reviewed chat fee; last adult cannot leave (`last_adult_with_dependants`); doctor feedback internal after admin approval; emergency help everywhere | 05 M04, M12, M02, M09; 03 RL-15, G-09 |

Threat count is now 58 (T55 to T58 added). Endpoint count in 05 is 365.

### Left to other files (not A2's to edit)
| RT | Owner | What the other file must do so it matches 03 / 05 |
|---|---|---|
| RT-01, RT-02, RT-28, RT-29, RT-44 | A1 (02, 08, 01 jobs) | balanced posting map incl. `1000-bank`, refund and clawback rows, fee posting, `payments.discount_borne_by`, `payouts.earnings_hold_days` + `EarningsReleaseJob` |
| RT-03, RT-24, RT-42 | A1 (02) | add `refunds.reason_code` `consent_refused`; `consults.close_kind` value for an `unable_to_complete` close (RT-24); 02 already has the consent methods, `consult_on_behalf`, `recording_offset_ms`, `hold_expired_paid`, `doctor_onboarding` and `ai_listening`. Spoken path: the consult stays `waiting` while the recorder runs before the `doctor_verbal` row exists; confirm the `consults` CHECK allows that (it does today: only `in_progress` and later need `consent_record_id`) |
| RT-04 | A1 (02, 08) | done in 02/08 (`actor_role`, `context_type`, `context_id`, `admin_alerted_at`; 30 minutes; review 1 day); nothing left |
| RT-06 | A1 (01 jobs), A3 (04, 06) | one offer job; DA-12 ring = one offer; no broadcast list |
| RT-07 | A3 (04 FL-46, 06 AD-60) | AD-60 becomes the read-only status page; no seed or reset button |
| RT-08, RT-40, RT-43 | A1 (08), A3 (04, 06) | 02 `assist_sessions` done; 08 still needs setting `hw.assist_session_hours` (default 4, sets `assist_sessions.expires_at`) and the limiter count (03 8.3 now lists 14 limiters incl. `hw_lookup` and `qr_verify`; 08 says 13); AD-64..66 use lookup + code, no search; FL-37 phone-owner path |
| RT-10, RT-53 | A1 (02, 08, 01) | withdrawal CHECK on the AVAILABLE balance, not the amount; `payout_runs` = batch of approved requests (no period compute); `payouts.schedule` becomes a reminder to FIN |
| RT-11, RT-34 | A1 (02, 01) | tombstone model on `persons` / `users`; audit before/after with "<changed>" + hash for personal values; external object-locked copy of `deletion_logs` |
| RT-14 | A1 (08 section 3.2) | remove the seeded second admin login; `rule_sets.sample_mode` flag on rule-set versions |
| RT-15 | A1 (01 section 8), A3 (04, 06) | use the 05 section 5 names only |
| RT-16 | A3 (04 FL-29) + lead CR | invite reward on the first paid purchase; FR-BNC-05 acceptance line by CR |
| RT-17 | A1 (02) | `users.phone_hash` UNIQUE blocks a second account on the same phone; uniqueness per (phone, kind) or a second number |
| RT-18, RT-50 | A3 (06 AD-01) | 02 is done (no password, 10 OTP purposes); 06 must not show a password field or "forgot password" |
| RT-19, RT-20 | A1 (02) | confirm the 03 per-field encryption choice on the columns |
| RT-21 | A3 (06) | DA-53, DA-54 rows |
| RT-22 | lead | record D-SEC-2 on the review form (no requirements change needed now) |
| RT-23 | closed | CR-06 |
| RT-24, RT-25, RT-26 | A3 (04 FL-11, FL-44, FL-25; 06 DA-39/40) | end call vs close; alert call and outcome; pass only to a doctor with a free slot |
| RT-27 | A1 (02 / 01) | no duty shift overlapping booked slots |
| RT-30, RT-52 | A1 (02) | adult in several families; `transcript_segments` UNIQUE (consult_id, call_participant_id, seq) |
| RT-32, RT-33 | A1 (08 rules, 02) | video seconds for the A-list rule; doctor-verified vault prescription as prior evidence |
| RT-35 | A1 (08), A3 (04) | escalation timing when no shift or no acknowledgement; `critical_alerts.escalated_at` |
| RT-36 | A1 (08) | `notifications.quiet_hours` text: user-set medicine reminders exempt |
| RT-37, RT-38 | A3 (06), build readiness | per-maker background screen; ringing spike on 3 makers + iPhone |
| RT-39 | A3 (06) | list of cached items |
| RT-41 | A1 (02) | `recording_access_logs.purpose` add `complaint`, `incident` |
| RT-45 | A1 (02) | done (`payments.gateway` = `sslcommerz` only) |
| RT-47 | A3 (04 FL-30, 06) | flow + screen for the `awaiting_payment` case and the 05 pay step `POST /doctor-chats/{id}/checkout` |
| RT-51 | A3 (04, 06) | close the stale G5 / G11 gap notes |
| Low notes | A1 (02, 08) | `quality.sample_bp` cites FR-ADM-06; danger-level helper chats kept past `retention.ai_chat.days` when linked to a complaint (legal hold); `ai_draft_items.confidence` is 0 to 100 in 02 while `ai.confidence_bands` is basis points (07 6.2 bridges it; move the column to 0 to 10000) |

Decisions for Joy raised here were answered on 6 Dec 2026: D-SEC-1 = CR-05 (only PAT, FAD, DOC, DUT may turn two-step off), D-SEC-2 = recommended (new device always asks the PIN), D-SEC-3 = CR-06 (explainer ON in the test build within D4), C-18 = CR-07 (withdraw AI listening alone). C-21 (narrow break-glass) stays with Dr. Moin.
