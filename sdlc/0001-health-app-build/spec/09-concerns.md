# 09 Concerns and open decisions (spec 0001)

- Owner: lead · Stage 2 Design · 5 Dec 2026 · answers recorded 6 Dec 2026
- Sources: `03-permissions-security.md` section 12 (C-01..C-21), `01-architecture.md` section 13 (gaps 1-20), `RED-TEAM-0001.md` (rounds 1-3), `DESIGN-PLAN-0001.md` sections 9-10.
- Rule: nothing here was changed silently. Part A goes on the spec review form for Joy. Parts B-D carry a default the build follows until the named owner answers. None of them blocks building on test data.

## Part A: decisions for Joy (on `SPEC-REVIEW-0001.html`)

All 14 answered on 6 Dec 2026. Nine took the recommendation (JQ-02, 04, 05, 06, 07, 08, 09, 10, 14); three of those still needed a CR (JQ-04 = CR-07, JQ-05 = CR-03, JQ-06 = CR-04). Five changed the design: JQ-01 (CR-05), JQ-03 (CR-06), JQ-11 (CR-08), JQ-12 (CR-09), JQ-13 (CR-10). The CRs are in requirements.md section 12; where each landed in the spec is in spec.md section 8.

| Id | Question | Recommendation (the default if he says "use recommendation") | Source | Needs a CR? | Answer 6 Dec |
|---|---|---|---|---|---|
| JQ-01 | May staff roles (doctor, duty doctor, supervisor, medical lead, admin, finance, operations, health worker, partner) turn two-step sign-in off? | No. Only patients and family adults may turn it off. Staff sign prescriptions, see many records or move money; one SIM swap would be enough. | D-SEC-1, C-01, C-17, RT-05 | Yes, small: FR-FND-04 acceptance line | CHANGED, CR-05: only patients, family adults, doctors and duty doctors may turn it off; every other staff role keeps it on |
| JQ-02 | A new device always asks the account PIN (staff: second step), even when two-step is off. | Yes. Keeps FR-ACC-13 whole. Two-step off then means "phone code only on a device I already used". | D-SEC-2, C-15, RT-22, G-02 | No (keeps FR-ACC-13) | Recommended |
| JQ-03 | Medicine explainer (FR-AIP-04, a Must). BMDC 7.4 may count explaining a patient's own medicine as advice. | (a) Ship it as "refuse with a doctor link" now; a limited explainer only after the adviser and the medical lead approve the content. The switch stays off. | D-SEC-3, C-13, RT-23 | Yes: FR-AIP-04 acceptance line | CHANGED, CR-06: explainer ON in the test build within his D4 words (general purpose of a medicine on the own prescription + dose reminders, never a dose change); C-13 stays before real patients |
| JQ-04 | May a patient withdraw AI listening alone and keep using the service? (D1 stays locked: consent at registration, silent listening.) | Yes, as a per-person switch with its own consent purpose. The doctor then works without AI for that patient. | C-18, RT-42 | Yes: G4 wording in requirements | Recommended, CR-07 (new FR-ACC-18) |
| JQ-05 | Doctor app lock (PIN or biometric), the same as the patient app. | Yes. Screens DA-53 and DA-54 are drawn. | CR-03, G16 | Yes: CR-03 | Recommended, CR-03 |
| JQ-06 | Invite reward: when the friend signs up (requirements) or after the friend's first paid purchase? | After the first paid purchase. A sign-up reward invites fake accounts. | CR-04, RT-16 | Yes: CR-04 | Recommended, CR-04 |
| JQ-07 | Patient web scope: booking, instant queue, calls, consults, health vault, prescriptions, account, notifications. AI helper, services and perks stay app only. | Yes, as listed. | G10 | No | Recommended |
| JQ-08 | Doctor feedback to the company: an internal note about a consult or service, seen by admin; nothing public. | Yes. | G13 | No | Recommended |
| JQ-09 | Test logins: 14 logins (one per role) plus one dependant profile inside a sample family, because a dependant has no login by definition. | Yes, this meets FR-FND-15. | 01 gap 1 | No | Recommended |
| JQ-10 | Doctor fees: a fee per speciality, consult type and mode, plus an optional fee for one doctor that overrides it. | Yes, allow the per-doctor override (admin sets it). | 01 gap 6 | No | Recommended |
| JQ-11 | A doctor passes a consult to a doctor with a higher fee. Who pays the difference? | The patient never pays more; the difference is a platform cost. A lower fee refunds the difference. | 01 gap 7 | No | CHANGED, CR-08: cheaper doctor = difference into the wallet; dearer doctor = the patient pays (wallet first, then pay now, else a due added to the next booking) |
| JQ-12 | Reward tokens worth part of a taka: redeem rounds the amount DOWN to whole taka and spends only the tokens needed. | Yes. | 01 gap 8 | No | CHANGED, CR-09: tokens across the whole service, value a setting (120 tokens = 1 taka), earn rules, usage-based discount tiers; redeem rounds down |
| JQ-13 | Full video recording for every speciality (his word DR-08). Skin and women's health might be preset to audio only. | Keep video as the default. Ship the per-speciality setting with skin and women's health preset to audio; admin can change it. | C-11 | No | CHANGED, CR-10: video recording default everywhere; admin may change the mode for any speciality or consult type; no audio-only presets |
| JQ-14 | Signing a consult after a long session: ask a fresh sign-in after 12 hours? | Yes, as a setting (0 = off). | C-08 | No | Recommended |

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
| C-13 | Medicine explainer (FR-AIP-04): BMDC 7.4 may count explaining a patient's own medicine as advice | Switch `helper.medicine_explainer` ON in the test build (CR-06), sample data only. Limits: only medicines on the patient's own signed prescription, general purpose from approved content, reminders from the prescription timing, any dose question refused with a doctor link, AI label on every answer. The adviser and the medical lead check the content and wording before real patients | Adviser + Dr. Moin |
| C-22 | Reward tokens worth part of a taka (120 tokens = 1 taka, CR-09) cannot be posted in a whole-taka money book | Token grants and expiry post in the token book only; the money book posts the expense (5130) only at redeem, in whole taka; the outstanding token value is a report figure (remaining tokens divided by tokens per taka, rounded down). The accountant confirms this treatment before real money | Accountant + Joy |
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

## Part E: assumptions from the spec review round, for Joy to confirm

Made while carrying CR-03..CR-14 through the spec on 6 Dec. Each is marked ASSUMPTION where it lives. Changing one is a setting or a small spec edit, not a redesign.

| Id | Assumption | Where | Why |
|---|---|---|---|
| AS-01 | Caregiver (CG) and supervisor (SUP) are not on the CR-05 list, so a patient who is also a caregiver, or a doctor rostered as supervisor, keeps two-step on | 03 M02, 04 FL-04, 06 PA-94, DA-48 | CR-05 names PAT, FAD, DOC, DUT only; the rule "every role must be on the list" follows from it. Joy may add CG or SUP to the allowed list |
| AS-02 | The fee difference on a pass is the list fee difference; a wallet credit is never more than the money actually paid | 02 rows 18a to 18e, 04 FL-58 | a discounted or token-paid booking must not create new money |
| AS-03 | Loyalty tiers count spend or consults per paying account | 02 loyalty_status, 08 `loyalty.*` | family members share one payer |
| AS-04 | Perk tier and loyalty tier discounts do not stack; the better one applies (`loyalty.stack_with_perk` false) | 08, 06 PA-28 | keeps the margin predictable; a setting |
| AS-05 | A new token value re-values every open token at once; the admin screen shows the old and new total before saving | 06 AD-72, 08 `tokens.per_taka` | lots keep no taka snapshot (C-22) |
| AS-06 | Health videos are for signed-in patients only, stream only, no comments | 05 M16, 06 PA-105..107, WB-30 | no public medical content without a login; comments need moderation |
| AS-07 | A bedtime dose reminder rings at 22:00 and the patient may move it | 02 prescription_items, 04 FL-63 | CR-14 gives "bedtime" without a time |
| AS-08 | Minutes are allowed with "before food" and "after food" only | 02 prescription_items, 05 prescription PUT | matches the Figma "Rx timing" variants |
