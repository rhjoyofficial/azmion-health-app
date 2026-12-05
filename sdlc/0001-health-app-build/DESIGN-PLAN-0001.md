# Stage 2 Design plan + shared contract (every agent reads this first)

- Change: `sdlc/0001-health-app-build/` · Tier T2 · Stage 2 Design · product owner Joy
- Inputs (accepted): `requirements.md` (165 FR, BR-01..14, NFR-01..12, DR-01..25, CR-01 iOS too, CR-02 no named medical lead), `intent.md`.
- Joy's order 5 Dec: "on figma only keep the files or pages necessary, other remove them; must have a full case study so we can publish it, design system, features flow with each action; complete all 100% then come to me"; "generate the logo and necessary things, make your own, must use real images from online resources"; "plan first then move, can run multiple agents".
- Repo: `H:\WORK\AZMION\healthcare-app-2026-12-03` (git, branch `design/0001-spec`). Agents NEVER run git commit/push; the lead commits.
- Figma file: `ZwupI8SFRsgTUa8nXdtSSp` (https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp). Each agent writes ONLY to its own pages (table below).

## 1. Output files (owner = the agent that writes it; nobody edits another's file)
| File | Owner |
|---|---|
| `spec/01-architecture.md`, `spec/02-data-model.md`, `spec/08-settings-rules.md` | A1 spec-core |
| `spec/03-permissions-security.md`, `spec/05-api.md`, `spec/07-ai.md` | A2 spec-security-api |
| `spec/06-screens.md`, `spec/04-flows.md` | A3 screens-flows (FIRST: the screen list drives Figma) |
| `design/assets/photos/*` + `design/assets/CREDITS.md`, `design/brand/*` (logo SVG/PNG exports) | A4 brand-design-system |
| `spec/09-concerns.md`, `spec.md`, `SPEC-REVIEW-0001.html`, `SPEC-SUMMARY-0001.pdf` | lead |
| `spec/RED-TEAM-0001.md` | R red team (fresh context) |
All spec paths are under `sdlc/0001-health-app-build/`.

## 2. Figma pages (final file has ONLY these; old v0.1 pages are renamed/rebuilt or removed)
| Page | Owner | Content |
|---|---|---|
| `00 Cover` | F5 | cover, file guide, credits for photos |
| `01 Case Study` | F5 | full publishable case study (problem, research, users, decisions, design system, screens, flows, outcome); replaces old frame 15:2 (delete it after) |
| `02 Brand & Logo` | A4 | logo (own vector mark, EN + BN wordmark), clear space, sizes, app icons (patient + doctor), splash, colour story, photo style + the photo library |
| `03 Design System` | A4 | tokens (variables), text styles EN + BN, components with variants and states, patterns (empty, loading, error, partial, full), iOS + Android notes |
| `04 Patient App` | F1 | every patient-app screen from `spec/06-screens.md` (ids PA-xx), 390x844 |
| `05 Doctor App` | F2 | every doctor-app screen (DA-xx), 390x844 |
| `06 Website` | F3 | public website + patient web (WB-xx), 1440 wide + 390 mobile for key pages |
| `07 Doctor Console` | F3 | doctor web console (DC-xx), 1440x900 |
| `08 Admin` | F4 | admin panel (AD-xx) for every admin role, 1440x900 |
| `09 Documents` | F4 | A4 prescription (light, prints only filled sections), receipt, invoice, data export, QR verify page |
| `10 Feature Flows` | F6 | every feature flow with each action: step boxes + screen thumbnails + decision diamonds + error branches; ids FL-xx from `spec/04-flows.md`; prototype links between screens for the main journeys |
Old pages now: `00_Cover_&_Case_Study` (0:1), `01_Design_System` (1:2), `02_Mobile_App (390x844)` (1:3, v0.1 frames M0..M6), `03_Desktop_Web_&_Doctor_Console (1440x900)` (1:4, D1..D4). A4 renames 1:2 -> `03 Design System` and creates `02 Brand & Logo`; F1 renames 1:3 -> `04 Patient App` and upgrades/replaces the v0.1 frames; F3 takes D1 (website) and D2-D4 (console) into its pages and deletes 1:4 when empty; F5 renames 0:1 -> `00 Cover` and creates `01 Case Study`.

## 3. Fixed decisions (do not change; a conflict goes to the lead in your final report)
- Stack: Flutter (patient_app + doctor_app + shared packages) for Android 10+ and iOS 15+; Laravel + PostgreSQL API; React via Inertia for website, doctor console and admin (same Laravel app); LiveKit self-hosted for calls; small Python AI service (fake AI first, vendor adapter); queue + S3-compatible storage. Exact versions are fixed later in build readiness (not now).
- Repo layout: `apps/server` (Laravel + Inertia React), `apps/mobile/{patient_app,doctor_app,packages/core,packages/ui}`, `services/ai`, `infra/local`, `sdlc`, `design`.
- Layers: server = Http (controllers, requests) > Actions/Services (business rules) > Domain models > Repositories/Eloquent; mobile = presentation > state > domain > data (API client). Global components and generics reused first.
- IDs: time-ordered UUID (v7) public ids everywhere in URLs and API; no guessable ids. Tables snake_case plural. Timestamps stored UTC, shown Asia/Dhaka, dates DD/MM/YYYY, Latin digits default.
- Money: integer WHOLE TAKA (`*_taka` bigint), round half up in ONE shared money helper; ledger for every money and token movement.
- Roles (15): patient (account holder), family adult, dependant profile (no login), caregiver, doctor, duty doctor, duty supervisor, health worker, partner user, operations staff, finance staff, content editor, medical lead (Admin holds it now, CR-02), admin (super), approver (read).
- Language per app (DR-22): patient app + website Bangla first (EN toggle); doctor app, console, admin English first; drug names in English CAPITALS; advice in Bangla.
- AI: D1 = silent listening, consent at registration only; one switch per capability; AI never prescribes; danger signs show emergency help first.
- Consent: max two ticks at sign-up (DR-02). Child age 16 (setting). Recordings: full call audio+video, our server, patient replay 7 days stream only, admin quality review logged with reason.
- Doctor signs from logged-in session (no PIN), optional biometric; QR verify.
- Test data only: doctors and BMDC numbers marked "Sample"; never a real patient.
- Writing: plain English, no em dash, short sentences. Bangla only inside files/Figma, never printed to the terminal (it crashes the Windows console).

## 4. Screen and flow ids
Screens: PA-01.. (patient app), DA-01.. (doctor app), WB-01.. (website), DC-01.. (doctor console), AD-01.. (admin), DOC-01.. (documents). Flows: FL-01.. Each screen row in `spec/06-screens.md` lists: id, name, app, FR ids, purpose, main actions, states needed. Figma frame names start with the id: `PA-07 · Doctor profile`.
Every data screen is drawn in its full state; every list/data screen also gets empty, loading and error variants (a compact row beside it); forms show validation error; partial state where it matters (offline, AI unavailable, call service down).

## 5. Real images (Joy: "must use real images from online resources")
- Sources: Unsplash and Pexels only (free licence, commercial use allowed). Prefer South Asian / Bangladeshi people and settings, phones in hand, rural and town clinics, families. No logos or brand names in shot. No image that suggests a real named doctor is on the platform: captions in the case study say "Photos: Unsplash / Pexels; people shown are models, not users".
- Download the original file into `design/assets/photos/<short-name>.<ext>` and write one line per photo in `design/assets/CREDITS.md`: file, source page URL, photographer, licence. Then upload into Figma (upload_assets) and reuse by imageHash.
- Existing photo library frame 2:71 on the design system page holds 10 photos already used by v0.1 (doctor faces Nusrat, Farhana, Sharmin, Tanvir, Mahmud; caregiver Arif; hero video call; clinic desk); keep and reuse them, add their credits if missing.

## 6. Brand
- Working name "BioHealth" (a setting; final name not cleared, so the logo must work with a name swap: mark + separate wordmark). Bangla wordmark "বায়োহেলথ".
- Colours from v0.1 variables: primary #0E7C74 (teal), ai #5B47D6 (violet, AI only), perk #8A5F00 (gold, Bionic perks only), danger #C62828, warning #B45309, success #1E7B45, info #1D5FA8, ink #0F1B2A..#98A2B3, bg #F7F9FA, night #0B1220 (dark). Fonts: Inter (EN) + Hind Siliguri (BN).
- Logo: own vector, drawn in Figma (no stock logo, no AI raster): simple, works at 16 px, one colour and full colour, light and dark, app icon for patient app (teal) and doctor app (night + teal accent, clearly different).

## 7. Order of work and % plan
| Step | Who | Depends on | % of Stage 2 |
|---|---|---|---|
| 1 Screen list + flows spec | A3 | requirements | 10 |
| 1 Architecture, data model, settings | A1 | requirements | 12 |
| 1 Security, API, AI | A2 | requirements | 10 |
| 1 Brand, logo, photos, design system v0.2 | A4 | — | 13 |
| 2 Patient app screens | F1 | A3 + A4 | 12 |
| 2 Doctor app screens | F2 | A3 + A4 | 8 |
| 2 Website + doctor console | F3 | A3 + A4 | 8 |
| 2 Admin + documents | F4 | A3 + A4 | 8 |
| 3 Feature flows (every action) | F6 | screens | 6 |
| 3 Case study + cover | F5 | screens | 5 |
| 3 Red team of the spec | R | spec files | 3 |
| 4 spec.md, concerns, review form, PDF, QA, commit + PR | lead | all | 5 |

## 8. Definition of done (Stage 2)
- Every FR id appears in `spec.md` "Requirements covered" mapped to a spec part and (if it has UI) a screen id; script check = 0 missing.
- Every screen id in `spec/06-screens.md` exists as a Figma frame with that id; every flow FL-xx exists on `10 Feature Flows`.
- Figma has only the 11 pages above; no leftover v0.1 frames; every photo credited.
- Red-team findings fixed or listed as concerns with an owner.
- Joy gets `SPEC-REVIEW-0001.html` and gives "accept spec". No code before that.

## 9. Lead decisions on the screen gaps (G1-G20 in spec/06-screens.md section 9), 5 Dec
- G1 patient: phone code, then second step = account PIN or biometric (same PIN as app lock); two-step off = phone code only. G2 doctors/staff: phone code + authenticator (TOTP) or PIN. G3 forgotten PIN = phone code, then new PIN. As drawn.
- G4 withdrawing tick 1 = account close/deletion request; tick 2 free. G5 instant GP: pay before queue; auto refund after the max wait (setting). G6 doctor-reviewed chat fee = setting (may be 0). G7 extra settings go to spec/08.
- G8/G9 health worker + partner portal = menus inside the admin web app, phone-width responsive. G10 patient web = booking, queue, calls, consults, vault, prescriptions, account, notifications (AI helper, services, perks app-only) -> listed for Joy as a concern.
- G11 lost-SIM number move = operations support check. G12 last adult cannot leave while dependants remain. G13 doctor feedback = internal note about consult/service, after admin approval -> Joy concern. G14 one ratings switch. G15 dependant recording replay = its family adults within 7 days.
- G16 DECIDED (security default, proposed CR-03 for Joy): the doctor app gets the same app lock (PIN/biometric); draw the 2 extra DA screens (DA-53 App lock, DA-54 Set/reset PIN).
- G17 receipt every payment; invoice for packages, plans, service orders. G18 PDF labels bilingual EN/BN, drug names CAPITALS, advice Bangla. G19 B-list behaviour from rule data (warn or refuse + reason). G20 emergency help everywhere; only booking stops outside coverage.

## 10. Lead decisions on the red team (spec/RED-TEAM-0001.md), 5 Dec
- RT-01/02 ledger: every posting row balances against a named account in the chart of accounts (add coupon/promo expense, token liability, doctor payable, bank/gateway clearing). Refunds are NEW entries with their own amount (partial refunds allowed, total refunded never above paid); the doctor's share is reversed by a clawback line; a doctor balance may go negative and is netted from the next earnings (never paid out while negative).
- RT-03 caregiver: a caregiver whose sharing includes "consult on my behalf" gives the per-consult consent; the doctor can also record a spoken consent at call start (endpoint + checklist item); the join token needs either.
- RT-04 emergency access: only duty doctor / duty supervisor, only for a patient in their open case or queue or a danger alert, 30 minutes, instant alert to admin, patient told afterwards in the access history.
- RT-05 two-step: requirements keep Joy's word (default = all roles may turn it off). Spec keeps that default AND the review form asks Joy one decision: staff roles cannot turn it off (my recommendation). Not changed silently.
- RT-06 instant queue: ONE model: server offers each waiting patient to one free duty doctor at a time (accept timer setting), then the next; no broadcast race.
- RT-07 seed/reset: artisan commands only (`sample:seed`, `sample:reset`), refused when not in sample mode; admin web shows a read-only "Sample data" status, no reset button.
- RT-08 health worker: works in the admin web app (lead decision G8); add endpoints for health-worker patient search/register (scoped to patients they registered or are booking for, with the patient's consent code) and booking; permissions aligned in 03.
- RT-09 late payment: IPN after the hold expired: re-take the slot if still free, else automatic full refund + notification + one-tap rebook.
- RT-10 payouts: ONE mechanism: doctor withdrawal requests (allowed when AVAILABLE balance >= minimum setting) are paid by finance in payout batches; no separate compute-and-pay-all run.
- RT-11 deletion: delete or anonymise clinical and profile data; finance and consent rows that law or audit needs are kept with the identity replaced by a tombstone id; the audit log stays append-only and points to the tombstone.
- RT-12 AI privacy: say it plainly: call audio and transcripts contain spoken identity; minimisation applies to structured fields; vendor must agree to no retention and no training (already a concern).
- RT-13 D1 is locked: doctors and invited registered family consent to recording and AI listening in their own onboarding terms (add doctor onboarding consent); not reopened.
- RT-14 rule data: single-person publish is allowed only in sample mode (flagged on every version); before real use a named medical lead must exist (concern for Joy/Dr. Moin).
- All Medium/Low mismatches: the owner of the file aligns to the canonical source: tables and settings = 02/08 (A1), endpoints/channels/permissions = 05/03 (A2), screens/flows = 06/04 (A3). Missing doctor app lock screens DA-53/DA-54 are added by A3.
- Round 2 add-ons: RT-22 a new device always asks the account PIN even when two-step is off (keeps FR-ACC-13 whole; decision for Joy). RT-42 a patient may withdraw AI listening alone and keep the service (AI off for that patient; decision for Joy, D1 not reopened). RT-16 invite reward after the friend's first paid purchase = proposed CR-04 (FR-BNC-05 acceptance line). RT-17 a doctor who is also a patient keeps a separate patient account; the doctor app refuses non-doctor logins. Screens now 293 (PA 104, DA 56, WB 29, DC 32, AD 66, DOC 6), flows 54.
