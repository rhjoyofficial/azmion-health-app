# 09 Concerns and open decisions (spec 0001)

- Owner: lead · Stage 2 Design · 5 Dec 2026
- Sources: `03-permissions-security.md` section 12 (C-01..C-21), `01-architecture.md` section 13 (gaps 1-20), `RED-TEAM-0001.md` (rounds 1-3), `DESIGN-PLAN-0001.md` sections 9-10.
- Rule: nothing here was changed silently. Part A goes on the spec review form for Joy. Parts B-D carry a default the build follows until the named owner answers. None of them blocks building on test data.

## Part A: decisions for Joy (on `SPEC-REVIEW-0001.html`)

| Id | Question | Recommendation (the default if he says "use recommendation") | Source | Needs a CR? |
|---|---|---|---|---|
| JQ-01 | May staff roles (doctor, duty doctor, supervisor, medical lead, admin, finance, operations, health worker, partner) turn two-step sign-in off? | No. Only patients and family adults may turn it off. Staff sign prescriptions, see many records or move money; one SIM swap would be enough. | D-SEC-1, C-01, C-17, RT-05 | Yes, small: FR-FND-04 acceptance line |
| JQ-02 | A new device always asks the account PIN (staff: second step), even when two-step is off. | Yes. Keeps FR-ACC-13 whole. Two-step off then means "phone code only on a device I already used". | D-SEC-2, C-15, RT-22, G-02 | No (keeps FR-ACC-13) |
| JQ-03 | Medicine explainer (FR-AIP-04, a Must). BMDC 7.4 may count explaining a patient's own medicine as advice. | (a) Ship it as "refuse with a doctor link" now; a limited explainer only after the adviser and the medical lead approve the content. The switch stays off. | D-SEC-3, C-13, RT-23 | Yes: FR-AIP-04 acceptance line |
| JQ-04 | May a patient withdraw AI listening alone and keep using the service? (D1 stays locked: consent at registration, silent listening.) | Yes, as a per-person switch with its own consent purpose. The doctor then works without AI for that patient. | C-18, RT-42 | Yes: G4 wording in requirements |
| JQ-05 | Doctor app lock (PIN or biometric), the same as the patient app. | Yes. Screens DA-53 and DA-54 are drawn. | CR-03 proposed, G16 | Yes: CR-03 |
| JQ-06 | Invite reward: when the friend signs up (requirements) or after the friend's first paid purchase? | After the first paid purchase. A sign-up reward invites fake accounts. | CR-04 proposed, RT-16 | Yes: CR-04 |
| JQ-07 | Patient web scope: booking, instant queue, calls, consults, health vault, prescriptions, account, notifications. AI helper, services and perks stay app only. | Yes, as listed. | G10 | No |
| JQ-08 | Doctor feedback to the company: an internal note about a consult or service, seen by admin; nothing public. | Yes. | G13 | No |
| JQ-09 | Test logins: 14 logins (one per role) plus one dependant profile inside a sample family, because a dependant has no login by definition. | Yes, this meets FR-FND-15. | 01 gap 1 | No |
| JQ-10 | Doctor fees: a fee per speciality, consult type and mode, plus an optional fee for one doctor that overrides it. | Yes, allow the per-doctor override (admin sets it). | 01 gap 6 | No |
| JQ-11 | A doctor passes a consult to a doctor with a higher fee. Who pays the difference? | The patient never pays more; the difference is a platform cost. A lower fee refunds the difference. | 01 gap 7 | No |
| JQ-12 | Reward tokens worth part of a taka: redeem rounds the amount DOWN to whole taka and spends only the tokens needed. | Yes. | 01 gap 8 | No |
| JQ-13 | Full video recording for every speciality (his word DR-08). Skin and women's health might be preset to audio only. | Keep video as the default. Ship the per-speciality setting with skin and women's health preset to audio; admin can change it. | C-11 | No |
| JQ-14 | Signing a consult after a long session: ask a fresh sign-in after 12 hours? | Yes, as a setting (0 = off). | C-08 | No |

## Part B: questions for the legal adviser and Dr. Moin (before real patients, not before the test build)

| Id | Concern | Default in the build | Owner |
|---|---|---|---|
| C-02 | Tick 1 bundles terms, privacy, recording and AI; data law may want "specific" consent for health data | Two ticks (DR-02); tick 1 shows the four items as separate lines with "read more" | Joy + adviser |
| C-03 | How long to keep clinical records (BMDC gives no period) | 5 years from last activity (setting) | Adviser + Dr. Moin |
| C-04 | Foreign processors (push services, AI vendor, crash reports, hosting) and cross-border rules | No clinical text in pushes; processor list kept; hosting moves by config | Joy + adviser |
| C-05, C-19 | AI vendor may keep or train on audio and text; call audio is identifiable health data | Fake AI until a vendor signs no-retention and no-training terms and a data processing agreement | Joy + adviser |
| C-06 | Own account at 16 (DR-05) vs the data law's child under 18 | 16 as the setting default; adviser confirms | Joy + adviser |
| C-09 | Legal weight of a session signature on a prescription | Fine for test data; adviser answers before real use | Adviser |
| C-10 | A supervisor joining a live consult silently would break the consent model | Not built; supervisor can reassign, or open after the call with a reason | Dr. Moin |
| C-12 | Admin holds the medical lead role now (CR-02), so one person writes and publishes clinical rules | One-person publish only in sample mode, flagged on every version; a named medical lead plus a second clinician before real use | Joy + Dr. Moin |
| C-21 | Emergency access is narrow: a patient not in the shift's queue, consults or alerts gets no in-app record access | Accept for this build (30 minutes, duty doctor or supervisor, own shift's case, review within 1 day) | Dr. Moin |
| Gap 12 | Platform collects the money: may need a payment licence under the draft payment rules | Both money models behind a setting; doctor service and platform fee kept as separate ledger lines | Adviser |
| Gap 16 | NID and date of birth may be "restricted" data with an in-country copy rule | NID in its own table; date of birth stays on the person (age rules need it) | Adviser |

## Part C: build readiness concerns (Stage 3a)

| Id | Concern | Default | Owner |
|---|---|---|---|
| BR-1 | Call recording and the AI agent need Docker (LiveKit Egress, Redis). This PC has BIOS virtualization off and no WSL. The same blocks the Android emulator. | Turn on virtualization in the BIOS (Joy, 5 minutes, one restart), or run those services on the Mac. Real Android phone over USB until then. | Joy |
| BR-2 | The community LiveKit PHP SDK lags the protocol | Laravel only makes access tokens and checks webhooks; egress and the agent run from the Python service with the official SDK | Lead |
| BR-3 | iOS builds need the Mac | Flutter builds for iOS and the iOS simulator run on the Mac | Joy (Mac access) |
| BR-4 | One phone number was in the first commit's history on GitHub (removed from the files the same day; the repo is private) | Leave it (his word "no need dr. newton now"); a history rewrite only if he asks | Joy |

## Part D: accepted risks with a guard in the design

| Id | Risk | Guard | Owner |
|---|---|---|---|
| C-07 | Moving a number without the old SIM is the easiest takeover | Operations support check, second staff approval, 72-hour freeze link to the old number, evidence deleted 30 days after closure | Operations |
| C-14 | Staff quality review reaches very sensitive video | Narrow roles (RT-41), reason, log, monthly staff-view report to the medical lead | Medical lead |
| C-16 | A forgotten PIN is reset by phone code only | Reset signs out other devices, notifies them, 24-hour cool-off on recordings and exports | Joy |
| C-20 | Health worker lookup could confirm that a number belongs to a patient | Exact number only, initials only, rate limit, log; nothing more without the patient's own code | Operations |
