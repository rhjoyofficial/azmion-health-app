# Spec part 03: Permissions, security and privacy

- Change: `sdlc/0001-health-app-build/` · Tier T2 · Stage 2 Design · owner of this file: A2 (spec-security-api)
- Inputs: `requirements.md` (accepted 5 Dec 2026), `intent.md`, `DESIGN-PLAN-0001.md`, research R1 (law), R2 (tech), R4 (local infra), R5 (BMDC guideline), audit folder `audit-2026-12-04/`.
- Related parts: `05-api.md` (endpoints, webhooks, realtime, push), `07-ai.md` (AI service). Entity names follow requirements.md section 6; table names are snake_case plural; the lead reconciles names with `02-data-model.md`.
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
| HW | Health worker (assisted consults) | staff login | patient app in assisted mode (proposal, see Gap G-04) |
| PU | Partner user (lab, pharmacy, nursing, clinic, insurer) | staff login | partner area of the web panel |
| OPS | Operations staff | staff login | admin panel |
| FIN | Finance staff | staff login | admin panel |
| CE | Content editor | staff login | admin panel (CMS menus only) |
| ML | Medical lead (Admin holds it now, CR-02) | staff login | admin panel, doctor console (read) |
| ADM | Admin (super) | staff login | admin panel |
| APR | Approver (read only, management) | staff login | admin panel (dashboards, reports) |

"Staff login" = phone + one-time code, then a second step: authenticator app code (TOTP) or the staff PIN (lead decision G2, 5 Dec), see section 5.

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
| Open a record by emergency access (break-glass) | N | N | - | N | R | R | R | N | N | N | N | N | R | N | N |
| Review emergency access entries | N | N | - | N | N | N | S | N | N | N | N | N | A | A | N |
| Work the fraud queue | N | N | - | N | N | N | N | N | N | A | S | N | N | A | N |
| See deletion log, backup and restore status | N | N | - | N | N | N | N | N | N | N | N | N | N | A | N |
| See service status (uptime, queues) | N | N | - | N | N | N | N | N | N | A | N | N | N | A | N |
| Seed or reset sample data (server command line only) | N | N | - | N | N | N | N | N | N | N | N | N | N | A* | N |
| Export one consult as FHIR-shaped bundle | O | O | - | S | S | S | N | N | N | N | N | N | R | N | N |
Notes: ADM* = only from the server shell when `SAMPLE_MODE=true`; no HTTP endpoint exists (FR-FND-11). FIN S = refund and coupon signals only. SUP S = entries made on own shift.

### M02 Accounts, family and consent
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Self sign-up | A | A | - | A | A* | N | N | N | N | N | N | N | N | N | N |
| Edit own profile | O | O | - | O | O | O | O | O | O | O | O | O | O | O | O |
| Create or edit a dependant profile | O | O | - | S | N | N | N | N | N | R | N | N | N | N | N |
| Invite or remove a family adult | O* | O* | - | N | N | N | N | N | N | R | N | N | N | N | N |
| Link a caregiver and set the sharing scope | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Act for a patient ("acting for" bar) | - | O | - | S | N | N | N | S | N | N | N | N | N | N | N |
| Give or withdraw own consent | O | O | - | O | O | O | O | O | O | O | O | O | O | O | O |
| Give consent for a dependant (guardian) | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Read a user's consent history | O | O | - | O | O | O | O | O | O | R | N | N | N | A | N |
| Publish a new consent text version | N | N | - | N | N | N | N | N | N | N | N | N | N | A | N |
| Make a data rights request (export, correct, delete) | O | O | - | O | O | O | O | O | O | O | O | O | O | O | O |
| Process data rights requests | N | N | - | N | S* | N | N | N | N | A | N | N | S* | A | N |
| See own devices, sign a device out | O | O | - | O | O | O | O | O | O | O | O | O | O | O | O |
| Sign out another user's devices (lock account) | N | N | - | N | N | N | N | N | N | R | N | N | N | R | N |
| Turn own two-step login off | O* | O* | - | O* | O* | O* | O* | O* | O* | O* | O* | O* | O* | O* | O* |
| Move own account to a new phone number | O | O | - | O | O | O | O | O | O | O | O | O | O | O | O |
| Approve a support-checked number move (old SIM lost) | N | N | - | N | N | N | N | N | N | R* | N | N | N | R | N |
| Switch between family accounts on one phone | O | O | - | O | N | N | N | N | N | N | N | N | N | N | N |
Notes: DOC A* = applicant registration (FR-DOC-01); the account stays "applicant" until approved. Invite/remove O* = family holder invites and removes; a family adult may only leave (Gap G-01). Data rights S* = a doctor or the medical lead handles correction requests about their own clinical notes (by amendment, never by silent edit). Two-step O* = only if the role is in setting `two_step.roles_may_disable` (section 5). Number move R* = needs a second person (OPS or ADM) to confirm (proposal, Concern C-07).

### M03 Doctors and schedules
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| View a doctor's public profile and free slots | A | A | - | A | A | A | A | A | A | A | A | A | A | A | A |
| Apply as a doctor, upload documents | N | N | - | N | O | N | N | N | N | N | N | N | N | N | N |
| Approve or reject a doctor (checklist + reason) | N | N | - | N | N | N | N | N | N | S* | N | N | A | A | N |
| Suspend or hide a doctor | N | N | - | N | N | N | N | N | N | R | N | N | A | A | N |
| Upload a credential renewal | N | N | - | N | O | O | O | N | N | N | N | N | N | N | N |
| Approve a credential renewal | N | N | - | N | N | N | N | N | N | S* | N | N | A | A | N |
| Edit own schedule, slot length, breaks, leave | N | N | - | N | O | O | O | N | N | N | N | N | N | N | N |
| Edit another doctor's schedule | N | N | - | N | N | N | N | N | N | R | N | N | N | R | N |
| Manage the duty roster | N | N | - | N | N | N | S | N | N | A | N | N | A | A | N |
| Manage departments and specialities | N | N | - | N | N | N | N | N | N | N | N | N | A | A | N |
| See a doctor's bank and payout details | N | N | - | N | O | O | O | N | N | N | A | N | N | R | N |
Notes: OPS S* = only if the "doctor approval" permission is granted to that operations user (role table in requirements section 2). SUP S = reassign within own shift.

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
| Give the per-consult consent | O | O | - | N* | N | N | N | S* | N | N | N | N | N | N | N |
| Get a call join token | O | O | - | S | S | S | N* | S | N | N | N | N | N | N | N |
| Invite another registered user into the call | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Chat and share files in the call | O | O | - | S | S | S | N | S | N | N | N | N | N | N | N |
| Fill the in-call checklist, record the drop outcome | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| Watch a call recording (stream only) | O* | O* | - | N* | S | S | R | N | N | R | N | N | R | R | N |
| Download a recording file | N | N | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Ask for a recording older than the replay window | O | O | - | N | N | N | N | N | N | N | N | N | N | N | N |
| Approve a recording request | N | N | - | N | N | N | N | N | N | N | N | N | A | A | N |
| Deliver an approved recording request | N | N | - | N | N | N | N | N | N | A | N | N | N | N | N |
| See call quality numbers | N | N | - | N | S | S | S | N | N | A | N | N | N | A | N |
Notes: CG N* = a caregiver cannot consent for an adult patient; the adult consents in the app (or by voice to the doctor, recorded). HW S* = records the patient's own consent in an assisted consult. SUP N* = no silent joining of a live consult (Concern C-10). PAT/FAD O* = within `recordings.patient_replay_days` (default 7) for own or dependant consults. CG N* = default; the patient may add "recordings" to the caregiver scope (setting `caregiver.may_share_recordings`, default false). Staff views (SUP, OPS, ML, ADM) need a reason and leave a log row (FR-CALL-09, DR-23).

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
| Create a payout run | N | N | - | N | N | N | N | N | N | N | A | N | N | N | N |
| Approve a payout run (second person) | N | N | - | N | N | N | N | N | N | N | A* | N | N | A | N |
| Ask to withdraw earnings | N | N | - | N | O | O | O | N | N | N | N | N | N | N | N |
| Decide a withdrawal | N | N | - | N | N | N | N | N | N | N | A | N | N | N | N |
| Adjust a wallet or token balance by hand | N | N | - | N | N | N | N | N | N | N | R* | N | N | N | N |
| See the ledger and money reports | N | N | - | N | N | N | N | N | N | N | A | N | N | A | A |
| Change money settings (fees, model, refund rules) | N | N | - | N | N | N | N | N | N | N | N | N | N | A | N |
Notes: OPS R* = opens a refund request for a patient (support case). R* refunds and adjustments = above `money.two_person_threshold_taka` (default BDT 2,000) a second FIN or ADM user must approve. FIN A* = never the same user who created the run.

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
| Accept an instant queue entry | N | N | - | N | N | S | S | N | N | N | N | N | N | N | N |
| Reassign a queue entry | N | N | - | N | N | N | R | N | N | N | N | N | N | N | N |
| See patient history for the consult | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| Close a consult (after sign or "no prescription") | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
| See own earnings and payouts | N | N | - | N | O | O | O | N | N | N | A | N | N | N | N |
| See doctor performance | N | N | - | N | O | O | O | N | N | N | N | N | A | A | A |
| Answer doctor-reviewed chats | N | N | - | N | S | S | N | N | N | N | N | N | N | N | N |
Notes: SUP S* = the whole shift queue with patient name, consult type and wait time; clinical detail only by opening the consult with a reason (R).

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
| Set brand (name, logo, colours) | N | N | - | N | N | N | N | N | N | N | N | N | N | A | N |
| Report a clinical incident | N | N | - | N | A | A | A | A | A | A | N | N | A | A | N |
| Investigate and close an incident | N | N | - | N | N | N | S | N | N | N | N | N | A | A | N |
Notes: ML S* = clinical keys only (danger list, medicine rules, AI rule text, clinical AI switches). ADM N* = only while holding ML (CR-02). APR A* = aggregate reports; no patient-level health data. OPS/FIN/ML S = tiles and reports of their own area; ML reports are de-identified.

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
| Manage perk tiers, coupons, invite rewards, token rules, customer types | N | N | - | N | N | N | N | N | N | N | S | N | N | A | N |
| Shop side reads any health data | N | N | - | N | N | N | N | N | N | N | N | N | N | N | N |
Notes: FIN S = view only. The last row is enforced by design: no endpoint returns health data to the shop side (FR-BNC-03).

### M15 Website and apps
| Action | PAT | FAD | DEP | CG | DOC | DUT | SUP | HW | PU | OPS | FIN | CE | ML | ADM | APR |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Read public website, blog, legal pages | A | A | - | A | A | A | A | A | A | A | A | A | A | A | A |
| Edit pages, blog, legal drafts | N | N | - | N | N | N | N | N | N | N | N | A | N | A | N |
| Sign in to the patient app or patient web | A | A | - | A | N | N | N | S* | N | N | N | N | N | N | N |
| Sign in to the doctor app | N | N | - | N | A | A | A | N | N | N | N | N | N | N | N |
| Sign in to the doctor console | N | N | - | N | A | A | A | N | N | N | N | N | A | N | N |
| Sign in to the admin panel | N | N | - | N | N | N | N | N | S* | A | A | A | A | A | A |
Notes: HW S* = assisted mode only (Gap G-04). PU S* = partner area only. A doctor who is also a patient uses a separate patient account in the patient app (Gap G-05).

## 4. Record-level rules (the policy check after the role check)

| ID | Rule | FR / source |
|---|---|---|
| RL-01 | A doctor may open a patient's record only while one of these holds: (a) the doctor is assigned to a consult with that person, from booking until `access.consult_window_days` after the consult closes (default 14, so the free report follow-up of FR-RX-12 works); (b) the patient shared items with the doctor and the share has not expired or been revoked (only those items); (c) an emergency access entry with a written reason, valid for `access.emergency_minutes` (default 60). | FR-DPT-02, FR-VLT-04, FR-FND-14, A16 |
| RL-02 | Inside a consult the doctor sees the profile, intake, voice note, current medicines and allergies, prescriptions and notes of the same person, minus items the patient hid (FR-ACC-10). Hidden items are never sent, not just greyed out. | FR-DPT-02, FR-ACC-10 |
| RL-03 | Emergency access: the reason field is required (minimum 20 characters), the patient is told in the access log and by notification after the fact (setting `access.emergency_notify_patient`, default true), and the medical lead reviews each entry; an entry not reviewed in `access.emergency_review_days` (default 3) shows on the ML dashboard. | FR-FND-14 |
| RL-04 | Family: each adult of a family group sees and manages the family's dependant profiles. An adult never sees another adult's record unless that adult shares it. A dependant who reaches `accounts.own_account_age` (default 16) is offered a move to an own account; after the move, the former family adults lose access unless the new account holder shares. | FR-ACC-03, FR-ACC-05, FR-ACC-16, DR-01, DR-05 |
| RL-05 | Caregiver: acts only within the scope the patient chose (scopes: book, join calls, see prescriptions, see vault, pay, see recordings). Every caregiver action stores `acting_for_profile_id` and shows the "acting for" bar. The patient can end the link at any time; the caregiver's tokens lose that scope at once. | FR-ACC-04, FR-ACC-10 |
| RL-06 | Health worker: acts for a patient only inside an assisted consult the patient agreed to; access ends when that consult closes. The consult record shows "assisted by". | FR-BKG-14 |
| RL-07 | Duty doctor: sees an instant queue entry's intake only after accepting it; sees doctor-reviewed chats routed to the duty queue of the current shift; sees critical value alerts of the shift. | FR-BKG-03, FR-AIP-06, FR-VLT-09 |
| RL-08 | Duty supervisor: sees the shift queue as a list (name, consult type, wait time, assigned doctor). Opening clinical content needs a reason (R). | FR-DOC-05 |
| RL-09 | Partner user: sees only orders whose `partner_id` equals the user's partner, and only the order fields in section 9.4. A partner user never searches patients. | FR-SVC-09 |
| RL-10 | Content editor: no permission touches a table marked sensitive. The CMS and template screens carry no patient data. Message templates hold placeholders only, never sample patient values. | F83, BR-09 |
| RL-11 | Operations and finance: see the person's name and contact, booking times, amounts and statuses; never clinical content (intake, notes, prescriptions, vault, transcripts) except a recording view for quality with a reason (OPS, FR-CALL-09). Support threads hold only what the user typed there. | NFR-02 |
| RL-12 | Approver: aggregates only; any count under `reports.min_cell_size` (default 5) is shown as "under 5" so small groups cannot be re-identified. | FR-ADM-08 |
| RL-13 | Doctor app accepts only tokens with the `app:doctor` ability; patient app only `app:patient`. A patient account signing in to the doctor app gets a clear refusal. | FR-WEB-08 |
| RL-14 | Lists filter at the database query by the same policy (no fetching then filtering in memory). Every list is paginated. | NFR-01, NFR-03 |
| RL-15 | Coverage (lead decision G20): emergency help (danger-sign check, emergency screen, helplines, nearest hospitals, AI danger path) works for everyone everywhere, signed in or not, inside or outside the coverage area. Only booking and paid services stop outside coverage, with a message. | FR-ADM-04, BR-14, FR-BKG-11, FR-NTF-07 |

## 5. Two-step login (FR-FND-04)

### 5.1 How it works per group (lead decisions G1, G2, G3 of 5 Dec applied)
| Group | First step | Second step | Library (checked 5 Dec) |
|---|---|---|---|
| Patient side (PAT, FAD, CG) | one-time code (OTP) by SMS to the phone number (in testing the code shows on the message log screen, K6) | account PIN (6 digits, set at sign-up, stored as a slow hash, checked on the server) OR device biometric; the account PIN is the same PIN as the app lock (G1) | own code for OTP and PIN; tokens by Laravel Sanctum |
| Staff side (DOC, DUT, SUP, HW, PU, OPS, FIN, CE, ML, ADM, APR) | phone + one-time code (G2; no password) | authenticator app code (TOTP) or the staff PIN; one-time recovery codes for a lost authenticator | TOTP part: Laravel Fortify two-factor pieces (enable, confirm with a code, challenge taking `code` or `recovery_code`, used recovery codes replaced; checked 5 Dec, context7 `/laravel/fortify`). Fortify's login flow assumes a password, so the OTP first step and the PIN option are our own code reusing Fortify's TOTP provider |

- How biometric counts as the second step: the server cannot see a fingerprint or face. After a sign-in with OTP + PIN on a device, the app may enrol a device key kept in the phone's secure hardware and unlocked by biometric; later sign-ins on THAT device prove the key (signed challenge). On a brand new device the second step is always the PIN.
- ON by default for every new user of every role. The "turn off" screen asks for the current second step first and writes an audit row; turning it on again also writes a row (FR-FND-04 acceptance).
- Two-step OFF means (G1): sign-in with the phone code only, also on a new device. RISK, stated plainly: anyone who receives that SMS (SIM swap, recycled number, a family member holding the phone, an SMS-reading app) gets the whole health vault. This overrides the "new device needs code + PIN" line of FR-ACC-13 for users who turned two-step off (the lead's call; recorded as Concern C-15 for Joy).
- Setting `two_step.roles_may_disable`: default = all roles (JR mm01, his decision).
- RECOMMENDATION (Concern C-01, not applied): remove DOC, DUT, SUP, ML, ADM, FIN, OPS from that list. Reason: these accounts sign prescriptions, see many patients' records or move money; with the phone code as the only first step, a SIM swap alone would then be enough.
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
| TOTP wrong attempts | 5 per 5 minutes (Fortify `two-factor` limiter) |

## 6. Sessions, devices and app lock

### 6.1 Tokens and sessions
- Mobile apps: one Laravel Sanctum personal access token per device install. `createToken(name, abilities, expiresAt)` stores only a SHA-256 hash; the plain token is shown once (checked 5 Dec, context7 `/laravel/sanctum`). Name = device id; abilities = `app:patient` or `app:doctor` plus scope abilities; `expires_at` = sign-in time + `sessions.mobile_max_days` (default 90 patient, 30 doctor). Idle limit: a token unused for `sessions.mobile_idle_days` (default 30 patient, 7 doctor) is refused (checked against `last_used_at`).
- Token storage on the phone: iOS Keychain / Android Keystore-backed secure storage only. Never in shared preferences, logs or crash reports.
- Web (Inertia: patient web, doctor console, admin): Laravel session cookie, `Secure`, `HttpOnly`, `SameSite=Lax`, CSRF on every form. Staff idle timeout `sessions.staff_idle_minutes` (default 30, NFR-01); patient web idle 60 minutes.
- Step-up (fresh proof) before sensitive actions: watch a recording, download a data export, change phone number, turn two-step off, emergency access, approve a payout or refund. Web and mobile: re-enter the PIN or TOTP (or device biometric key on an enrolled device), checked by the server, valid `sessions.step_up_minutes` (default 10). Laravel's own `password.confirm` middleware (checked 5 Dec) assumes a password, so we write an equal "confirm second step" middleware.
- Sign-out: deletes the current token (Sanctum `currentAccessToken()->delete()`, checked 5 Dec) and the device's push tokens.

### 6.2 Device list (FR-ACC-13)
- Each sign-in creates a `user_devices` row: device id, platform, model, app version, first and last seen, last IP (truncated to /24 for display), push token ids.
- The device list shows all rows; "sign out" revokes that device's tokens and push tokens. A new device sends a "new sign-in" notice to the other devices (push + SMS log).
- Several family accounts on one phone (FR-ACC-16): each account keeps its own token in secure storage; switching needs the app lock, not a new sign-in. Fraud rules must not count them as abuse (FR-FND-12): one device with accounts that all belong to one family group is allowed up to `family.max_members`.

### 6.3 App lock (FR-ACC-12; doctor app by proposed CR-03)
- The account PIN (6 digits, same PIN as the second step, G1) or fingerprint / face (platform biometrics). Asked on cold start and when returning from background after `app_lock.background_seconds` (default 60). Forgotten PIN: phone code, then a new PIN (G3, section 5.1).
- Proposed CR-03 (lead, 5 Dec): the doctor app gets the same app lock (PIN or biometric). Prescription signing by session (section 12) leans on it.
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
| T09 | I | Doctor browses patients without a consult | RL-01; emergency access needs a reason and ML review | doctor without consult gets 404; break-glass logs |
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
| T18 | I | Staff watch recordings out of curiosity | reason required, log row, monthly review report of staff views | view without reason refused |
| T19 | I | Patient replay after the window | server checks `recordings.patient_replay_days` per request | day 8 refused (FR-CALL-09) |
| T20 | T | Recording file replaced or edited | object key per track, SHA-256 stored at `egress_ended`, object lock / versioning on the bucket | hash check job |
| T21 | I | Transcript published to the patient by accident | AI agent token: `canPublish=false`, `canPublishData=false`, `hidden=true` set explicitly (omitted grants are allowed by LiveKit, checked 5 Dec); transcript goes only to the doctor channel | patient client receives no transcript data |
| T22 | D | Recording storage fills the disk | per-track egress, no compositing by default, size alerts, retention job (A2 tech fact-check item 1) | alert fires at 80% |

### 7.4 Prescriptions
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T23 | S | Someone signs as a doctor on an unattended device | session sign + app lock on the doctor app + recent-activity rule (section 12) | expired session cannot sign |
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
| T34 | R | Ledger edited to hide a loss | ledger rows insert-only (no update/delete grant); corrections as reversing rows | update on ledger fails |
| T35 | T | Rounding drift (floats) | integer whole taka everywhere, one money helper, half up (BR-11) | 7.5% of BDT 499 = BDT 37 |
| T36 | E | Coupon, invite or token abuse | fraud signals (FR-FND-12); per-user caps; tokens expire; ledger | seeded abuse shows in queue |
| T37 | S | Withdrawal below minimum or to a changed bank account | minimum check (FR-PAY-10); bank detail change needs step-up and a 48-hour cool-off before payout (proposal) | below-minimum refused |

### 7.6 AI
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T38 | E | Prompt injection in patient text makes the helper prescribe | refusal rules enforced by output checks, not only by the prompt; deterministic danger matcher first; no tools that act (07-ai.md) | dose-change prompts refused 100% |
| T39 | I | Health data sent to a vendor that keeps or trains on it | pseudonymised payloads; vendor adapter only after a no-retention term (Concern C-05); test data only now | payload inspector shows no name/phone/NID |
| T40 | T | AI invents a medicine or finding (hallucination) | every draft item needs a source transcript line; items without one are marked; doctor signs | item without source flagged |
| T41 | D | AI service down blocks care | "AI unavailable" path; doctor works manually; no clinical step waits on AI | stop AI service, consult completes |
| T42 | I | AI service reached from the internet | private network only; service token; no public port | port scan shows nothing |
| T43 | E | Missed danger sign in the patient helper | deterministic phrase list (ML data) runs before any model; evaluation gate = 100% recall on the set | evaluation report |

### 7.7 Admin settings, roles, audit and consent logs
| ID | STRIDE | Threat | Control | Test |
|---|---|---|---|---|
| T44 | E | Admin account takeover changes roles or fees | TOTP; step-up for role and money settings; new-admin-device notice; audit | role change without step-up refused |
| T45 | T | Audit or consent log edited | DB role of the app has INSERT and SELECT only on these tables; hash chain per row (`prev_hash`); daily chain check (NFR-09) | UPDATE fails; broken chain alerts |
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

Total: 54 threats, each with a control and a test.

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
| `otp-send` | 5 per phone per 60 min; 10 per device and per IP per 60 min |
| `otp-verify`, `pin-verify` | 5 per code / per 30 min per account |
| `second-step` (PIN or TOTP after the phone code, all roles) | 5 per 30 min per account |
| `two-factor` | 5 per 5 min |
| `api` (signed in) | 120 per minute per user |
| `public` (guest: doctor search, QR verify, CMS) | 60 per minute per IP; QR verify 30 per minute |
| `booking-write` | 10 per hour per user |
| `upload` | 30 per hour per user |
| `ai-helper` | 30 messages per hour per user; 200 per day |
| `webhooks` | 300 per minute per source |
| `exports` | 5 per day per user (data export, reports) |
Responses over the limit: HTTP 429 with a problem body and `Retry-After` (05-api.md).

### 8.4 Encryption
- In transit: HTTPS (TLS 1.2+) for web and API, WSS for Reverb, DTLS-SRTP for LiveKit media (WebRTC standard). HSTS on all hosts. Mobile apps refuse plain HTTP (FR-FND-03).
- At rest, layer 1: host disk encryption + encrypted database backups + bucket server-side encryption.
- At rest, layer 2 (application): Laravel `encrypted` casts on sensitive columns (checked 5 Dec: values are encrypted with the app key, need TEXT columns, and cannot be queried or searched). Key rotation with `APP_PREVIOUS_KEYS` (checked 5 Dec). Proposal: a separate data key (`DATA_ENCRYPTION_KEY`) for health columns, not the cookie key, so rotating one does not touch the other (build readiness decides).

| Encrypted field (column-level) | Why |
|---|---|
| NID number (+ a keyed hash "blind index" if search is needed) | restricted class in the government's own framing (R4 4.3) |
| address lines | personal data, not needed for queries |
| allergies, conditions free text, intake answers, voice-note transcript | health data |
| consult notes (SOAP), care plan text, doctor-reviewed chat text, in-call chat text | health data |
| diagnosis text on prescriptions | health data |
| AI drafts, AI live transcript lines, helper conversations | health data |
| report values typed or confirmed (observation values) | health data; alert check runs at write time |
| doctor bank account numbers | money |
| two-factor secrets and recovery codes | Fortify stores them encrypted |
| OTP and PIN | never stored plain: OTP as a short-lived hash, PIN as a slow password hash (not reversible) |
Kept plain (needed for queries): ids, phone number (login lookup), names, birth date, sex, district/upazila, drug codes and names on prescription items (reports, rule checks), statuses, amounts, timestamps.
- Files: every object (reports, voice notes, recordings per track, exports, PDFs) uses bucket encryption plus an application envelope key per object for recordings and voice notes (proposal; build readiness picks the method).

### 8.5 File uploads (FR-VLT-01, FR-CALL-06, FR-BKG-08)
1. The client reduces large files first (image re-encode, PDF compression to `uploads.target_kb`), shows the preview, the user confirms (FR-VLT-01).
2. Server issues a short-lived upload URL limited to the declared size and type (`uploads.allowed_types`, default JPEG, PNG, HEIC, PDF; audio AAC/OPUS/M4A for voice notes).
3. On completion: type check by file signature (magic bytes), not by extension or client MIME; size check; images re-encoded server-side and stripped of EXIF (GPS); PDFs checked for active content (JavaScript, embedded files) and refused if present.
4. Antivirus scan (ClamAV or equal, chosen in build readiness) in a queue; the file stays "pending" and unusable until clean.
5. Stored under a random key in a private bucket; served only by signed URLs that expire in `files.url_minutes` (default 5), with `Content-Disposition` and a separate file domain (no cookies).

### 8.6 Logging without health data
- Logs carry: request id, route name, actor id, role, record public ids, status, timing. Never: request bodies, OTPs, PINs, tokens, names, phone numbers (masked to last 3 digits), clinical text, file names given by users, AI prompts or outputs.
- A log processor with an allowlist of context keys drops anything else; a test feeds a full journey and greps the logs for seeded clinical phrases.
- Crash reporting (if used) runs with the same scrubbing and with no request bodies; the vendor choice waits for build readiness and goes on the processor list (Concern C-04).

### 8.7 Audit log (FR-FND-02, NFR-09)
- One `audit_logs` row per create, change and delete of health, money, consent, role and settings data, and per sensitive READ (record opened by staff or a doctor, recording view, export, emergency access).
- Fields: id, time (UTC), actor id, actor role, acting-for profile, action, entity type, entity public id, before and after (sensitive values stored encrypted), reason, request id, device id, IP (truncated).
- Append-only: the app's DB user has INSERT and SELECT only; each row stores `prev_hash` and `row_hash` (SHA-256 chain); a daily job checks the chain and alerts on a break. Same for `consent_logs`.
- Retention: longer than the data it proves (`retention.audit_logs.years`, default 7) (A0 M2, PDPA s.19 processing records at least 5 years).

### 8.8 Backup and restore (FR-FND-06)
- Database: nightly full dump + continuous WAL archive; files: bucket versioning + nightly copy to a second bucket. All encrypted; keys not stored with the backups.
- Restore proof: a scheduled job restores the last backup into a scratch database and compares row counts and the audit hash chain (FR-FND-06 acceptance); result shown on the admin status page.
- Deletion propagation (PDPA s.14): erasures are recorded in a `deletion_log`; any restore re-applies the deletion log before the system goes live again.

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
The retention job deletes on expiry and writes `deletion_log` (FR-FND-09). A legal hold flag on a person or consult stops deletion (complaint, incident, court request) and is set only by ADM with a reason.

### 9.2 Consent model
- Sign-up: at most two ticks (DR-02). Tick 1 (required): terms + privacy + call recording + AI listening (D1). Tick 2 (optional): product improvement + offers. Each stored with text version and text hash. The consent list is data so it can be split later (FR-ACC-06).
- Per consult: explicit consent row before the call token is issued (FR-ACC-07, BMDC 5.4).
- Re-consent at next sign-in after a text version bump (FR-ACC-08).
- Doctors: an onboarding tick for their own voice and face being recorded and AI-processed (A0 M20; biometric data, PDPA s.2(21)); proposed, see Gap G-06.
- Children: guardian consents for a dependant (FR-ACC-05).

### 9.3 Data rights flows (FR-ACC-11)
| Request | Flow | Result |
|---|---|---|
| Download my data | patient asks (step-up) > job builds a zip: JSON (FHIR-shaped) + PDFs of prescriptions + vault files + consent history (recordings excluded; they go through the recording request) > notice > signed link valid 24 h, 3 downloads | file, logged |
| Correction | patient asks with text > OPS routes: profile fields fixed by OPS with audit; clinical content routed to the authoring doctor, who amends (never edits) | amended version or a reasoned refusal, in 30 days (PDPA s.12 notice) |
| Deletion | patient asks > OPS checks holds and records the doctor must keep (BMDC 5.8.2) > deletes what may be deleted, restricts the rest (hidden from all but legal hold), closes the account if asked | deletion log row; the patient gets a list of what was kept and why |
| Withdraw tick 2 | any time in settings | offers stop at once |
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
| AI vendor (only when switched on, test data now) | pseudonymised text or audio of the consult or chat | name, phone, NID, address |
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
| P7 | Security measures incl. encryption, pseudonymisation, restore testing (s.17) | sections 8.4, 8.8, AI pseudonymisation | none |
| P8 | Retention no longer than needed (s.18); processing records 5 years (s.19) | retention per class (9.1); audit 7 years | adviser: clinical retention period (Concern C-03) |
| P9 | Breach notice to the Authority (s.20), form and time set by rules not yet made | incident runbook with a 72-hour internal target (proposal) | adviser |
| P10 | Cross-border transfer conditions; transfers can be stopped; classification rules may force local storage (s.29) | config-only move to a Bangladesh server (FR-FND-10); NID kept in its own table so it can be mirrored alone (R4 4.3) | adviser + Joy (hosting decision) |
| P11 | Cyber Security Act 2026: prompt incident report to National CERT | incident runbook names it | adviser |
| P12 | Telecom Act s.71 eavesdropping risk if a platform records without consent (R1 6b) | recording only after tick 1 + consult consent; invited users must be registered (DR-03) | adviser |

## 10. Payment security (summary; endpoints in 05-api.md)
- Checkout prices are computed on the server; the client sends only ids, coupon code and token amount.
- SSLCommerz (checked 5 Dec, context7 `/websites/developer_sslcommerz_doc_v4`): the IPN POST carries `status`, `tran_id`, `val_id`, `amount`, `currency`, `verify_sign`, `verify_key`, `risk_level`. The docs say `tran_id`, `amount`, `currency_type` and `currency_amount` "need to be validated with your system database". Our rule: (1) find our payment by `tran_id`; (2) call the Order Validation API (`validator/api/validationserverAPI.php`, sandbox host for now) with `val_id`; (3) accept only status VALID/VALIDATED with matching amount and currency; (4) `risk_level = 1` puts the payment on hold for FIN review (the docs say to hold the service); (5) idempotent per `tran_id`. Browser return URLs (success/fail/cancel) only show a waiting screen; they never mark a payment paid.
- Refund API needs our public server IP registered with SSLCommerz (A2 tech fact-check item 9); sandbox only now.

## 11. Call security (LiveKit; details in 05-api.md)
- Room = one per consult, named by the consult public id. Join tokens are minted by Laravel only for participants of that consult (RL rules), TTL `calls.token_minutes` (default 10; reconnects use the live connection).
- Grants set explicitly. LiveKit grants omitted `canPublish`, `canSubscribe`, `canPublishData` by default (checked 5 Dec: "Omitted permissions are granted"). So every token sets all three, plus `canPublishSources` (camera + microphone for video consults; microphone only for audio consults; screen share off).
- AI listener and recorder identities use `hidden=true`, `canPublish=false`, `canPublishData=false`, `canSubscribe=true`; the recorder uses `recorder=true` (checked 5 Dec).
- Server-side only: `roomCreate`, `roomAdmin`, `roomRecord` are never in a client token.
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
| Medical lead | quality review, incident, complaint | stream, reason required | yes, reason |
| Admin / operations | service and call quality review | stream, reason required (DR-23) | yes, reason; monthly report of staff views |
| Duty supervisor | incident on own shift | stream, reason required | yes, reason |
| Patient, after the window | recording request: request > approve (ML or ADM) > deliver (OPS, a time-limited stream link or a supervised copy) > close (FR-ADM-05) | tracked workflow | yes |
| Anyone else (finance, content, partners, caregivers by default, approver) | never | - | - |
- No download endpoint exists for any role. Deletion at `retention.recordings.years` (default 5) unless on legal hold.
- Mode per speciality (`recordings.mode_by_speciality`: audio+video / audio / off), default audio+video (DR-08). A0 M8 risk stays: stored video of examinations (skin, women's health) is the highest-harm data (Concern C-11).

## 14. Concerns (each: my proposed answer, owner)
| ID | Concern | My proposed answer | Owner |
|---|---|---|---|
| C-01 | Two-step may be turned off by all roles (his JR mm01), including doctors, admin, finance | Keep the setting, but default `two_step.roles_may_disable` to patient-side roles only (PAT, FAD, CG); staff roles keep it on | Joy |
| C-02 | One required tick bundles terms, privacy, recording and AI; PDPA asks for "specific" consent for sensitive data; withdrawing it = closing the account | Keep two ticks (DR-02) but show the four items as separate lines under tick 1 with "read more"; ask the adviser if this counts as specific | Joy + adviser |
| C-03 | Clinical record retention: requirements say 5 years for recordings; BMDC gives no period | Clinical record 5 years from last activity as default; adviser to set the real period | Joy + adviser (Dr. Moin for clinical view) |
| C-04 | Foreign processors (FCM, APNs, AI vendor, crash reporting, hosting outside Bangladesh) and PDPA s.29 | No clinical text in pushes; AI test data only; processor list kept; config-only move to Bangladesh hosting | Joy + adviser |
| C-05 | AI vendor may retain or train on audio and text | Only vendors with a written no-retention / no-training term go on the allowlist; fake AI until then | Joy |
| C-06 | Own-account age 16 (DR-05) vs PDPA child under 18 | Keep 16 as the setting default per his decision; flag that 16-17 may still need guardian consent under PDPA | Joy + adviser |
| C-07 | Number move without the old SIM is the easiest takeover path; the evidence (NID / birth certificate photo, video selfie) is itself sensitive identity data (G11) | Support check task in operations per G11 + second staff approval (proposal) + 72-hour freeze link to the old number + evidence deleted 30 days after closure | Joy + operations |
| C-08 | Session signing with no fresh proof (DR-11) | Add the 12-hour last-full-sign-in guard as a setting (can be set to 0 = off) | Joy (+ medical lead later) |
| C-09 | Legal weight of a session signature (ICT Act, CCA certificates) | Fine for test data; adviser answers before real patients | Joy + adviser |
| C-10 | Supervisor silently joining a live consult would break the consent model | Not built; supervisor can only reassign or open after the call with a reason | Dr. Moin (clinical governance) |
| C-11 | Full video recorded by default for every speciality (DR-08), incl. intimate examinations | Keep default per his decision; ship the per-speciality setting with skin and women's health preset to audio (proposal, he decides) | Joy + Dr. Moin |
| C-12 | Admin holds the medical lead role (CR-02): one person approves clinical rules and reviews their own changes | Accept for sample data; before real patients a named medical lead must hold ML and ADM must lose it | Joy / medical lead later |
| C-13 | Medicine explainer (FR-AIP-04) explains the patient's own medicine = "specific advice" (counselling) that BMDC 7.4 bars for AI (R5 B) | Build it behind a switch, default OFF until the adviser answers (see 07-ai.md) | Joy + adviser |
| C-14 | Staff quality review of recordings (admin, operations) reaches very sensitive video | Reason + log + monthly staff-view report to ML; sampling rule instead of free browsing (proposal) | Joy |
| C-15 | Two-step off = phone code only, also on a new device (lead G1); one SMS then opens the whole health vault | Keep per G1; show a clear warning on the "turn off" screen; keep new-device notices; recordings and exports still ask for the PIN as step-up | Joy |
| C-16 | Forgotten PIN reset by phone code only (G3) makes the PIN reset a one-factor path | Reset signs out all other devices, notifies them, and a 24-hour cool-off blocks recordings and exports on the new device | Joy |
| C-17 | Staff sign in with a phone code first (G2), so SIM swap is the main staff threat | Strong case for C-01 (staff keep two-step on) and TOTP rather than PIN for DOC, ADM, FIN | Joy |

## Gaps for the lead
| ID | Gap or contradiction | Where | Proposed resolution |
|---|---|---|---|
| G-01 | Who may invite or remove an adult from a family group is not stated (FR-ACC-16) | requirements section 2, FR-ACC-16 | family holder invites and removes; any adult may leave; a removed adult keeps own records |
| G-02 | FR-FND-04 lets a user turn two-step off, but FR-ACC-13 always needs code + PIN on a new device | FR-FND-04 vs FR-ACC-13 | RESOLVED by lead G1: two-step off = phone code only, also on a new device; FR-ACC-13 acceptance should read "while two-step is on" (lead to word it in spec.md / a CR if needed) |
| G-03 | Two-step factor for patients is not named in requirements | FR-FND-04 | RESOLVED by lead G1: account PIN or device biometric, same PIN as the app lock |
| G-13 | Proposed CR-03 (doctor app gets the app lock) is not yet in requirements | FR-ACC-12, FR-WEB-08 | lead raises CR-03 for Joy |
| G-04 | The health worker has no named app or screen (patient app, doctor console or admin?) | FR-BKG-14, role table | patient app "assisted mode" signing in with a staff account; A3 to confirm in 06-screens |
| G-05 | A doctor who is also a patient: one account with two roles, or two accounts? FR-WEB-08 refuses patient logins in the doctor app | FR-WEB-08 | two separate accounts (simplest, keeps data apart) |
| G-06 | Doctor consent for own voice/face recording and AI processing is not an FR (A0 M20) | FR-DOC-01 | add an onboarding consent row for doctors (data only, same consent table) |
| G-07 | Corporate plans (FR-SVC-07) imply a corporate admin who manages members; no such role among the 15 | FR-SVC-07, roles | members managed by OPS in this build; corporate admin role later by CR |
| G-08 | Medicine explainer default not in DR-09 / P9 list | FR-AIP-04, DR-09 | default OFF (Concern C-13) |
| G-09 | FR-NTF-06 lets the doctor give feedback on the consult; who sees it is not stated | FR-NTF-06 | doctor feedback visible to OPS and ML only, never public |
| G-10 | Retention of AI transcripts, drafts and helper chats is not a named setting in section 8 | settings catalogue | add `retention.transcripts.years`, `retention.ai_chat.days` (defaults in 9.1) |
| G-11 | "See who opened my record" is not an FR but follows from NFR-02 "access logged" | NFR-02 | add as Should under M02 or drop |
| G-12 | No FR covers the doctor's bank detail change cool-off or the two-person rule on refunds and payouts | M08 | add as settings `money.two_person_threshold_taka`, `payouts.bank_change_cooloff_hours` |
