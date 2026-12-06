# 04 Flows: every feature flow, each action (Stage 2 Design)

- Change: `sdlc/0001-health-app-build/` · Tier T2 · Stage 2 Design · owner of this file: A3 screens-flows
- Inputs: `DESIGN-PLAN-0001.md`, `requirements.md` (174 FR after the spec review CRs of 6 Dec), `intent.md`, `spec/06-screens.md` (screen ids used below).
- How to read: each flow has a header (actors, trigger, preconditions, FR ids), a step table (one user or system action per row) and a Mermaid chart. "Branch" names the step a path jumps to. "System" rows are server actions. Notifications are named by channel: push, in-app (notification centre), SMS log, email log (testing mode: SMS and email go to the message log AD-61).
- F6 draws these on Figma page `10 Feature Flows` with screen thumbnails per step.
- Spec review 6 Dec: FL-04, FL-23, FL-25, FL-29, FL-30, FL-31, FL-47 and FL-54 changed; FL-55 to FL-63 are new (health videos, fee difference on a pass, tokens and loyalty, AI listening withdrawal, brand from settings, recording mode rules, prescription timing).
- Realtime: channel and event names are ONLY those in `spec/05-api.md` section 5 (RT-15), for example `private-doctors.{doctor_id}` (`queue.offer`), `private-bookings.{booking_id}` (`queue.position`, `queue.assigned`), `private-consults.{consult_id}`, `presence-duty-shifts.{duty_shift_id}` (`alert.critical_value`), `private-ops`, `private-finance`, `private-governance`.
- Fixed rules applied in every flow: two consent ticks max at sign-up; child = under 16 (setting); whole taka money; doctor signs from the logged-in session; separate doctor app; full call recorded, patient replay 7 days, admin quality review logged with reason; test data only, doctors marked "Sample".

## FL-01 Patient sign-up and consent

- Actors: new patient; system
- Trigger: patient opens the app for the first time
- Preconditions: patient app installed (same Flutter build on Android and iOS); network on; phone number not yet registered
- FR: FR-ACC-01, FR-ACC-02, FR-ACC-06, FR-ACC-09, FR-ACC-12, FR-ACC-15, FR-ACC-17, FR-FND-04, FR-FND-05, FR-NTF-01, FR-WEB-05, FR-WEB-07

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | start checks (version, session, network) | PA-01 | no session: go to welcome | no network: offline state PA-19, retry to step 1 |
| 2 | patient | pick Bangla or English, optional large text | PA-02 | language saved on the device | none |
| 3 | patient | type phone number, tap send code | PA-03 | number checked; one-time code sent (testing: message log AD-61) | bad number: V on PA-03; 6th request in window: rate-limit message, wait |
| 4 | patient | type the 6-digit code | PA-04 | code verified; number is new, so sign-up continues | wrong code: V with tries left; too many: locked N minutes; number already registered: sign-in path FL-02 |
| 5 | patient | read texts (optional), tick 1 (required) | PA-05, PA-06 | none yet | continue without tick 1: V "required" |
| 6 | patient | tick 2 (optional: improvement and offers), continue | PA-05 | consent log rows written: 1 or 2 rows, each with text version | save fails: X, retry step 6 |
| 7 | patient | fill profile: name, birth date, sex, district, upazila, language, allergies, conditions; NID optional | PA-08 | account and own profile created; completeness % computed | missing required field: V; upazila outside coverage: PA-20 (can still finish sign-up) |
| 8 | patient | set a PIN, turn biometric on or skip | PA-09 | PIN stored (hashed); two-step ON by default | PINs differ: V |
| 9 | patient | allow notifications after the explainer | PA-12 | push token saved | denied: continue; banner on home offers PA-14 help |
| 9b | patient | Android: follow the per-brand background and autostart steps | PA-104 | marked done on the device | skip: reminder banner later; no Google services: SMS fallback explained |
| 10 | system | open home | PA-15 | welcome in-app message; completeness banner if under 100% | none |

```mermaid
flowchart TD
  A["PA-01 start checks"] -->|no session| B["PA-02 language"]
  A -->|offline| A0["PA-19 offline, retry"] --> A
  B --> C["PA-03 phone"]
  C -->|rate limit| C
  C --> D["PA-04 code"]
  D -->|wrong code| D
  D -->|number exists| FL02["go to FL-02 sign in"]
  D --> E["PA-05 consent, tick 1 required"]
  E -->|tick 1 missing| E
  E --> F["consent rows saved with versions"]
  F --> G["PA-08 profile"]
  G -->|outside coverage| G1["PA-20 message"] --> H
  G --> H["PA-09 PIN and biometric"]
  H --> I["PA-12 notifications"]
  I --> I2["PA-104 background setup, Android"]
  I2 --> J["PA-15 home"]
```

## FL-02 Sign in on a new device (second step)

- Actors: patient; system
- Trigger: a registered patient signs in on a new phone
- Preconditions: account exists. A new device ALWAYS asks the account PIN (FR-ACC-13), even when two-step is off; two-step off only skips the PIN on known devices (RT-22, lead to confirm)
- FR: FR-ACC-01, FR-ACC-13, FR-FND-04, FR-FND-05, FR-ACC-08

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | type phone number | PA-03 | code sent | rate limit: wait |
| 2 | patient | type code | PA-04 | code ok; device is new | wrong code: retry |
| 3 | patient | type account PIN or use biometric (always on a new device) | PA-11 | device added to the device list; push to other devices "new sign-in" | wrong PIN: tries left; locked: help via support call-back (FL-22) |
| 4 | system | check consent versions | none | versions current | a version changed: re-consent FL-43 |
| 5 | patient | set app lock on this phone | PA-09 | PIN / biometric saved locally | skip biometric |
| 6 | system | open home | PA-15 | none | none |
| 7 | patient | later: open devices list, sign out an unknown device | PA-95 | session revoked; audit row | none |

```mermaid
flowchart TD
  A["PA-03 phone"] --> B["PA-04 code"]
  B -->|wrong| B
  B --> C{"new device or two-step on?"}
  C -->|yes| D["PA-11 PIN"]
  C -->|known device, two-step off| E
  D -->|locked| D1["support call-back FL-22"]
  D --> E{"consent current?"}
  E -->|no| F["FL-43 re-consent"]
  E -->|yes| G["PA-09 app lock"] --> H["PA-15 home"]
  F --> G
```

## FL-03 Family group: add adult, add dependant, switch account on one phone

- Actors: account holder (adult A); second adult (adult B); system
- Trigger: adult A wants to manage the family's health in the app
- Preconditions: adult A signed in; family member limit not reached
- FR: FR-ACC-03, FR-ACC-05, FR-ACC-16, FR-ACC-10, FR-ACC-12, FR-FND-12

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | adult A | open Me, then Family group | PA-84, PA-86 | group shown (adults + dependants) | none |
| 2 | adult A | tap add dependant; fill child name, birth date, sex, relation | PA-87 | dependant profile created; under 16 = child rules | limit reached: add disabled with reason |
| 3 | adult A | tap invite adult; type adult B's phone and relation | PA-88 | invite sent (push / SMS log) | invitee already in another group: allowed, adults may be in several groups (RT-30) |
| 4 | adult B | sign up or sign in (FL-01 / FL-02) and accept the invite | PA-89 | B joins the group with own login; B can manage the dependants | B declines: invite closed; A notified |
| 5 | adult B | on adult A's phone: open account switcher, add account | PA-16, PA-03 | B signs in on the same phone; both accounts kept | none |
| 6 | system | note same-device family accounts | none | family accounts on one phone are NOT counted as a fraud signal; coupons and invite rewards still one per device per period (RT-49) | non-family accounts on one device: fraud queue AD-24 |
| 7 | adult A | open account switcher, pick adult B | PA-16 | app asks the app lock of B | none |
| 8 | adult B | unlock with B's PIN or biometric | PA-10 | switched to B; home shows B's view | wrong PIN: tries left; locked: verify by code |
| 9 | adult B | pick the child in the person picker; book (FL-05) | PA-17 | acting-for bar shows the child; booking logged as by B for child | child booking without an adult: refused |
| 10 | adult A | set privacy: what B and doctors may see per person | PA-91 | sharing saved | none |

```mermaid
flowchart TD
  A["PA-86 family group"] --> B["PA-87 add dependant"]
  A --> C["PA-88 invite adult B"]
  B -->|limit reached| X["add disabled"]
  C --> D["B accepts PA-89"]
  D -->|declines| D1["invite closed"]
  D --> E["PA-16 add B on same phone"]
  E --> F["family accounts on one phone: not fraud"]
  F --> G["PA-16 switch to B"] --> H["PA-10 B unlocks"]
  H -->|wrong PIN| H
  H --> I["PA-17 pick child, acting-for bar"] --> J["FL-05 book for child"]
```

## FL-04 Two-step login off and on

- Actors: any user (patient shown; same on DA-48 and DC-30 for doctors); system. Staff never see an off switch (AD-01, AD-08 show "Required by your role")
- Trigger: user wants to turn the second step off, later back on
- Preconditions: signed in. Two-step is ON for everyone. The user may turn it off only when EVERY role they hold is in `two_step.roles_may_disable` (default PAT, FAD, DOC, DUT; admin may narrow the list, never add another role; CR-05, Joy 6 Dec). Staff second step = TOTP or PIN (G2). Turning it off skips the PIN on known devices only; a new device still asks it (RT-22)
- FR: FR-FND-04, FR-FND-02, FR-ADM-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | user | open Settings, Two-step login | PA-93, PA-94 | current state ON | a role not on the list: no switch, text "Required by your role"; end |
| 2 | user | tap turn off | PA-94 | asks the current second step | none |
| 3 | user | type the current PIN / code | PA-94 | two-step OFF; audit row; push "two-step was turned off" | wrong: V; locked after N tries |
| 4 | user | later: tap turn on | PA-94 | asks a fresh phone code | none |
| 5 | user | type code, confirm PIN | PA-94 | two-step ON; audit row; push | wrong code: retry |
| 6 | admin | (staff only) reset a staff member's second step | AD-08 | reset logged with reason | none |
| 7 | system | a role not on the list is added to a user with two-step off, or admin narrows the list | AD-08, AD-32 | two-step turned back ON (role trigger; TwoStepRoleGuardJob for list changes); push "two-step is on, required by your role"; audit row | none |

```mermaid
flowchart TD
  A["PA-94 two-step"] --> B{"every role on the list?"}
  B -->|no| B1["Required by your role"]
  B -->|yes| C["turn off"] --> D["type current second step"]
  D -->|wrong| D
  D --> E["OFF, audit row, push"]
  E --> F["turn on"] --> G["phone code + PIN"] --> H["ON, audit row"]
  R["role off the list added"] --> H
```

## FL-05 Find a doctor, book a scheduled consult, pay

- Actors: patient (or family adult / caregiver acting for); system; payment gateway (sandbox)
- Trigger: patient wants a consult at a later time
- Preconditions: signed in; person chosen; area in coverage
- FR: FR-BKG-01, FR-BKG-02, FR-BKG-04, FR-BKG-06, FR-BKG-11, FR-BKG-13, FR-DOC-07, FR-ACC-07, FR-PAY-01, FR-PAY-04, FR-PAY-05, FR-PAY-08, FR-PAY-09, FR-BNC-02, FR-BNC-04, FR-BNC-06, FR-ADM-04

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | tap Book on home | PA-15 | none | area outside coverage: PA-20, end |
| 2 | patient | answer the danger-sign check: "none of these" | PA-24 | none | a sign ticked: FL-07 |
| 3 | patient | search, pick speciality, open filters, apply | PA-21, PA-22 | list sorted by soonest available; only approved, in-date, on-duty doctors | no match: E state, clear filters |
| 4 | patient | open a doctor profile | PA-23 | BMDC 7.2 identity, fees, next free time | doctor on leave: next available date |
| 5 | patient | pick video or audio, date and slot | PA-26 | slot held for the hold time (setting); label set (first / follow-up) | slot just taken: X, pick another (one booking wins) |
| 6 | patient | fill pre-visit form, voice note (FL-08) | PA-27 | form saved as draft | symptom missing: V |
| 7 | patient | tick consult consent; open coupon / tokens; use wallet | PA-28, PA-29 | consult row created as "pending payment" with the booking; consent saved to it (RT-31); totals recalculated in whole taka, half-up rule | coupon invalid: V; price changed: refresh; caregiver without "consult on my behalf": consent left for the patient (FL-09 step 5) |
| 8 | patient | tap pay | PA-30 | SSLCommerz sandbox page (direct bKash / Nagad only when that switch is on) | gateway down: X, booking stays unpaid, retry until hold ends |
| 9 | gateway | payment confirmed (IPN) | PA-31 | booking confirmed; ledger lines; receipt DOC-02; tokens earned (FL-29) | failed: PA-31 failed, retry; hold expires before paying: slot freed, step 5; paid AFTER the hold: step 9b |
| 9b | system | late valid payment: re-take the slot if still free, else full automatic refund + push + one-tap rebook | PA-31 (paid late) | booking confirmed, or refund (FL-26) with reason "hold expired, paid" | none (RT-09) |
| 10 | system | send confirmation | PA-32 | push + in-app + SMS log; reminders scheduled at setting times | none |
| 11 | system | reminder before the consult | PA-64 / push | reminder push and SMS log | push fails: in-app centre still has it |

```mermaid
flowchart TD
  A["PA-15 Book"] -->|outside coverage| A1["PA-20"]
  A --> B["PA-24 danger check"]
  B -->|sign ticked| FL07["FL-07 emergency"]
  B --> C["PA-21 / PA-22 search and filter"]
  C --> D["PA-23 doctor profile"] --> E["PA-26 slot"]
  E -->|slot taken| E
  E --> F["PA-27 form + voice note"] --> G["PA-28 consent + price"]
  G -->|coupon invalid| G
  G --> H["PA-30 sandbox pay"]
  H -->|failed| H1["PA-31 failed, retry"] --> H
  H -->|hold expired, not paid| E
  H -->|paid after hold| L{"slot still free?"}
  L -->|yes| I
  L -->|no| L2["full refund + one-tap rebook"] --> E
  H --> I["PA-31 success, receipt"] --> J["PA-32 confirmed, reminders set"]
```

## FL-06 Instant GP queue ("see a doctor now")

- Actors: patient; duty doctor; duty supervisor; system
- Trigger: patient taps "see a doctor now"
- Preconditions: a duty shift is running (roster); patient signed in
- Model (RT-06): the server offers each waiting patient to ONE free duty doctor at a time for `queue.instant.accept_seconds`, then to the next; no broadcast list. The supervisor may assign by hand.
- FR: FR-BKG-03, FR-BKG-04, FR-BKG-11, FR-DOC-05, FR-DOC-07, FR-ACC-07, FR-PAY-01, FR-CALL-05, FR-PAY-03

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | tap see a doctor now | PA-15 | checks a shift is running | no duty doctor now: PA-39 E "next shift at TIME", offer FL-05 |
| 2 | patient | danger-sign check: none | PA-24 | none | sign ticked: FL-07 (priority to duty doctor after emergency info) |
| 3 | patient | short form, consent, pay | PA-27, PA-28, PA-30 | queue entry created on payment | payment fails: retry |
| 4 | system | show position and live waiting time | PA-39 | `queue.position` on `private-bookings.{booking_id}` | patient leaves queue: refund by rule (FL-26) |
| 5 | system | offer the patient to the first free rostered duty doctor only | DA-12 | `queue.offer` on `private-doctors.{doctor_id}`; that doctor rings (Android full-screen intent; iOS real CallKit call, answer = accept); SMS fallback if the app cannot ring | not accepted in `queue.instant.accept_seconds` or declined: offer moves to the next free duty doctor (step 5 again) |
| 6 | duty doctor | accept (answer) | DA-12 | patient sees doctor identity | none |
| 6b | supervisor | optional: assign a waiting patient to a doctor by hand | DC-19 | offer goes to that doctor | none |
| 7 | patient | see name, degree, BMDC no. for at least 5 s, tap start | PA-40 | call room ready | patient leaves: refund by rule |
| 8 | both | join call (FL-09) | PA-43, DA-16 | recording starts | call service down: X "call service unavailable", patient stays first in queue |
| 9 | system | no doctor accepted within `queue.instant.max_wait_minutes` | PA-39 | automatic refund (`refunds.instant_queue_timeout_bp`); push | none |

```mermaid
flowchart TD
  A["PA-15 see doctor now"] -->|no shift| A1["PA-39 empty, book instead"]
  A --> B["PA-24 danger check"]
  B -->|sign| FL07["FL-07"]
  B --> C["PA-27 / PA-28 / PA-30 pay"]
  C --> D["PA-39 queue, live wait"]
  D -->|leave| R["refund by rule FL-26"]
  D -->|max wait passed| R
  D --> E["DA-12 offer to ONE free duty doctor"]
  E -->|timeout or decline| E2["offer to next free doctor"] --> E
  S["DC-19 supervisor assigns by hand"] --> E
  E -->|accept| F["PA-40 identity shown"] --> G["FL-09 call"]
```

## FL-07 Danger-sign stop

- Actors: patient; system; duty doctor
- Trigger: a danger sign ticked at booking start, or the AI tags a chat as danger (FL-30)
- Preconditions: danger-sign list published (medical lead data, sample now)
- FR: FR-BKG-11, FR-NTF-07, FR-NTF-08, FR-AIP-05, FR-ADM-03, FR-BKG-03

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | tick a danger sign | PA-24 | booking stops | list fails to load: show 999 and continue button |
| 2 | system | open emergency screen | PA-25 | event logged (no clinical text sent anywhere else) | offline: helplines and hospitals from cache |
| 3 | patient | call 999 or a helpline | PA-25 | phone dialler opens | none |
| 4 | patient | open nearest hospital for own upazila | PA-25 | list from settings; call or map | upazila unknown: pick upazila |
| 5 | patient | tap talk to the duty doctor | PA-25 | priority entry in the instant queue (FL-06 step 3) | no duty doctor: stay on emergency screen with helplines |
| 6 | patient | tap "I am safe, go back" | PA-25 | returns to home, not to booking | none |

```mermaid
flowchart TD
  A["PA-24 sign ticked"] --> B["PA-25 emergency"]
  AI["AI danger FL-30"] --> B
  B --> C["call 999 / helpline"]
  B --> D["nearest hospital by upazila"]
  B --> E["talk to duty doctor"]
  E -->|duty doctor on| F["FL-06 priority queue"]
  E -->|none| B
  B --> G["I am safe, home"]
```

## FL-08 Pre-visit form and voice note

- Actors: patient; system (AI); doctor
- Trigger: booking step after the slot (FL-05 step 6, FL-06 step 3)
- Preconditions: slot held or queue entry
- FR: FR-BKG-07, FR-BKG-08, FR-AID-01, FR-VLT-04

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | type symptoms, pick since when, current medicines | PA-27 | draft saved | symptom empty: V |
| 2 | patient | tap record voice note | PA-13, PA-27 | mic explainer then OS dialog (first time) | mic denied: type only (P state) |
| 3 | patient | record, play back, delete or keep | PA-27 | voice note stored encrypted | longer than the max: auto-stop |
| 4 | patient | attach vault items to share with this doctor | PA-27 | share created for the consult window | none |
| 5 | system | AI makes a pre-visit brief from form, voice note, history | none | brief stored with AI label | AI unavailable: brief marked unavailable, doctor reads the form |
| 6 | doctor | open pre-brief, play the voice note | DA-13 / DC-05 | none | none |

```mermaid
flowchart TD
  A["PA-27 symptoms"] -->|empty| A
  A --> B{"record voice note?"}
  B -->|yes| C["PA-13 mic permission"]
  C -->|denied| D["type only"]
  C --> E["record, play, keep"]
  B -->|no| F
  D --> F["attach vault items"]
  E --> F
  F --> G["AI brief"]
  G -->|AI down| G1["form only"]
  G --> H["DA-13 doctor pre-brief"]
  G1 --> H
```

## FL-09 Call join, in-call documents and chat

- Actors: patient (or guardian with child); doctor; invited family member; system
- Trigger: consult time comes (or instant assignment)
- Preconditions: consult paid; consult consent row exists; doctor approved
- FR: FR-CALL-01, FR-CALL-02, FR-CALL-05, FR-CALL-06, FR-CALL-07, FR-CALL-08, FR-CALL-09, FR-CALL-12, FR-ACC-04, FR-ACC-05, FR-ACC-07, FR-DOC-07, FR-WEB-04, FR-AID-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | 10 minutes before: push "join soon" | PA-18 | push + in-app | none |
| 2 | doctor | open pre-brief, start call | DA-13 / DC-05 | room created; patient rings | call service down: DA-51, slot held |
| 3 | patient | phone rings (app closed) and answers | PA-42 | Android full-screen intent / iOS CallKit | declined: doctor sees "declined", may retry; no answer in N seconds: SMS "your doctor is calling, open the app" (RT-38) |
| 4 | patient | pre-call check: camera, mic, network | PA-41, PA-13 | devices ok | camera denied: audio; mic denied: cannot join, PA-14 |
| 5 | system | check consult consent and child rule | none | consent row exists (patient or guardian tick, caregiver with "consult on my behalf", or the patient's code in an assisted consult); child: guardian present | no consent row and the booking was made by a caregiver, health worker or acting-for adult: join in pending-spoken mode, no recording, no AI (step 5b); no consent row otherwise: join refused until the patient ticks in the app; child without adult: refuse |
| 5b | doctor | ask for consent aloud; patient says yes; tap "Patient agreed" | DA-57 / DC-06 | recorder starts only; consult still waiting; 2-minute timer | patient says no: step 5d |
| 5c | doctor | ask once more on the recording; tap "Confirmed" | DA-57 / DC-06 | doctor_verbal consent row with the recording offset; consult in progress; AI listener starts | no confirmation in 2 minutes: step 5d |
| 5d | doctor | tap "Patient refused" (or the timer ends) | DA-57 | recorded part deleted; call ended; consult cancelled; full refund (reason consent refused); patient sees PA-51 variant | none (RT-03) |
| 6 | patient | optional: invite a family member with a code | PA-49 | code sent to that registered member | member not registered: cannot invite |
| 7 | family member | type code and join | PA-50 | joins as a registered participant | wrong / expired code: V |
| 8 | both | talk on video | PA-43, DA-16 | full call recorded on our server (separate tracks); AI listens silently (D1) | weak network: FL-10 |
| 9 | patient | open documents sheet, share a vault item or a new photo | PA-46, PA-56 | file opens for both; saved to the consult | upload fails: retry |
| 10 | doctor | send a chat line | DA-18 | line saved to the consult; patient sees it in PA-45 | send fails: retry |
| 11 | system | AI / recording indicator | PA-43 | shown only if the indicator switch is ON (default off) | none |
| 12 | doctor | end the call (always allowed) | DA-16 | call closed; to post-call FL-12; closing the consult needs the checklist (FL-11) | none |

```mermaid
flowchart TD
  A["push join soon"] --> B["doctor starts DA-16"]
  B -->|call service down| B1["DA-51, slot held"]
  B --> C["PA-42 ring, answer"]
  C -->|declined| B
  C --> D["PA-41 pre-call check"]
  D -->|mic denied| D1["PA-14 help"]
  D --> E{"consent row + child rule ok?"}
  E -->|child without adult| E1["join refused"]
  E -->|no row, other booking| E0["join refused until patient ticks"]
  E -->|no row, caregiver / HW / acting-for booking| E2["DA-57 agreed: recorder only"]
  E2 --> E4["DA-57 confirmed on recording: consent row, AI on"]
  E2 -->|refused or 2 min| E3["part deleted, call ended, full refund"]
  E4 --> F
  E --> F["PA-43 / DA-16 video, recording, silent AI"]
  F --> G["PA-49 invite member by code"] --> F
  F --> H["PA-46 share document"] --> F
  F --> I["PA-45 / DA-18 chat"] --> F
  F -->|weak network| FL10["FL-10"]
  F --> J["end call any time, FL-11 checklist before close, FL-12"]
```

## FL-10 Weak network, drop, reconnect, service answer, call-back or refund

- Actors: patient; doctor; system; operations
- Trigger: network gets weak or the call drops
- Preconditions: call in progress
- FR: FR-CALL-03, FR-CALL-04, FR-CALL-05, FR-CALL-10, FR-PAY-03, FR-BKG-12, FR-NTF-05

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | bandwidth falls below the threshold | PA-47, DA-16 | video paused; audio kept (32 kbps); banner "switched to audio" | network recovers: offer video again |
| 2 | system | connection lost | PA-47 / DA-20 | reconnect overlay with a 20 s timer; quality line logs the drop | reconnects within 20 s: back to step 1 state |
| 3a | system | patient side gone after the timer | DA-20 | doctor sees "patient gone": wait or call back | patient rejoins: call continues |
| 3b | system | doctor side gone after the timer | PA-48 | slot held for the hold time (setting); patient sees "doctor disconnected" | none |
| 4 | doctor | after any dropped call, answer: did the patient get enough service? yes / no + note | DA-21 / DC-07 | answer saved | no answer: consult cannot close |
| 5a | system | answer = yes | PA-51 | consult moves to post-call (FL-12) | none |
| 5b | system | answer = no | PA-48 | call-back scheduled (setting) or refund by rule; patient push | none |
| 6 | doctor | call the patient back | DA-20 / DA-16 | patient phone rings (PA-42) | no answer: SMS fallback; still no answer after N tries: refund by rule (FL-26) |
| 7 | patient | ask refund instead of call-back | PA-48 | refund to original method (FL-26) | none |
| 8 | operations | sees the dropped consult and quality line | AD-16 | can contact patient (FL-22) | none |

```mermaid
flowchart TD
  A["call running"] -->|weak| B["PA-47 audio only"]
  B -->|better| A
  A -->|lost| C["reconnect 20 s"]
  C -->|back| A
  C -->|patient gone| D["DA-20 wait / call back"]
  C -->|doctor gone| E["PA-48 slot held"]
  D --> F["DA-21 service answer"]
  E --> F
  F -->|yes| G["FL-12 post-call"]
  F -->|no| H{"call-back or refund"}
  H -->|call-back| I["PA-42 patient rings"]
  I -->|no answer| J["FL-26 refund"]
  I --> A
  H -->|refund| J
```

## FL-11 Doctor in-call checklist

- Actors: doctor; system
- Trigger: call connected
- Preconditions: consult in progress
- Rule (RT-24): ending the CALL is always allowed (dropped, abusive or emergency call); CLOSING the consult (sign or close without prescription) needs every item ticked or an "unable to complete" reason.
- FR: FR-CALL-11, FR-ACC-05, FR-DPT-03

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | show the checklist strip with its 3 items open; consent status shown apart from the checklist | DA-16 / DC-06 | none | pending spoken consent: handled in DA-57 (FL-09 steps 5b to 5d), not in the checklist |
| 2 | doctor | say name and degree, tick item 1 | DA-17 | tick time saved | none |
| 3 | doctor | confirm patient age and identity, tick item 2 | DA-17 | saved | identity doubt: note; may end the call |
| 4 | doctor | for a child: confirm an adult is present, tick item 3 | DA-17 | saved | no adult: end the call, reschedule |
| 5 | doctor | end the call | DA-16 | call ends at once, whatever the checklist state | none |
| 6 | doctor | close the consult: sign (FL-12) or close without prescription | DA-27 / DA-29 | allowed when all items are ticked | items open: V; give an "unable to complete" reason to close |

```mermaid
flowchart TD
  A["DA-16 call"] --> B["DA-17 name and degree"] --> C["age and identity"]
  C --> D{"child?"}
  D -->|yes| E["adult present?"]
  E -->|no| X["end call, reschedule"]
  E -->|yes| F
  D -->|no| F["end call: always allowed"]
  A -->|any time| F
  F --> G{"all items ticked?"}
  G -->|yes| H["close: sign or no prescription"]
  G -->|no| I["unable to complete reason"] --> H
```

## FL-12 Post-call notes, AI drafts, prescription, sign, QR

- Actors: doctor; system (AI); patient
- Trigger: call ended with service answer yes (or no drop)
- Preconditions: checklist done; transcript exists (if AI on). Same steps on the doctor app (DA), the console (DC-08) and the console phone layout (DC-31)
- FR: FR-DPT-03, FR-DPT-04, FR-AID-04, FR-AID-05, FR-AID-06, FR-AID-07, FR-RX-01, FR-RX-02, FR-RX-03, FR-RX-04, FR-RX-05, FR-RX-06, FR-RX-07, FR-RX-09, FR-RX-10, FR-RX-11, FR-RX-14, FR-BKG-13, FR-VLT-02, FR-NTF-01, FR-DPT-08, FR-AID-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | AI drafts a SOAP note and prescription from the transcript | DA-22 / DC-08 | each line with confidence and source transcript line | AI unavailable: empty note, doctor writes by hand |
| 2 | doctor | accept, edit or delete each note line | DA-22 | every change kept as a diff | none |
| 3 | doctor | enter diagnosis | DA-23 | required field filled | none |
| 4 | doctor | add medicine: search, pick, dose, route, duration (or use a template) | DA-24, DA-32 | drug name in CAPITALS; rule badge from the current rule data version | blocked drug: cannot add; A-list drug when video was held less than the set seconds: refused with reason (RT-32); B-2 without prior evidence: tick "seen prior prescription" and link the vault item, or refused (RT-33) |
| 5 | system | check allergies and interactions | DA-25 | warning if seeded pair or allergy | doctor changes medicine or keeps with reason |
| 6 | doctor | add tests, follow-up date, label | DA-23 | lab order draft, follow-up draft | none |
| 7 | doctor | approve the AI Bangla care-plan advice (edit if needed) | DA-23 | approved text goes on the prescription; diff stored | AI off: type advice |
| 8 | doctor | preview the A4 PDF | DA-26 / DC-10 | only filled sections shown | none |
| 9 | doctor | tap sign (optional biometric quick confirm on the phone) | DA-27 | signed from the logged-in session; QR created; PDF DOC-01 made | no diagnosis: refused; session expired: sign in again (draft kept, DC-32) |
| 10 | system | deliver | DA-28 | prescription in patient vault; push "your prescription is ready"; medicine reminders created; lab order and follow-up created | push fails: in-app centre |
| 11 | doctor | alternative: close without prescription with a reason | DA-29 | consult closes | reason empty: V; checklist incomplete: "unable to complete" reason also needed |
| 12 | patient | open the prescription, scan the QR | PA-60, DOC-05 | QR page shows "valid" | fake QR: "not found" |

```mermaid
flowchart TD
  A["call ended"] --> B["DA-22 AI SOAP draft"]
  B -->|AI down| B1["write by hand"]
  B --> C["edit lines, diff stored"]
  B1 --> D
  C --> D["DA-23 diagnosis"]
  D --> E["DA-24 medicines"]
  E -->|blocked or A in audio| E
  E --> F["DA-25 interaction check"]
  F --> G["tests, follow-up, advice approved"]
  G --> H["DA-26 preview"] --> I["DA-27 sign from session"]
  I -->|no diagnosis| D
  I -->|session expired| I1["sign in, draft kept"] --> I
  I --> J["DA-28 signed + QR, vault, reminders, orders"]
  A --> K["DA-29 close without prescription"]
```

## FL-13 Amend or cancel a signed prescription

- Actors: doctor; patient; system
- Trigger: doctor finds a mistake or a needed change after signing
- Preconditions: prescription signed (signed prescriptions are never edited, BR-13)
- FR: FR-RX-08, FR-RX-06, FR-FND-02, FR-NTF-01

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | doctor | open the signed prescription, tap amend or cancel | DA-30 / DC-11 | none | not the signing doctor: refused |
| 2 | doctor | type the reason | DA-30 | none | empty reason: V |
| 3a | doctor | amend: edit, preview, sign | DA-23, DA-26, DA-27 | new version signed; old version kept; QR shows the current version | none |
| 3b | doctor | cancel: confirm | DA-30 | status cancelled; QR page shows "cancelled" | none |
| 4 | system | notify the patient | PA-60, PA-61 | push; banner on the prescription; reminders updated; pharmacy told if sent | none |

```mermaid
flowchart TD
  A["signed prescription"] --> B["DA-30 amend or cancel"]
  B --> C["reason"]
  C -->|empty| C
  C -->|amend| D["edit, preview, sign new version"]
  C -->|cancel| E["status cancelled"]
  D --> F["patient push, PA-61 versions, QR current"]
  E --> F
```

## FL-14 Send a prescription to a pharmacy with consent

- Actors: patient; partner pharmacy user; system
- Trigger: patient wants medicines delivered
- Preconditions: signed prescription; partner pharmacy in the area
- FR: FR-RX-13, FR-SVC-03, FR-SVC-09, FR-SVC-10, FR-PAY-01, BR-05

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open the prescription, tap send to pharmacy | PA-60, PA-62 | list of partner pharmacies + "my own pharmacy" (download only) | none in area: E, download PDF instead |
| 2 | patient | pick a pharmacy, address | PA-62 | none | none |
| 3 | patient | tick the consent to send | PA-62 | consent row saved for this send | no tick: V, nothing sent |
| 4 | patient | pay (if prepaid) | PA-30 | order created | payment fails: retry |
| 5 | pharmacy user | sees the order (minimum data) and accepts | AD-62 | patient push "accepted" | declines with reason: patient may pick another pharmacy (step 2) |
| 6 | pharmacy user | updates status: packed, sent, delivered | AD-63 | patient pushes per status; order list PA-70 | none |
| 7 | operations | tracks orders | AD-49 | none | stuck order: escalate |

```mermaid
flowchart TD
  A["PA-60"] --> B["PA-62 pick pharmacy"]
  B -->|none in area| B1["download PDF"]
  B --> C{"consent ticked?"}
  C -->|no| C1["not sent"]
  C -->|yes| D["pay"] --> E["AD-62 pharmacy accepts"]
  E -->|declines| B
  E --> F["AD-63 status updates"] --> G["PA-70 tracking"]
```

## FL-15 Lab order, home collection, report to vault

- Actors: patient; partner lab user; system; duty doctor (critical values)
- Trigger: tests on the prescription, or the patient buys tests
- Preconditions: partner lab in area
- FR: FR-RX-09, FR-SVC-01, FR-SVC-02, FR-SVC-09, FR-SVC-10, FR-VLT-02, FR-VLT-09, FR-PAY-01

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open prescription, tap order tests | PA-60, PA-65 | tests pre-filled | none |
| 2 | patient | pick lab, collection date and time, address | PA-65 | none | no lab in area: E |
| 3 | patient | pay | PA-30 | lab order created; receipt | payment fails: retry |
| 4 | lab user | accept and schedule collection | AD-62 | patient push with collection time | declines: patient picks another lab |
| 5 | lab user | mark sample collected | AD-63 | push | none |
| 6 | lab user | upload the report (reduce preview) | AD-63 | report lands in the patient vault (right person) | wrong file type: V |
| 7 | system | check values against critical ranges | none | critical: alert to duty doctor (FL-44) | none |
| 8 | patient | open the report | PA-53, PA-57 | push "report ready" | none |

```mermaid
flowchart TD
  A["PA-65 order tests"] --> B["pick lab, time, pay"]
  B --> C["AD-62 lab accepts"]
  C -->|declines| B
  C --> D["collected"] --> E["AD-63 upload report"]
  E --> F["vault PA-53"]
  E --> G{"critical value?"}
  G -->|yes| FL44["FL-44 alert duty doctor"]
```

## FL-16 Medicine reminders

- Actors: patient; system
- Trigger: a prescription is signed
- Preconditions: notifications allowed (else in-app only)
- FR: FR-RX-10, FR-NTF-01, FR-NTF-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | create reminders from doses and duration | PA-63 | schedule made per medicine | none |
| 2 | patient | edit times, pause or turn off | PA-63 | schedule saved | none |
| 3 | system | at dose time send a push with actions, also inside quiet hours unless the user turned that off for this reminder | PA-64 | push "take MEDICINE" | notifications off: due card on home PA-15 (RT-36) |
| 4 | patient | taken / snooze / skip | PA-64 | logged; snooze re-sends after N minutes | none |
| 5 | system | course ends | PA-63 | reminders stop | prescription amended: reminders updated (FL-13) |

```mermaid
flowchart TD
  A["prescription signed"] --> B["PA-63 reminders made"]
  B --> C["dose time push PA-64"]
  C -->|notifications off| C1["due card PA-15"]
  C --> D{"action"}
  D -->|taken| E["logged"]
  D -->|snooze| C
  D -->|skip| E
  E --> F["course ends, stop"]
```

## FL-17 Follow-up window report upload

- Actors: patient; doctor; system
- Trigger: patient gets a report after the consult
- Preconditions: consult closed; inside the follow-up window (days = setting)
- FR: FR-RX-12, FR-VLT-01, FR-DPT-01

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open the consult, tap send reports (days left shown) | PA-34, PA-71 | none | window closed: P state, book a follow-up (FL-05) |
| 2 | patient | add the report (FL-18) and a note | PA-55, PA-56, PA-71 | file reduced and stored | none |
| 3 | patient | send | PA-71 | free; doctor gets push and inbox item | none |
| 4 | doctor | open, read, reply with a note or book a follow-up | DA-34 / DC-15 | patient push | none |

```mermaid
flowchart TD
  A["PA-71"] --> B{"in window?"}
  B -->|no| B1["book follow-up FL-05"]
  B -->|yes| C["FL-18 upload"] --> D["send free"] --> E["DA-34 doctor reply"]
```

## FL-18 Vault upload with automatic reduce and preview

- Actors: patient (or family adult); system
- Trigger: patient adds a report or photo
- Preconditions: file type allowed (setting)
- FR: FR-VLT-01, FR-VLT-02, FR-VLT-03, FR-VLT-05

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | tap add file | PA-53, PA-55 | none | none |
| 2 | patient | pick camera, gallery or file | PA-55 | camera permission first time | denied: PA-14 |
| 3 | system | check type | PA-56 | allowed | not allowed: V with allowed list |
| 4 | system | reduce a large file on the phone to the target size | PA-56 | before / after size and reduced preview | reduce fails: try again or pick another file |
| 5 | patient | zoom preview, pick person, type, date | PA-56 | none | none |
| 6 | patient | confirm upload | PA-56 | progress; stored encrypted; timeline entry; cached for offline | upload fails: X, retry (file kept on phone) |
| 7 | patient | cancel instead | PA-56 | nothing uploaded | none |

```mermaid
flowchart TD
  A["PA-55 source"] -->|permission denied| A1["PA-14"]
  A --> B{"type allowed?"}
  B -->|no| B1["V message"]
  B -->|yes| C["reduce on phone"]
  C --> D["PA-56 preview, sizes"]
  D -->|cancel| X["nothing uploaded"]
  D --> E["confirm"] --> F["stored, timeline, offline cache"]
  E -->|fails| E1["retry"] --> E
```

## FL-19 Share vault items with a doctor, time-limited

- Actors: patient; doctor; system
- Trigger: patient wants a doctor to see past reports
- Preconditions: items in the vault
- FR: FR-VLT-04, FR-ACC-10, FR-DPT-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | select items, tap share | PA-53, PA-58 | none | none |
| 2 | patient | pick doctor, pick window (24 h, 7 days, custom) | PA-58 | share created; doctor push | none |
| 3 | doctor | open shared items inside the window | DA-14 / DC-13 | access logged | after the window: locked |
| 4 | patient | revoke or extend | PA-59 | share ends or extends; doctor loses access at once | none |

```mermaid
flowchart TD
  A["PA-58 pick items, doctor, window"] --> B["share active"]
  B --> C["DA-14 doctor views, logged"]
  B -->|window ends| D["locked"]
  B -->|PA-59 revoke| D
  B -->|extend| B
```

## FL-20 Review after a consult and admin approval

- Actors: patient; doctor; operations / admin; system
- Trigger: consult closed
- Preconditions: none
- FR: FR-NTF-06, FR-DPT-06, FR-ADM-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | offer the review form | PA-51, PA-52 | push "rate your consult" | none |
| 2 | patient | pick stars, write a comment, send | PA-52 | review saved as pending; not visible anywhere | no stars: V |
| 3 | doctor | optional feedback about the consult | DA-50 | saved as pending | skip |
| 4 | operations | open the moderation queue | AD-20 | pending reviews | none |
| 5 | operations | approve or reject with a reason | AD-20 | status saved; audit row | none |
| 6 | system | show approved reviews publicly only if the ratings switch is ON (default OFF) | PA-23, WB-05 | none | switch off: never shown publicly |

```mermaid
flowchart TD
  A["consult closed"] --> B["PA-52 review"]
  A --> C["DA-50 doctor feedback"]
  B --> D["pending"]
  C --> D
  D --> E["AD-20 moderation"]
  E -->|reject| F["hidden"]
  E -->|approve| G{"ratings switch on?"}
  G -->|no| F
  G -->|yes| H["shown on PA-23 / WB-05"]
```

## FL-21 Complaint to closure

- Actors: patient; operations; medical lead (if clinical); system
- Trigger: patient is unhappy with a consult, payment or order
- Preconditions: signed in (public complaints start on WB-13)
- FR: FR-NTF-04, FR-ADM-10, FR-PAY-03

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open complaints, new complaint | PA-101 | none | none |
| 2 | patient | pick topic, link the consult or order, write, attach, submit | PA-101 | complaint id and status "received"; push | text empty: V |
| 3 | operations | assign to self | AD-19 | status "in review"; patient push | none |
| 4 | operations | investigate, add notes, reply to the patient | AD-19 | patient sees the reply in PA-101 | needs money back: start refund (FL-26) |
| 5 | operations | clinical issue: escalate to incident | AD-19 | incident created (FL-35) | none |
| 6 | operations | close with outcome | AD-19 | status "closed"; patient push | none |
| 7 | patient | confirm closed or reopen with a reason | PA-101 | reopened goes back to step 3 | none |

```mermaid
flowchart TD
  A["PA-101 new complaint"] --> B["id, received"]
  B --> C["AD-19 assign, in review"]
  C --> D["investigate, reply"]
  D -->|money| R["FL-26 refund"]
  D -->|clinical| I["FL-35 incident"]
  D --> E["close with outcome"]
  E --> F{"patient"}
  F -->|confirm| G["closed"]
  F -->|reopen| C
```

## FL-22 Support chat and call-back

- Actors: patient; operations; system
- Trigger: patient needs help
- Preconditions: none
- FR: FR-NTF-05, FR-NTF-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open support, type a message, attach | PA-102 | thread created in the support inbox | send fails: retry |
| 2 | operations | claim and reply | AD-18 | patient push + in-app | none |
| 3 | patient | request a call-back, pick time | PA-102 | call-back task in AD-18 | no slot today: next day offered |
| 4 | operations | phone the patient, log the outcome | AD-18 | task closed with outcome | no answer: retry task, patient push |

```mermaid
flowchart TD
  A["PA-102 message"] --> B["AD-18 reply"]
  A --> C["request call-back"] --> D["task in AD-18"]
  D --> E["staff phones, logs outcome"]
  E -->|no answer| D
```

## FL-23 Doctor registration, approval, credential expiry and renewal

- Actors: doctor; operations / admin; system
- Trigger: a doctor wants to join
- Preconditions: none (test data: BMDC numbers marked Sample)
- FR: FR-DOC-01, FR-DOC-02, FR-DOC-03, FR-DOC-06, FR-DOC-08, FR-DOC-07, FR-WEB-08, FR-ACC-12, BR-03, FR-NTF-01

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | doctor | open For doctors, register (app or web) | WB-10, DA-05 / DC-02 | none | patient account in doctor app: DA-04 |
| 2 | doctor | fill personal, BMDC number, degrees, speciality, languages; upload documents | DA-05 | draft saved | missing item: V |
| 3 | doctor | give the onboarding consent (call recording, silent AI listening) and submit | DA-56 | consent row with version; application in the queue | no tick: V (RT-13) |
| 4 | operations | open the application, tick the checklist, enter expiry dates | AD-10, AD-11 | none | none |
| 5a | operations | approve | AD-11 | doctor push; doctor bookable once schedule exists | none |
| 5b | operations | ask for more info / reject with reason | AD-11 | doctor sees DA-06 with reason | resubmit: back to step 4 |
| 6 | doctor | after approval, first sign-in: set the app-lock PIN, biometric optional | DA-54, DA-53 | lock on (CR-03); detail FL-54 | PINs differ: V |
| 7 | system | credential nearing expiry (days = setting) | DA-45, DA-09 | push "credential due" | none |
| 8 | doctor | upload renewal | DA-45 | renewal waits for review | none |
| 9 | operations | approve renewal | AD-12 | warning cleared | rejected: doctor notified |
| 10 | system | credential expired | AD-12 | doctor hidden from booking; booked consults flagged for FL-25 handling | none |

```mermaid
flowchart TD
  A["DA-05 register"] --> A2["DA-56 onboarding consent"] --> B["AD-10 queue"] --> C["AD-11 checklist"]
  C -->|approve| P["DA-54 first sign-in, set app-lock PIN"] --> D["bookable"]
  C -->|more info / reject| E["DA-06 reason"] --> A
  D --> F["expiry near: DA-45 warning"]
  F --> G["upload renewal"] --> H["AD-12 approve renewal"] --> D
  F -->|expired| I["hidden from booking"]
```

## FL-24 Schedule, roster and duty status

- Actors: doctor; operations; duty supervisor; system
- Trigger: a new week
- Preconditions: doctor approved
- FR: FR-DOC-04, FR-DOC-05, FR-BKG-04, FR-BKG-03

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | doctor | set weekly hours, slot length, breaks | DA-36 / DC-17 | slots appear in the directory | overlapping hours: V |
| 2 | doctor | add leave | DA-37 | slots removed; booked consults in the range listed | consults affected: FL-25 |
| 3 | operations | build the roster: shifts, duty doctors, a supervisor per shift; publish | AD-14 | doctors get push "new shifts" | shift without supervisor: V; shift overlaps the doctor's open or booked slots: V (RT-27) |
| 4 | duty doctor | at shift start set "on duty" | DA-10 | instant queue routes to this doctor; live waits update | not rostered: switch disabled |
| 5 | duty doctor | short break / off | DA-10 | no new assignments | none |
| 6 | supervisor | watch the shift, reassign a waiting patient | DC-19 | patient moved; both doctors notified | none |

```mermaid
flowchart TD
  A["DA-36 weekly schedule"] --> B["slots in directory"]
  A --> C["DA-37 leave"] -->|booked consults| FL25["FL-25"]
  D["AD-14 roster publish"] --> E["DA-38 my shifts"]
  E --> F["DA-10 on duty"] --> G["instant queue routes"]
  G --> H["DC-19 supervisor reassigns"]
```

## FL-25 Doctor emergency: cancel, pass or reschedule, plus a care call

- Actors: doctor; patient; another doctor; operations; system
- Trigger: the doctor cannot hold a booked consult
- Preconditions: consult booked
- FR: FR-DPT-09, FR-NTF-01, FR-NTF-05, FR-PAY-03, FR-BKG-05, FR-PAY-11

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | doctor | open the consult, tap emergency action | DA-11, DA-39 / DC-21 | none | none |
| 2 | doctor | pick cancel, pass or reschedule; type reason | DA-39 | none | no reason: V |
| 3a | doctor | pass: pick a doctor who has a free slot at the same time; DA-40 shows each fee and the difference | DA-40 | that doctor's free slot is booked through the same no-double-booking rule. Same fee: consult moves to their queue. Cheaper: consult moves, the difference goes to the patient's wallet (FL-58). Dearer: the slot is held for `pass.decision_minutes` and the patient decides (FL-57) | none with a free slot: choose reschedule or cancel (RT-26) |
| 3b | doctor | reschedule: pick a new time | DA-39 | new time proposed | none |
| 3c | doctor | cancel: confirm | DA-39 | full refund by rule | none |
| 4 | system | notify the patient at once | PA-37 | push + in-app + SMS log | none |
| 5 | system | create a care-call task | AD-18 | task in the support queue | none |
| 6 | operations | phone the patient, log outcome | AD-18 | task closed | no answer: retry |
| 7 | patient | accept new doctor / time, or pick another slot, or ask refund | PA-37 | booking updated or refund (FL-26) | none |

```mermaid
flowchart TD
  A["DA-39 emergency action + reason"] -->|pass| B["DA-40 pick doctor, see fee difference"]
  B -->|none| A
  B -->|cheaper| B1["FL-58 difference to wallet"]
  B -->|dearer| B2["FL-57 patient decides"]
  A -->|reschedule| C["new time"]
  A -->|cancel| D["refund"]
  B --> E["patient notified PA-37"]
  C --> E
  D --> E
  E --> F["care-call task AD-18"] --> G["staff phones patient"]
  E --> H{"patient choice"}
  H -->|accept| I["booking updated"]
  H -->|refund| R["FL-26"]
```

## FL-26 Refunds

- Actors: system; patient; finance staff
- Trigger: a refund rule fires (cancel within window, doctor no-show, doctor drop with "no" service answer, queue max wait, emergency cancel) or finance approves a manual one
- Preconditions: a sandbox payment exists
- FR: FR-PAY-03, FR-BKG-05, FR-BKG-12, FR-PAY-04, FR-PAY-08, FR-FND-12

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | rule from settings decides the amount, full or partial (whole taka, half-up) | AD-42 | refund record "pending"; a refund is its own ledger entry; the doctor's share comes back by a clawback line (a doctor balance may go negative and is netted from next earnings) | total refunded would pass the amount paid: refused (RT-02) |
| 2 | system | send to the original method (default) or wallet (if the patient chose) | AD-42 | gateway sandbox refund; ledger lines | gateway error: status "failed", retry job |
| 3 | patient | sees refund status | PA-82, PA-34 | push "refund started / done" | none |
| 4 | finance | manual refund: open, approve | AD-42 | same as step 2; audit row | none |
| 5 | finance | retry a failed refund | AD-42 | retried | still failing: reconciliation (FL-28) |
| 6 | system | repeated refunds on one account | AD-24 | fraud signal | none |

```mermaid
flowchart TD
  A["rule fires or manual"] --> B["amount by setting, whole taka"]
  B --> C{"method"}
  C -->|original| D["sandbox refund"]
  C -->|wallet| E["wallet credit"]
  D -->|fails| F["AD-42 retry"] --> D
  D --> G["ledger, push PA-82"]
  E --> G
  G --> H{"repeated?"}
  H -->|yes| I["AD-24 fraud queue"]
```

## FL-27 Doctor earnings, minimum withdrawal and payout batch

- Actors: doctor; finance staff; system
- Trigger: doctor wants money
- Preconditions: money model setting (platform collects, or pass-through)
- Rule (RT-10): ONE mechanism. Doctors request withdrawals; finance pays only approved requests, in payout batches. There is no run that pays every balance.
- FR: FR-PAY-02, FR-PAY-07, FR-PAY-08, FR-PAY-10, FR-DPT-05

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | each closed consult adds the doctor's share as PENDING; after the earnings hold days it becomes AVAILABLE | DA-41 | ledger lines (RT-44) | pass-through model: no platform payout lines; refund clawback may make the balance negative (withdraw disabled) |
| 2 | doctor | open earnings; see the available balance against the minimum withdrawal | DA-41 | none | none |
| 3 | doctor | request a withdrawal (amount up to available) | DA-42 | allowed only when available >= `payouts.min_withdrawal_taka` | below the minimum: refused with "৳N more needed"; amount above available: V |
| 4 | system | request reaches finance | AD-45 | `withdrawal.requested` on `private-finance` | none |
| 5 | finance | approve or reject with reason; available re-checked under a lock | AD-45 | doctor push | available fell below the request: V, reject or lower; rejected: balance back to available |
| 6 | finance | create a payout batch from approved requests (`/admin/payout-batches`) | AD-44 | available re-checked under a lock | a request no longer covered: back to "requested" with a note |
| 6b | finance (second person) | review and approve the batch with step-up | AD-44 | balances re-checked again | creator cannot approve own batch |
| 7 | finance | mark each item paid with a bank / MFS reference, or failed | AD-44 | paid items post the ledger entry; statement DOC-06; doctor push; DA-43 | failed item: request back to "approved" |

```mermaid
flowchart TD
  A["consult closed: pending share"] -->|hold days| B["available"]
  B --> C["DA-42 withdraw"]
  C -->|below minimum| C1["refused, amount needed"]
  C --> D["AD-45 approve, re-check"]
  D -->|reject| B
  D --> E["AD-44 batch of approved requests, re-check"]
  E -->|not covered| E1["back to requested"]
  E --> E2["second person approves"]
  E2 --> G["mark each item paid or failed"]
  G -->|failed| D2["back to approved"]
  G --> F["DOC-06 statement, push"]
```

## FL-28 Reconciliation

- Actors: finance staff; system
- Trigger: gateway settlement report arrives (sandbox file)
- Preconditions: payments in the period
- FR: FR-PAY-06, FR-PAY-08, FR-ADM-08

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | finance | import the gateway report | AD-43 | lines matched to payments by transaction id | file format wrong: V |
| 2 | system | list mismatches (missing, amount differs, double) | AD-43 | mismatch queue | none |
| 3 | finance | open a mismatch, resolve with a note (link, adjust ledger, refund) | AD-43 | audit row | needs refund: FL-26 |
| 4 | finance | export the period report | AD-55 | CSV / XLSX matches screen totals | none |

```mermaid
flowchart TD
  A["AD-43 import report"] -->|bad file| A
  A --> B["auto match"]
  B --> C["mismatch queue"]
  C --> D["resolve with note"]
  D -->|refund| R["FL-26"]
  B --> E["AD-55 export"]
```

## FL-29 Bionic link, perks, coupons, invite and reward tokens

- Actors: patient; invited friend; system (sample shop data)
- Trigger: patient opens Perks
- Preconditions: sample Bionic customer list loaded
- FR: FR-BNC-01, FR-BNC-02, FR-BNC-03, FR-BNC-04, FR-BNC-05, FR-BNC-06, FR-PAY-08, FR-PAY-12

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open Perks, tap link Bionic | PA-79, PA-80 | none | none |
| 2 | patient | type shop phone, get code, tick consent, link | PA-80 | link saved; tier and customer type shown; health data never sent to the shop | no shop customer: X; shop down: perks skipped |
| 3 | patient | book a consult; tier discount applies | PA-28 | discount line in whole taka | none |
| 4 | patient | type a coupon | PA-29 | coupon checked against its rules | invalid / expired / limit: V; abuse pattern: AD-24 |
| 5 | patient | spend tokens | PA-29 | whole-taka steps only (`tokens.per_taka`, default 120 = BDT 1); rounds down; "N tokens = ৳x, M kept"; token debit at payment, money book posts the taka value then (C-22) | not enough tokens for BDT 1: V |
| 6 | system | payment done: earn tokens by the first matching earn rule, else `tokens.default_earn_per_taka` (detail FL-59) | PA-79 | token book credit with expiry (no money posting) | none |
| 7 | patient | share invite code | PA-81 | none | none |
| 8 | friend | signs up with the code (FL-01), then makes a first paid purchase | PA-03, PA-30 | inviter credited `invite.reward_tokens` only after that first paid purchase; push | code invalid: sign-up continues without reward; same device as inviter: no reward (RT-16, RT-49) |

```mermaid
flowchart TD
  A["PA-80 link with consent"] -->|not found| A1["X"]
  A --> B["tier + customer type"]
  B --> C["PA-28 discount"]
  C --> D["PA-29 coupon / tokens"]
  D -->|invalid| D
  D --> E["pay"] --> F["tokens earned, ledger"]
  G["PA-81 invite code"] --> H["friend signs up"] --> H2["friend first paid purchase"] --> I["inviter credited"]
```

## FL-30 AI helper: triage normal, beyond normal, danger; send to duty doctor

- Actors: patient; system (AI); duty doctor
- Trigger: patient opens the AI helper
- Preconditions: AI switches per capability (defaults: info + doctor finder ON, report reader OFF)
- FR: FR-AIP-01, FR-AIP-02, FR-AIP-03, FR-AIP-04, FR-AIP-05, FR-AIP-06, FR-AIP-07, FR-DPT-07, BR-02, BR-10

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | type or speak a question | PA-75 | AI answers with the AI label | AI unavailable: X, offer doctor booking |
| 2 | system | sort the chat: normal / beyond normal / danger | PA-75 | tag stored with the chat | none |
| 3a | system | normal: general information answer | PA-75 | none | none |
| 3b | system | beyond normal: answer plus "talk to a doctor" card | PA-75 | none | none |
| 3c | system | danger: emergency screen FIRST | PA-25 | FL-07 | none |
| 4 | patient | asks for a doctor type | PA-75 | doctor finder returns doctors by open criteria only | none |
| 5 | patient | asks about own report values | PA-75 | switch ON: reads value with the report's range; OFF: polite refusal | none |
| 6 | patient | asks about a medicine, or to change a dose | PA-75, PA-60 | explainer ON in the test build (CR-06): explains only medicines on the person's own signed prescriptions, AI label + "for your doctor's prescription only"; reminders follow the doctor's timing; dose change always refused with a doctor link | medicine not on own prescription: refusal + doctor link; switch turned OFF by ML: polite refusal + doctor link (RT-23) |
| 7 | patient | tap send to duty doctor, confirm | PA-76 | fee 0: case "waiting" at once, sent with an AI summary; fee above 0: case "awaiting payment" | no duty doctor: book instead |
| 7b | patient | pay the case (`POST /doctor-chats/{id}/checkout`) | PA-76, PA-30 | paid: case "waiting", sent to the duty shift (`chat_case.added` on `presence-duty-shifts.{duty_shift_id}`) | payment fails: retry; checkout expires unpaid: case "expired" (PA-77) (RT-47) |
| 8 | duty doctor | open, reply in own name | DA-33 / DC-14 | reply shows name + BMDC no.; patient push | none |
| 9 | patient | read the reply, book if advised | PA-77 | none | none |

```mermaid
flowchart TD
  A["PA-75 question"] -->|AI down| A1["X, book doctor"]
  A --> B{"triage"}
  B -->|normal| C["info answer, AI label"]
  B -->|beyond| D["answer + doctor card"]
  B -->|danger| E["PA-25 emergency first"]
  C --> F["send to duty doctor PA-76"]
  D --> F
  F -->|none on duty| G["book FL-05"]
  F -->|fee above 0| P["awaiting payment: pay checkout"]
  P -->|unpaid| P2["expired"]
  P --> H
  F -->|fee 0| H["DA-33 reply in own name"] --> I["PA-77 reply"]
```

## FL-31 Data rights: export, correction, deletion

- Actors: patient; operations; system
- Trigger: patient opens My data rights
- Preconditions: signed in
- FR: FR-ACC-11, FR-FND-08, FR-FND-09, FR-FND-02, FR-ACC-18

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | request export | PA-97 | job queued; request id | one open export already: shows it |
| 2 | system | build the export (PDF summary + FHIR-shaped file) | DOC-04 | push "your data is ready"; link time-limited | build fails: retry job; ops alerted |
| 3 | patient | download | PA-97 | download logged | link expired: request again |
| 4 | patient | request a correction: pick item, say what is wrong | PA-97 | request in AD-23 | none |
| 5 | operations | apply or refuse with reason | AD-23 | patient push; audit row (before / after) | clinical item: routed to the doctor who wrote it (amend FL-13) |
| 6 | patient | request deletion, confirm with a code (or: withdraw only AI listening in PA-96, service continues, FL-60) | PA-97, PA-96 | request in AD-23 | wrong code: V (RT-42) |
| 7 | operations | run deletion: delete or anonymise profile and clinical data; finance and consent rows the law needs stay under a tombstone id (no name, phone, NID); audit points to the tombstone | AD-23 | deletion logged; patient told what is kept and why | legal hold: those items wait (RT-11) |

```mermaid
flowchart TD
  A["PA-97"] --> B["export"] --> C["DOC-04 built"] --> D["download"]
  A --> E["correction"] --> F["AD-23"]
  F -->|clinical| G["doctor amends FL-13"]
  F --> H["applied, audit"]
  A --> I["deletion + code"] --> J["AD-23 run within holds"] --> K["patient told"]
```

## FL-32 Recording replay (7 days), older request, admin quality review

- Actors: patient; operations / admin / medical lead; consult doctor; system
- Trigger: patient wants to rewatch a consult; or staff review quality
- Preconditions: full call recorded (audio + video by default)
- FR: FR-CALL-09, FR-ADM-05, FR-ADM-06, FR-FND-02, BR-07

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open my recordings, play (within 7 days) | PA-99, PA-100 | stream only; no download | day 8: refused, request link |
| 2 | patient | request an older recording with a reason | PA-99 | request in AD-21 "requested" | none |
| 3 | operations | approve or refuse with reason | AD-21 | patient push | refused: closed |
| 4 | operations | deliver a secure, time-limited stream link | AD-21 | status "delivered" then "closed" | link expires: request again |
| 5 | admin / operations | open a consult for quality review: pick the case link (complaint, incident, quality sample, other) and type a reason | AD-22 | reason saved; view logged; scope per spec/03 | no reason: V (RT-41) |
| 6 | admin / operations | watch, add a quality note | AD-22 | note stored | none |
| 7 | medical lead | score sampled consults | AD-28 | score stored | none |
| 8 | doctor | replay own consult | DA-52 / DC-27 | view logged | none |
| 9 | system | after 5 years (setting) | AD-58 | recording deleted; log row | none |

```mermaid
flowchart TD
  A["PA-99"] -->|within 7 days| B["PA-100 stream"]
  A -->|older| C["request with reason"] --> D["AD-21 approve"]
  D -->|refuse| X["closed"]
  D --> E["deliver link, close"]
  F["AD-22 quality review"] --> G{"reason typed?"}
  G -->|no| F
  G -->|yes| H["watch, note, logged"]
  I["retention end"] --> J["deleted, AD-58 log"]
```

## FL-33 Admin changes a business setting

- Actors: admin; system
- Trigger: a price, rule or switch must change
- Preconditions: admin role
- FR: FR-ADM-02, FR-FND-02, FR-PAY-02, BR-08

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | admin | open settings catalogue, search the setting | AD-32 | current value and history | none |
| 2 | admin | type the new value | AD-32 | checked (type, range) | invalid: V |
| 3 | admin | confirm: see old vs new, type reason | AD-33 | saved; audit row; takes effect | no reason: V |
| 4 | system | apply to new actions only (bookings in flight keep their price) | none | none | none |
| 5 | admin | open history, roll back by setting the old value | AD-32 | same as step 3 | none |

```mermaid
flowchart TD
  A["AD-32 find setting"] --> B["new value"]
  B -->|invalid| B
  B --> C["AD-33 confirm + reason"] --> D["saved, audit, effect on new actions"]
  D --> E["history, roll back"] --> C
```

## FL-34 Medicine rule data and danger-sign list: new version

- Actors: medical lead (Admin now); system; doctor
- Trigger: rule data must change
- Preconditions: medical lead role
- FR: FR-ADM-03, FR-RX-03, FR-RX-04, FR-BKG-11, FR-AIP-05, BR-04, BR-10

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | medical lead | open medicine rule data, edit a draft or import a file | AD-25 | draft version | import errors listed per line |
| 2 | medical lead | compare draft vs current | AD-25 | diff shown | none |
| 3 | medical lead | publish the new version | AD-25 | version number up; audit row; in sample mode a single person may publish and the version is flagged "single-person, sample mode" | real-patient mode needs a named clinician publisher (RT-14) |
| 4 | system | new prescriptions use the new version; signed ones keep theirs | DA-24 | rule badges updated | none |
| 5 | medical lead | edit the danger-sign list, publish | AD-26 | booking check and AI triage use the new list | none |

```mermaid
flowchart TD
  A["AD-25 draft or import"] -->|errors| A
  A --> B["compare"] --> C["publish version"] --> D["new prescriptions only"]
  E["AD-26 danger signs"] --> F["publish"] --> G["booking check + AI triage"]
```

## FL-35 Clinical incident log

- Actors: duty supervisor / doctor / operations; medical lead; system
- Trigger: a clinical safety event
- Preconditions: none
- FR: FR-ADM-10, FR-NTF-04

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | supervisor | report incident from the shift (or ops escalates a complaint) | DC-20, AD-19 | incident "reported" | none |
| 2 | medical lead | assign and investigate | AD-29 | status "investigating" | none |
| 3 | medical lead | add findings and actions | AD-29 | audit rows | none |
| 4 | medical lead | close | AD-29 | status "closed" | none |

```mermaid
flowchart TD
  A["DC-20 report"] --> C["AD-29 reported"]
  B["AD-19 escalate"] --> C
  C --> D["investigating"] --> E["findings, actions"] --> F["closed"]
```

## FL-36 Emergency access with a reason

- Actors: duty doctor or duty supervisor; admin; medical lead; patient; system
- Trigger: a duty doctor must see a record the patient has not shared
- Scope (RT-04): only a duty doctor or duty supervisor, only for a patient in their open case, their duty queue or a danger / critical alert; 30 minutes; admin alerted at once; patient told afterwards
- FR: FR-FND-14, FR-FND-02, FR-DPT-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | duty doctor | open the locked item, tap emergency access | DA-14 / DC-13 | button shown only inside the allowed scope; warning: logged, admin alerted, patient told | not in scope (other doctor, other patient): no button, 403 |
| 2 | duty doctor | type a reason, confirm | DA-15 | access for 30 minutes; log row; instant alert `emergency_access.opened` on `private-governance` | no reason: refused |
| 3 | system | 30 minutes pass | DA-14 | access ends | none |
| 4 | system | tell the patient in the access history | PA-18 | in-app notice with doctor name and reason | none |
| 5 | admin / medical lead | review the access the same day | AD-30 | marked reviewed or flagged | flagged: incident (FL-35) |

```mermaid
flowchart TD
  A["DA-14 locked item"] --> S{"duty doctor or supervisor, patient in case, queue or alert?"}
  S -->|no| X["no button, 403"]
  S -->|yes| B["DA-15 reason"]
  B -->|empty| X2["refused"]
  B --> C["30 min access, logged, admin alerted"]
  C --> D["patient told PA-18"]
  C --> E["AD-30 same-day review"]
  E -->|flag| F["FL-35"]
```

## FL-37 Health-worker assisted consult

- Actors: health worker; patient; doctor; system
- Trigger: a patient without skills (or without own phone) comes to a health worker
- Preconditions: health worker signed in to the admin web app (phone width) (G8, RT-08)
- Scope: the health worker sees a patient only inside an assist session, opened by a code the patient reads out, closed at consult close
- FR: FR-BKG-14, FR-BKG-11, FR-ACC-01, FR-ACC-03, FR-ACC-06, FR-ACC-07, FR-CALL-01, FR-ACC-04

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | health worker | type the patient's exact phone number | AD-64 | answer is only "found" + name initials | not found: step 2b |
| 2 | health worker | send a code to the patient's phone (`/hw/assist-sessions`); type the code the patient reads out (`/verify`) | AD-64 | the assist session row is created ONLY now, after the code is verified; the patient's devices get "health worker X is helping you" with an end button | wrong code: V, no session; patient not present: stop |
| 2b | health worker | register (`/hw/patients`): code to the patient's phone; patient reads it back and ticks the two sign-up consents shown in their language | AD-64 | account + consent rows; assist session opened as "registered here" | patient has no phone: register as a dependant of the phone owner's family, the owner gives the code (RT-43) |
| 3 | health worker | book: danger check, slot, form, payment; consult consent proved by a code to the patient's phone | AD-65 | consult marked "assisted by NAME" | danger sign: emergency info (FL-07); no code: spoken consent at call start (FL-09 step 5b) (RT-40) |
| 4 | health worker | join the call with the patient | AD-66 | call as FL-09; health worker listed as participant | call service down: slot held |
| 5 | doctor | sees "assisted" chip | DA-11 | none | none |
| 6 | system | consult closed | AD-66 | assist session ends; health worker loses access | none |
| 7 | patient | gets the prescription in the app or by SMS log link | PA-60 | none | none |

```mermaid
flowchart TD
  A["AD-64 exact phone lookup"] -->|found| B["code to patient, read out"]
  A -->|not found| C["register with patient code"]
  C -->|no own phone| C2["dependant of owner's family"]
  B --> D["assist session"]
  C --> D
  C2 --> D
  D --> E["AD-65 booking, consent by code"]
  E -->|danger| F["FL-07"]
  E --> G["AD-66 join call FL-09"] --> H["consult closed: session ends"]
```

## FL-38 Move an account to a new phone number

- Actors: patient; operations; system
- Trigger: patient changes SIM
- Preconditions: signed in on the old phone or a known device
- FR: FR-ACC-14, FR-FND-02, FR-FND-05

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open change phone number, type the new number | PA-98 | none | number already used: V |
| 2 | patient | type the code sent to the OLD number | PA-98 | old verified | old SIM lost: step 5 |
| 3 | patient | type the code sent to the NEW number | PA-98 | number changed; all devices notified; audit row | wrong code: V |
| 4 | system | done | PA-93 | confirmation push | none |
| 5 | patient | tap "I lost my old number" | PA-98 | support check task in AD-09 | none |
| 6 | operations | support check per spec/03 section 6.4 (evidence window `accounts.phone_move_evidence_days`), approve or refuse | AD-09 | approve: step 3 with new number only; audit row | refused: patient told why |

```mermaid
flowchart TD
  A["PA-98 new number"] --> B{"old SIM?"}
  B -->|yes| C["code on old"] --> D["code on new"] --> E["changed, audit"]
  B -->|lost| F["support check AD-09"]
  F -->|approve| D
  F -->|refuse| G["told why"]
```

## FL-39 Website booking and call in a browser

- Actors: patient; doctor; system
- Trigger: patient visits the website
- Preconditions: browser in the supported list
- FR: FR-WEB-01, FR-WEB-04, FR-BKG-01, FR-BKG-02, FR-BKG-11, FR-ACC-01, FR-ACC-06, FR-PAY-01, FR-CALL-01, FR-RX-07

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open the home page, tap book | WB-01 | none | none |
| 2 | patient | browse doctors, open a profile | WB-04, WB-05 | none | none |
| 3 | patient | sign in or sign up with phone and code; two ticks | WB-14, WB-15, WB-16 | session | rate limit; wrong code |
| 4 | patient | danger check | WB-18 | none | sign ticked: WB-11 emergency |
| 5 | patient | slot, form, consent, pay | WB-19 | booking confirmed | slot taken; payment failed |
| 6 | patient | payment result | WB-20 | receipt | failed: retry |
| 7 | patient | at time: browser pre-call check | WB-23 | browser camera / mic permission | blocked: per-browser help |
| 8 | both | call in the browser | WB-24, DC-06 | as FL-09 / FL-10 | weak network: audio |
| 9 | patient | open the prescription, download PDF | WB-26 | DOC-01 | none |

```mermaid
flowchart TD
  A["WB-01"] --> B["WB-04 / WB-05"] --> C["WB-14 sign in, WB-15 ticks"]
  C --> D["WB-18 danger"]
  D -->|sign| E["WB-11 emergency"]
  D --> F["WB-19 slot, form, pay"] --> G["WB-20 result"]
  G --> H["WB-23 pre-call"]
  H -->|blocked| H1["browser help"]
  H --> I["WB-24 call"] --> J["WB-26 prescription"]
```

## FL-40 Caregiver link and acting for

- Actors: patient; caregiver; system
- Trigger: an older patient wants a son or daughter to manage care
- Preconditions: both registered
- FR: FR-ACC-03, FR-ACC-04, FR-ACC-10, FR-FND-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open caregiver link, invite by phone | PA-90 | invite sent | not registered: SMS log invite to sign up |
| 2 | patient | choose what the caregiver may see and do | PA-90 | sharing saved | none |
| 3 | caregiver | accept | PA-89 | link active | declines: closed |
| 4 | caregiver | pick the patient in the person picker | PA-17 | acting-for bar on every screen | none |
| 5 | caregiver | book, open vault items allowed | PA-21, PA-53 | each action logged "acting for" | not allowed item: hidden |
| 6 | patient | change sharing or remove the link | PA-90, PA-91 | effect at once | none |

```mermaid
flowchart TD
  A["PA-90 invite + sharing"] --> B["caregiver accepts"]
  B --> C["PA-17 acting-for bar"] --> D["actions logged acting for"]
  A --> E["change / remove link"] --> F["effect at once"]
```

## FL-41 Child reaches the own-account age

- Actors: family adult; young person; system
- Trigger: the dependant turns 16 (setting; test clock in tests)
- Preconditions: dependant profile with birth date
- FR: FR-ACC-05, FR-ACC-16, BR-06

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | birthday reached | PA-18 | push to family adults "NAME can have an own account" | none |
| 2 | family adult | open the move screen, type the young person's phone | PA-92 | code sent to that phone | number already has an account: after the code, the dependant profile is merged into that account (RT-43) |
| 3 | young person | sign in with the code, give own consent ticks | PA-04, PA-05 | own account; records moved; family sharing per the young person's choice | none |
| 4 | family adult | keep as is for now | PA-92 | reminder later | none |
| 5 | system | before the age: a child booking without an adult | PA-26 | refused | none |

```mermaid
flowchart TD
  A["turns 16"] --> B["PA-92 move offer"]
  B -->|later| C["reminder"]
  B --> D["code to own phone"] --> E["PA-05 own consent"] --> F["own account, records moved"]
```

## FL-42 Referral and second opinion

- Actors: doctor; patient; second doctor; system
- Trigger: the doctor wants another doctor's view
- Preconditions: consult closed or in post-call
- FR: FR-BKG-09, FR-VLT-04

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | doctor | create referral: speciality or doctor, reason | DA-31 / DC-28 | referral pending patient consent | none |
| 2 | patient | read the reason, consent to share and book | PA-38 | booking request for the second doctor; share created | declines: closed |
| 3 | patient | pick a slot and pay | PA-26, PA-28 | consult booked | none |
| 4 | second doctor | sees it in the referrals tab | DA-11 | none | none |

```mermaid
flowchart TD
  A["DA-31 referral"] --> B["PA-38 consent"]
  B -->|decline| X["closed"]
  B --> C["slot + pay"] --> D["DA-11 referrals tab"]
```

## FL-43 Re-consent after a consent text change

- Actors: admin; patient; system
- Trigger: admin publishes a new consent text version
- Preconditions: consent texts are data
- FR: FR-ACC-08, FR-ACC-06, FR-ACC-15

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | admin | edit the consent text, publish a new version | AD-36 | version up; audit row | none |
| 2 | system | at next login or app open | PA-07 | dialog shows what changed | none |
| 3 | patient | accept | PA-07 | new consent row with version | none |
| 4 | patient | decline the required text | PA-07 | signed out with an explanation; data rights offered | declining optional text: continue without it; a patient who only objects to AI listening can withdraw that purpose alone later (PA-96, RT-42) |

```mermaid
flowchart TD
  A["AD-36 publish version"] --> B["PA-07 at next open"]
  B -->|accept| C["new consent row"]
  B -->|decline required| D["signed out, rights offered"]
  B -->|decline optional| E["continue"]
```

## FL-44 Critical value alert

- Actors: system; duty doctor; operations; patient
- Trigger: an uploaded or lab-delivered value is in a danger range
- Preconditions: critical ranges published (AD-27)
- FR: FR-VLT-09, FR-SVC-02, FR-NTF-07, FR-CALL-05, FR-ACC-07

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | read the value and compare with ranges | none | alert created | value unreadable: no alert, shown as a normal report |
| 2 | system | alert the active duty shift | DA-35 / DC-16 | `alert.critical_value` on `presence-duty-shifts.{duty_shift_id}`; push to on-duty doctors | no active shift: step 6 at once |
| 3 | duty doctor | open, tap call patient in the app (`/duty/critical-alerts/{id}/call`) | DA-35 | free follow-up booking and consult (fee 0) assigned to the caller; patient rings (PA-42) | none |
| 4 | patient | answer; tick the per-consult consent on the ring screen; join | PA-42, PA-41 | consent row; call as FL-09 (audio) | joins through a caregiver or cannot tick: spoken consent (FL-09 steps 5b to 5d); no answer: SMS fallback |
| 5 | duty doctor | record the outcome (`/duty/critical-alerts/{id}/outcome`): called in app, phoned outside the platform, not reached, advised emergency, booked a doctor | DA-35 | final outcome closes the alert | not reached: alert stays open, step 6 |
| 6 | system | no acknowledgement within the set minutes, no shift, or not reached | PA-25, AD-18 | `critical_alert.escalated` on `private-ops` and `private-governance`; patient sees the emergency text for that value (helplines, hospitals) (RT-35) | none |

```mermaid
flowchart TD
  A["value uploaded"] --> B{"in danger range?"}
  B -->|no| C["normal report"]
  B -->|yes| D["DA-35 alert duty shift"]
  D -->|no shift or no ack in time| E["escalated: ops + governance, patient emergency text"]
  D --> F["call in app: free follow-up consult"]
  F --> G["patient ticks consent on ring screen, call"]
  G --> H["record outcome"]
  H -->|not reached| E
  H -->|final| I["alert closed"]
```

## FL-45 Other services: nursing, packages and plans, clinic follow-up, insurance claim

- Actors: patient; partner user; finance; system
- Trigger: patient opens the services hub
- Preconditions: service switches on (Could items behind switches)
- FR: FR-SVC-04, FR-SVC-05, FR-SVC-06, FR-SVC-07, FR-SVC-08, FR-BKG-10, FR-PAY-05

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open services hub | PA-78 | tiles by switch | switch off: tile hidden |
| 2 | patient | book home nursing: service, date, address, pay | PA-66 | order to partner (AD-62) | no partner: E |
| 3 | patient | buy a package or a family plan | PA-68 | sandbox payment; invoice DOC-03; plan members get benefits | payment fails: retry |
| 4 | patient | pick a clinic, request an in-person follow-up | PA-67 | request to the clinic partner (AD-62) | clinic declines: patient told |
| 5 | patient | submit a cashback / insurance claim with bills | PA-69 | claim to sample insurer; AD-51 | missing bill: V |
| 6 | partner | update status | AD-63 | patient push; PA-70 | none |

```mermaid
flowchart TD
  A["PA-78 hub"] --> B["PA-66 nursing"] --> P["AD-62 partner"]
  A --> C["PA-68 package / plan"] --> D["pay, DOC-03"]
  A --> E["PA-67 clinic follow-up"] --> P
  A --> F["PA-69 claim"] --> G["AD-51"]
  P --> H["AD-63 status"] --> I["PA-70"]
```

## FL-46 Sample data seed, reset and role test logins

- Actors: Claude / developer on the server; tester; admin (read only); system
- Trigger: start of testing or after a demo
- Preconditions: `APP_ENV` local or testing AND the sample-mode flag on; the commands refuse otherwise (RT-07)
- FR: FR-FND-11, FR-FND-15, FR-ACC-01

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | developer | run `sample:seed` on the server | none (command) | full test data set; one login per role (15) written to the seed file, never shown on screen | not in sample mode: refused |
| 2 | admin | open the sample data status page | AD-60 | read only: mode, last seed time, seed-file location, the two commands | not in sample mode: page says so |
| 3 | tester | sign in with a role login | AD-01 / PA-03 / DA-02 | sees only own menus; codes in the message log | none |
| 4 | tester | read OTP codes in the message log | AD-61 | none | none |
| 5 | developer | run `sample:reset` on the server | none (command) | data wiped and reseeded | not in sample mode: refused |

```mermaid
flowchart TD
  A["sample:seed command"] -->|not sample mode| X["refused"]
  A --> B["15 role logins in seed file"]
  B --> C["AD-60 read-only status"]
  B --> D["sign in per role"] --> E["AD-61 codes"]
  F["sample:reset command"] -->|not sample mode| X
  F --> A
```

## FL-47 Website content and brand change

- Actors: content editor; admin; system
- Trigger: page text, blog post or brand must change
- Preconditions: content editor role (no health data)
- FR: FR-ADM-07, FR-ADM-09, FR-WEB-01, FR-WEB-02, FR-WEB-03, FR-NTF-03

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | content editor | edit a page, preview, publish | AD-39 | page live on WB-01 to WB-12 | V on empty title |
| 2 | content editor | write a blog post, schedule | AD-40 | post on WB-07 at the time | none |
| 3 | content editor | mark a legal page draft | AD-39 | Draft mark on WB-09 | none |
| 4 | admin | edit a message template | AD-37 | next message uses it | none |
| 5 | admin | change product name, Bangla name, logo or colour tokens | AD-38 | apps, PDFs, site show the new brand; audit row; detail FL-61 (CR-12) | contrast too low: V |

```mermaid
flowchart TD
  A["AD-39 page"] --> B["WB pages"]
  C["AD-40 blog"] --> D["WB-07"]
  E["AD-37 template"] --> F["next message"]
  G["AD-38 brand"] --> H["apps, PDF DOC-01, site"]
```

## FL-48 Retention auto-delete, backups and monitoring (system)

- Actors: system; admin
- Trigger: scheduled jobs
- Preconditions: retention settings per data type
- FR: FR-FND-06, FR-FND-07, FR-FND-09, FR-FND-10

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | system | nightly: delete records past retention | AD-58 | deletion log rows | legal hold: skip, logged |
| 2 | system | backup database and files on schedule | AD-59 | last backup time | failure: alert admin |
| 3 | system | restore test into a scratch database | AD-59 | row counts match | mismatch: alert |
| 4 | system | health checks of web, API, call server, AI | AD-59 | status | a service down: alert within 5 minutes |
| 5 | admin | acknowledge alert | AD-59 | none | none |

```mermaid
flowchart TD
  A["nightly jobs"] --> B["retention delete, AD-58"]
  A --> C["backup"] --> D["restore test"]
  D -->|mismatch| X["alert"]
  E["health checks"] -->|down| X
  X --> F["AD-59 acknowledge"]
```

## FL-49 Roles, staff and partner setup

- Actors: admin; system
- Trigger: a new staff member or partner joins
- Preconditions: admin role
- FR: FR-FND-01, FR-SVC-09, FR-FND-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | admin | open roles, adjust a permission set | AD-07 | saved; audit row | none |
| 2 | admin | invite a staff user, assign role | AD-08 | invite email log | none |
| 3 | admin | add a partner (lab, pharmacy, nursing, clinic, insurer) and its users | AD-48 | partner users see only own orders | none |
| 4 | system | any call without permission | none | 403 on API and UI | none |

```mermaid
flowchart TD
  A["AD-07 roles"] --> B["AD-08 staff invite"]
  C["AD-48 partner + users"] --> D["own orders only"]
  E["call without permission"] --> F["403"]
```

## FL-50 AI switches and vendor change

- Actors: admin; system
- Trigger: turn an AI capability on or off, or change vendor
- Preconditions: admin role
- FR: FR-AIP-07, FR-AID-08, FR-CALL-12, FR-AID-03, FR-AIP-03

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | admin | open AI settings, toggle a capability, confirm with reason | AD-31, AD-33 | audit row; effect on the next request | none |
| 2 | admin | pick a vendor (fake, test vendor, self-hosted), test | AD-31 | test call result | vendor down: P, keep old vendor |
| 3 | admin | turn the in-call indicator switch on | AD-31 | PA-43 shows the indicator | none |
| 4 | system | AI unavailable at any time | DA-22, PA-75 | drafts marked "AI unavailable"; doctor works by hand | none |

```mermaid
flowchart TD
  A["AD-31 toggle + reason"] --> B["effect on next request"]
  C["vendor pick + test"] -->|down| D["keep old vendor"]
  C --> E["switched"]
  F["indicator switch"] --> G["PA-43 indicator"]
```

## FL-51 Patient app settings change (language, large text, low data, notifications, app lock)

- Actors: patient; system
- Trigger: patient opens Settings
- Preconditions: signed in
- FR: FR-ACC-09, FR-WEB-06, FR-WEB-07, FR-ACC-12, FR-NTF-01, BR-12

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open Me, then Settings | PA-84, PA-93 | current values | none |
| 2 | patient | switch language Bangla / English | PA-93 | every screen redrawn from translation files; saved to the account | none |
| 3 | patient | turn on large text | PA-93 | text scale up to 130%, layouts hold | none |
| 4 | patient | turn on low-data mode | PA-93 | smaller images, photos hidden on home, audio-first calls suggested | none |
| 5 | patient | turn notification types on / off | PA-93 | saved; OS permission checked | OS permission off: PA-12 / PA-14 help |
| 6 | patient | change PIN or biometric | PA-93, PA-09 | asks the current PIN first | wrong PIN: V |

```mermaid
flowchart TD
  A["PA-93 settings"] --> B["language"]
  A --> C["large text"]
  A --> D["low-data mode"]
  A --> E["notifications"]
  E -->|OS off| E1["PA-14 help"]
  A --> F["PIN / biometric"]
  F -->|wrong PIN| F
```

## FL-52 Vault extras: read a printed prescription, value trends, wellness log

- Actors: patient; system (AI)
- Trigger: patient wants more from the vault (Could items, each behind a switch)
- Preconditions: OCR switch on for step 1 to 3
- FR: FR-VLT-06, FR-VLT-07, FR-VLT-08, FR-AIP-07

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | take a photo of a printed prescription | PA-74 | AI reads medicines (AI label) | AI unavailable: save as image only |
| 2 | patient | check and fix each read line | PA-74 | none | none |
| 3 | patient | save | PA-74 | vault item with medicine lines | none |
| 4 | patient | open a report value, see trend | PA-57, PA-72 | chart with the report's own normal range | one value only: E |
| 5 | patient | add weight, BP or sugar | PA-73 | entry saved; chart updated | out of range input: V |

```mermaid
flowchart TD
  A["PA-74 photo"] -->|AI down| A1["image only"]
  A --> B["fix lines, save"]
  C["PA-57 value"] --> D["PA-72 trend"]
  E["PA-73 wellness entry"] --> F["chart"]
```

## FL-53 Dashboards, reports and exports (admin, approver)

- Actors: admin; approver (read only); finance; system
- Trigger: daily check or management review
- Preconditions: role signed in
- FR: FR-ADM-01, FR-ADM-08, FR-FND-01, FR-NTF-04

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | admin | open dashboard, pick period | AD-04 | consults, revenue (whole taka), queue health, complaints | no data: E |
| 2 | approver | open approver dashboard | AD-05 | same figures, no edit controls | tries an edit URL: 403 |
| 3 | finance / approver | open a report, filter, export CSV / XLSX | AD-55 | file totals match screen totals | export fails: X, retry |
| 4 | admin | open a dashboard tile (for example open complaints) | AD-04, AD-19 | the matching list, filtered | none |

```mermaid
flowchart TD
  A["AD-04 dashboard"] --> C["AD-55 report"]
  B["AD-05 approver read only"] --> C
  B -->|edit attempt| X["403"]
  C --> D["export CSV / XLSX"]
```

## FL-54 Doctor app lock (CR-03)

- Actors: doctor; system
- Trigger: doctor signs in for the first time on a phone, or the app returns from background
- Preconditions: doctor approved
- FR: FR-ACC-12, FR-ACC-13, FR-FND-04

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | doctor | first sign-in: phone code, then TOTP or PIN | DA-02, DA-03 | session | wrong code: V; locked: admin reset |
| 2 | doctor | set the app-lock PIN, biometric optional | DA-54 | lock on | PINs differ: V |
| 3 | doctor | Android: background and autostart steps | DA-55 | marked done | skip: reminder |
| 4 | doctor | app returns from background: unlock | DA-53 | unlocked | wrong PIN: tries left; locked: phone code, then DA-54 reset |

```mermaid
flowchart TD
  A["DA-02 / DA-03 sign in"] --> B["DA-54 set PIN"] --> C["DA-55 background setup"]
  D["back from background"] --> E["DA-53 unlock"]
  E -->|locked| F["phone code, DA-54 reset"] --> E
```

## FL-55 Doctor publishes a health video and admin approves it

- Actors: doctor; admin or medical lead; system
- Trigger: a doctor wants to share a general health video
- Preconditions: doctor approved; `videos.enabled` on
- FR: FR-EDU-02, FR-EDU-03, FR-EDU-04, FR-EDU-06, FR-NTF-01

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | doctor | open My videos, tap upload | DA-58 / DC-33 | none | none |
| 2 | doctor | pick the file, fill title, topic, language, cover | DA-59 / DC-34 | resumable upload; `POST /doctor/me/videos` | too large (`videos.max_upload_mb`): V; upload breaks: resume |
| 3 | system | probe and transcode | DA-58 | TranscodeHealthVideoJob makes the standard and low-data versions; status "processing" | longer than `videos.max_minutes`: refused with reason; job fails: retry, then "failed" |
| 4 | doctor | preview the publisher line and the disclaimer, submit | DA-59 | status "in review"; `video.submitted` to the review queue | `videos.doctor_needs_approval` off: published at once |
| 5 | admin / ML | open the queue, watch, check the doctor card | AD-69 | none | the uploader can never review own video |
| 6a | admin / ML | approve | AD-69 | published; doctor push `video_reviewed`; audit row | none |
| 6b | admin / ML | reject with a note | AD-69 | doctor sees the note on DA-58 | edit and resubmit: back to step 4 |
| 7 | doctor | later: edit a published video | DA-59 | back to review; the old version stays live until approved | none |
| 8 | doctor | withdraw with a reason | DA-58 | hidden for patients at once | none |

ASSUMPTION: doctor videos need admin approval while `videos.doctor_needs_approval` is on (default); admin's own company uploads (AD-68) publish as soon as both versions are ready.

```mermaid
flowchart TD
  A["DA-58 My videos"] --> B["DA-59 upload + details"]
  B -->|too large / too long| B1["V, refused"]
  B --> C["transcode: standard + low data"] --> D["submit"]
  D -->|approval off| G["published"]
  D --> E["AD-69 review"]
  E -->|approve| G
  E -->|reject + note| F["DA-58 note"] --> B
  G --> H["withdraw: hidden"]
```

## FL-56 Patient watches a health video and reports one

- Actors: patient; admin or medical lead; system
- Trigger: patient opens Health videos
- Preconditions: signed in (ASSUMPTION: videos are for signed-in patients only); at least one published video
- FR: FR-EDU-01, FR-EDU-04, FR-EDU-05, FR-EDU-06, FR-WEB-06

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open Health videos from Home or the services hub | PA-105 / WB-30 | topics, featured, new | area off: hidden; none yet: E |
| 2 | patient | pick a topic, then a video | PA-106, PA-107 / WB-31 | publisher card (name + BMDC no., or the company) and "General information, not personal medical advice" | video unpublished meanwhile: "No longer available" |
| 3 | patient | play | PA-107 | signed HLS link; low-data version first when low-data mode is on; play event stored | weak network: switch to low data |
| 4 | patient | tap book this doctor | PA-23 | doctor profile; booking FL-05 | company video: no button |
| 5 | patient | report the video with a reason | PA-108 | report stored; `video_report.created` to admin | already reported: X |
| 6 | admin / ML | open the report | AD-70 | none | none |
| 7a | admin / ML | dismiss with a note | AD-70 | report closed | none |
| 7b | admin / ML | unpublish with a reason | AD-70, AD-67 | hidden for patients at once; publisher told | none |

```mermaid
flowchart TD
  A["PA-105 Health videos"] --> B["PA-106 topic"] --> C["PA-107 player + disclaimer"]
  C -->|weak network| C1["low-data version"]
  C --> D["book this doctor: FL-05"]
  C --> E["PA-108 report"] --> F["AD-70 reports"]
  F -->|dismiss| G["closed"]
  F -->|unpublish| H["hidden at once"]
```

## FL-57 Pass to a dearer doctor: wallet, pay now or due

- Actors: doctor; patient; finance; system
- Trigger: FL-25 step 3a, the new doctor's fee is higher
- Preconditions: booked consult paid; new doctor has a free slot at the same time
- FR: FR-PAY-11, FR-DPT-09, FR-PAY-04, FR-PAY-03, FR-NTF-01

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | doctor | pass to a dearer doctor, confirm | DA-40 / DC-21 | the new slot is held; offer saved with `decision_due_at` = now + `pass.decision_minutes`; DA-40 shows "waiting for the patient" | none |
| 2 | system | tell the patient | PA-37, PA-109 / WB-32 | push `pass_offer` + in-app + SMS log; `booking.pass_offer` event | none |
| 3 | patient | open the offer | PA-109 | new doctor (name, BMDC no.), old fee, new fee, difference, wallet balance, time left | none |
| 4a | patient | accept; wallet covers all | PA-109 | wallet debited; consult moves; posting row 18a | none |
| 4b | patient | accept; pay the rest now | PA-109, PA-30 | wallet first, then gateway (`fee_difference` checkout); consult moves on payment; row 18a | payment fails: retry inside the time left |
| 4c | patient | accept; keep the rest as a due | PA-109 | consult moves; `patient_dues` row; row 18b; due shown on PA-82 | due not allowed (`dues.allowed` off) or above `dues.max_open_taka`: V, pay now only |
| 4d | patient | decline | PA-109 | slot released; back to the original doctor's choices (reschedule or cancel with full refund) on PA-37 | none |
| 5 | system | time runs out with no answer | PA-37 | PassOfferLapseJob: offer "lapsed"; same path as decline; patient told | none |
| 6 | patient | next booking with an open due | PA-28 | due added as its own line, never discounted; booking cannot confirm until paid (row 18c) | none |
| 7 | finance | waive a due with a reason | AD-75 | row 18d; patient told; audit | above the threshold: second person |

ASSUMPTION: nothing is final until the patient agrees on screen; declining or lapsing falls back to the original doctor's cancel / reschedule path; an open due is added to the next booking.

```mermaid
flowchart TD
  A["DA-40 pass to dearer doctor"] --> B["PA-109 offer + countdown"]
  B -->|accept, wallet covers| C["consult moves, row 18a"]
  B -->|accept, pay now| D["wallet then gateway"] --> C
  B -->|accept, due| E["due row, 18b"] --> C
  B -->|decline| F["PA-37 reschedule or cancel"]
  B -->|time out| F
  E --> G["next booking PA-28: due line"] --> H["paid, 18c"]
  E --> I["AD-75 waive, 18d"]
```

## FL-58 Pass to a cheaper doctor: difference to the wallet

- Actors: doctor; patient; system
- Trigger: FL-25 step 3a, the new doctor's fee is lower
- Preconditions: booked consult paid
- FR: FR-PAY-11, FR-DPT-09, FR-PAY-03, FR-NTF-01

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | doctor | pass to a cheaper doctor, confirm | DA-40 / DC-21 | consult moves to the new doctor at once | none |
| 2 | system | credit the difference to the wallet | PA-82 | posting row 18e; wallet credit labelled "fee difference"; credit never above the money actually paid (ASSUMPTION) | none |
| 3 | system | tell the patient | PA-37 | push + in-app: new doctor and "৳x added to your wallet" | none |
| 4 | patient | accept, or pick another slot, or ask a refund | PA-37 | booking kept or changed; refund of the rest by FL-26 | none |

```mermaid
flowchart TD
  A["DA-40 pass to cheaper doctor"] --> B["consult moves"] --> C["difference to wallet, row 18e"] --> D["PA-37 told"]
  D -->|refund| E["FL-26"]
```

## FL-59 Tokens earned and redeemed, with a loyalty discount tier

- Actors: patient; admin; finance; system
- Trigger: a paid purchase, or a booking that spends tokens
- Preconditions: `loyalty.enabled` on; earn rules or the default earn set
- FR: FR-PAY-12, FR-BNC-06, FR-PAY-08, FR-PAY-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | admin | set the token value, default earn and earn rules | AD-72 | new value shown with the old and new value of open tokens; audit; STEP | rule overlaps at the same priority: V |
| 2 | admin | set loyalty tiers | AD-73 | tiers saved; LoyaltyRecomputeJob runs | none |
| 3 | system | payment done | PA-79 | TokenEarnJob picks the first matching rule, else the default; token lot with expiry in the token book only | none |
| 4 | system | recompute the patient's tier over `loyalty.window_days` | PA-79 | tier and progress shown | none |
| 5 | patient | book; the price screen shows the better of the perk tier and the loyalty tier | PA-28 | discount line in whole taka (`loyalty.stack_with_perk` false = better one only, ASSUMPTION) | none |
| 6 | patient | spend tokens | PA-29 | rounds down to whole taka; "N tokens = ৳x, M kept"; capped by the max share of a bill | below BDT 1 worth: V |
| 7 | system | expiry | PA-79 | expired tokens leave the balance (token book only) | none |
| 8 | finance | read the token figures | AD-72 | issued, redeemed, expired, open tokens and their taka value (floor) | none |

```mermaid
flowchart TD
  A["AD-72 token value + rules"] --> C["payment"]
  B["AD-73 loyalty tiers"] --> D["tier recompute"]
  C --> E["tokens earned, token book"]
  C --> D
  D --> F["PA-28 better discount"]
  E --> G["PA-29 spend, round down"]
  E --> H["expiry"]
```

## FL-60 Withdraw AI listening alone

- Actors: patient (or guardian for a dependant); doctor; system
- Trigger: the patient no longer wants AI listening, but wants the service
- Preconditions: signed in; tick 1 given at sign-up (D1 unchanged)
- FR: FR-ACC-18, FR-ACC-15, FR-AIP-07, FR-AID-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | patient | open Consents, tap withdraw AI listening for this person | PA-96 | explains: calls, recordings and doctors stay; AI drafts stop | none |
| 2 | patient | confirm | PA-96 | `PUT /profiles/{id}/ai-listening` enabled false; consent row; audit | none |
| 3 | system | next consult | DA-13, DA-16 / DC-06 | no listener, no transcript, no drafts; doctor sees "AI off for this patient" and works manually | a consult already live: AI stops at once |
| 4 | patient | later: turn AI listening back on | PA-96 | new consent row; works from the next consult | none |
| 5 | patient | or withdraw everything | PA-97 | account close request (FL-31) | none |

```mermaid
flowchart TD
  A["PA-96 consents"] --> B["withdraw AI listening"] --> C["consent row, audit"]
  C --> D["DA-16 AI off badge, manual notes"]
  C --> E["turn back on later"]
  A --> F["withdraw all: FL-31"]
```

## FL-61 Admin changes the brand and the apps follow

- Actors: admin; patient and doctor apps; system
- Trigger: the product name, Bangla name, logo or colours must change
- Preconditions: admin with step-up
- FR: FR-ADM-09, FR-ADM-07, FR-WEB-01, FR-WEB-06

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | admin | open Brand | AD-38 | current name, Bangla name, logo, colour tokens, version history | none |
| 2 | admin | edit colour tokens, names or logo; see the live preview | AD-38 | `POST /admin/brand/preview`: app, web and PDF header rendered; contrast result | contrast below AA: V, cannot save |
| 3 | admin | save with a reason | AD-38 | `brand_version` + 1; audit row | none |
| 4 | system | apps start or resume | all PA, DA | `/meta/app-config` returns the new version; BrandTheme re-themes | offline: last brand kept |
| 5 | system | website and new PDFs | WB, DOC-01 | new brand; signed PDFs keep the brand they were signed with | none |
| 6 | system | Bangla name empty | PA, WB | Bangla screens show "BioHealth" (falls back to the English name) | none |

```mermaid
flowchart TD
  A["AD-38 brand"] --> B["preview + contrast"]
  B -->|too low| B1["V"]
  B --> C["save: brand_version + 1"]
  C --> D["apps re-theme on start / resume"]
  C --> E["website + new PDFs"]
```

## FL-62 Admin sets a recording mode rule

- Actors: admin or medical lead; system
- Trigger: a speciality or consult type should record differently
- Preconditions: `recordings.default_mode` = audio_video
- FR: FR-CALL-09, FR-ADM-02

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | admin / ML | open Recording mode rules | AD-74 | default and rule rows | none |
| 2 | admin / ML | add a rule: speciality, consult type or both; mode (audio + video, audio only, off); reason | AD-74 | rule saved; audit; shows how many upcoming consults it affects | same pair exists: 409 |
| 3 | system | a consult is created | DA-16 | mode found: speciality + type, then speciality, then type, then default; copied to the consult with its source | audio consult: audio only always |
| 4 | admin / ML | change or remove a rule | AD-74 | applies to consults created after the change | none |

```mermaid
flowchart TD
  A["AD-74 rules"] --> B["add: speciality / type, mode, reason"]
  B -->|duplicate| B1["409"]
  B --> C["new consult: lookup order"] --> D["mode copied to consult"]
```

## FL-63 Doctor sets medicine timing; patient sees pictograms and reminders

- Actors: doctor; patient; system
- Trigger: doctor adds a medicine to a prescription
- Preconditions: consult in the post-call step (FL-12)
- FR: FR-RX-14, FR-RX-01, FR-RX-10, FR-RX-07

| step | actor | action | screen | system result / notification | error or branch |
|---|---|---|---|---|---|
| 1 | doctor | pick the medicine | DA-24 / DC-09 | rule badge; favourite timing filled in when saved before | refused drug: P |
| 2 | doctor | set dose marks morning-noon-night (for example 1-0-1, half steps) and the timing kind: before food with minutes, after food, with food, or bedtime ("Rx timing" picker) | DA-24, DA-23 / DC-09, DC-08 | pictogram preview under the line; `dose` text written from the marks | minutes with with-food or bedtime: V; only one or two dose marks: V |
| 3 | doctor | preview and sign | DA-26, DA-27 | DOC-01 shows black and white pictograms | none |
| 4 | patient | open the prescription | PA-60 | pictograms under each medicine | none |
| 5 | system | make reminders | PA-63 | one reminder per dose time with a mark above 0; bedtime at 22:00, movable (ASSUMPTION) | none |

```mermaid
flowchart TD
  A["DA-24 pick medicine"] --> B["Rx timing: dose marks + kind + minutes"]
  B -->|invalid| B1["V"]
  B --> C["DA-26 preview pictograms"] --> D["sign, DOC-01"]
  D --> E["PA-60 pictograms"]
  D --> F["PA-63 reminders"]
```

## Flow to FR table

Built by script from each flow's FR line.

| flow | name | FR / BR ids |
|---|---|---|
| FL-01 | Patient sign-up and consent | FR-ACC-01, FR-ACC-02, FR-ACC-06, FR-ACC-09, FR-ACC-12, FR-ACC-15, FR-ACC-17, FR-FND-04, FR-FND-05, FR-NTF-01, FR-WEB-05, FR-WEB-07 |
| FL-02 | Sign in on a new device (second step) | FR-ACC-01, FR-ACC-13, FR-FND-04, FR-FND-05, FR-ACC-08 |
| FL-03 | Family group: add adult, add dependant, switch account on one phone | FR-ACC-03, FR-ACC-05, FR-ACC-16, FR-ACC-10, FR-ACC-12, FR-FND-12 |
| FL-04 | Two-step login off and on | FR-FND-04, FR-FND-02, FR-ADM-02 |
| FL-05 | Find a doctor, book a scheduled consult, pay | FR-BKG-01, FR-BKG-02, FR-BKG-04, FR-BKG-06, FR-BKG-11, FR-BKG-13, FR-DOC-07, FR-ACC-07, FR-PAY-01, FR-PAY-04, FR-PAY-05, FR-PAY-08, FR-PAY-09, FR-BNC-02, FR-BNC-04, FR-BNC-06, FR-ADM-04 |
| FL-06 | Instant GP queue ("see a doctor now") | FR-BKG-03, FR-BKG-04, FR-BKG-11, FR-DOC-05, FR-DOC-07, FR-ACC-07, FR-PAY-01, FR-CALL-05, FR-PAY-03 |
| FL-07 | Danger-sign stop | FR-BKG-11, FR-NTF-07, FR-NTF-08, FR-AIP-05, FR-ADM-03, FR-BKG-03 |
| FL-08 | Pre-visit form and voice note | FR-BKG-07, FR-BKG-08, FR-AID-01, FR-VLT-04 |
| FL-09 | Call join, in-call documents and chat | FR-CALL-01, FR-CALL-02, FR-CALL-05, FR-CALL-06, FR-CALL-07, FR-CALL-08, FR-CALL-09, FR-CALL-12, FR-ACC-04, FR-ACC-05, FR-ACC-07, FR-DOC-07, FR-WEB-04, FR-AID-02 |
| FL-10 | Weak network, drop, reconnect, service answer, call-back or refund | FR-CALL-03, FR-CALL-04, FR-CALL-05, FR-CALL-10, FR-PAY-03, FR-BKG-12, FR-NTF-05 |
| FL-11 | Doctor in-call checklist | FR-CALL-11, FR-ACC-05, FR-DPT-03 |
| FL-12 | Post-call notes, AI drafts, prescription, sign, QR | FR-DPT-03, FR-DPT-04, FR-AID-04, FR-AID-05, FR-AID-06, FR-AID-07, FR-RX-01, FR-RX-02, FR-RX-03, FR-RX-04, FR-RX-05, FR-RX-06, FR-RX-07, FR-RX-09, FR-RX-10, FR-RX-11, FR-RX-14, FR-BKG-13, FR-VLT-02, FR-NTF-01, FR-DPT-08, FR-AID-02 |
| FL-13 | Amend or cancel a signed prescription | FR-RX-08, FR-RX-06, FR-FND-02, FR-NTF-01 |
| FL-14 | Send a prescription to a pharmacy with consent | FR-RX-13, FR-SVC-03, FR-SVC-09, FR-SVC-10, FR-PAY-01, BR-05 |
| FL-15 | Lab order, home collection, report to vault | FR-RX-09, FR-SVC-01, FR-SVC-02, FR-SVC-09, FR-SVC-10, FR-VLT-02, FR-VLT-09, FR-PAY-01 |
| FL-16 | Medicine reminders | FR-RX-10, FR-NTF-01, FR-NTF-02 |
| FL-17 | Follow-up window report upload | FR-RX-12, FR-VLT-01, FR-DPT-01 |
| FL-18 | Vault upload with automatic reduce and preview | FR-VLT-01, FR-VLT-02, FR-VLT-03, FR-VLT-05 |
| FL-19 | Share vault items with a doctor, time-limited | FR-VLT-04, FR-ACC-10, FR-DPT-02 |
| FL-20 | Review after a consult and admin approval | FR-NTF-06, FR-DPT-06, FR-ADM-02 |
| FL-21 | Complaint to closure | FR-NTF-04, FR-ADM-10, FR-PAY-03 |
| FL-22 | Support chat and call-back | FR-NTF-05, FR-NTF-02 |
| FL-23 | Doctor registration, approval, credential expiry and renewal | FR-DOC-01, FR-DOC-02, FR-DOC-03, FR-DOC-06, FR-DOC-08, FR-DOC-07, FR-WEB-08, FR-ACC-12, BR-03, FR-NTF-01 |
| FL-24 | Schedule, roster and duty status | FR-DOC-04, FR-DOC-05, FR-BKG-04, FR-BKG-03 |
| FL-25 | Doctor emergency: cancel, pass or reschedule, plus a care call | FR-DPT-09, FR-NTF-01, FR-NTF-05, FR-PAY-03, FR-BKG-05, FR-PAY-11 |
| FL-26 | Refunds | FR-PAY-03, FR-BKG-05, FR-BKG-12, FR-PAY-04, FR-PAY-08, FR-FND-12 |
| FL-27 | Doctor earnings, minimum withdrawal and payout batch | FR-PAY-02, FR-PAY-07, FR-PAY-08, FR-PAY-10, FR-DPT-05 |
| FL-28 | Reconciliation | FR-PAY-06, FR-PAY-08, FR-ADM-08 |
| FL-29 | Bionic link, perks, coupons, invite and reward tokens | FR-BNC-01, FR-BNC-02, FR-BNC-03, FR-BNC-04, FR-BNC-05, FR-BNC-06, FR-PAY-08, FR-PAY-12 |
| FL-30 | AI helper: triage normal, beyond normal, danger; send to duty doctor | FR-AIP-01, FR-AIP-02, FR-AIP-03, FR-AIP-04, FR-AIP-05, FR-AIP-06, FR-AIP-07, FR-DPT-07, BR-02, BR-10 |
| FL-31 | Data rights: export, correction, deletion | FR-ACC-11, FR-FND-08, FR-FND-09, FR-FND-02, FR-ACC-18 |
| FL-32 | Recording replay (7 days), older request, admin quality review | FR-CALL-09, FR-ADM-05, FR-ADM-06, FR-FND-02, BR-07 |
| FL-33 | Admin changes a business setting | FR-ADM-02, FR-FND-02, FR-PAY-02, BR-08 |
| FL-34 | Medicine rule data and danger-sign list: new version | FR-ADM-03, FR-RX-03, FR-RX-04, FR-BKG-11, FR-AIP-05, BR-04, BR-10 |
| FL-35 | Clinical incident log | FR-ADM-10, FR-NTF-04 |
| FL-36 | Emergency access with a reason | FR-FND-14, FR-FND-02, FR-DPT-02 |
| FL-37 | Health-worker assisted consult | FR-BKG-14, FR-BKG-11, FR-ACC-01, FR-ACC-03, FR-ACC-06, FR-ACC-07, FR-CALL-01, FR-ACC-04 |
| FL-38 | Move an account to a new phone number | FR-ACC-14, FR-FND-02, FR-FND-05 |
| FL-39 | Website booking and call in a browser | FR-WEB-01, FR-WEB-04, FR-BKG-01, FR-BKG-02, FR-BKG-11, FR-ACC-01, FR-ACC-06, FR-PAY-01, FR-CALL-01, FR-RX-07 |
| FL-40 | Caregiver link and acting for | FR-ACC-03, FR-ACC-04, FR-ACC-10, FR-FND-02 |
| FL-41 | Child reaches the own-account age | FR-ACC-05, FR-ACC-16, BR-06 |
| FL-42 | Referral and second opinion | FR-BKG-09, FR-VLT-04 |
| FL-43 | Re-consent after a consent text change | FR-ACC-08, FR-ACC-06, FR-ACC-15 |
| FL-44 | Critical value alert | FR-VLT-09, FR-SVC-02, FR-NTF-07, FR-CALL-05, FR-ACC-07 |
| FL-45 | Other services: nursing, packages and plans, clinic follow-up, insurance claim | FR-SVC-04, FR-SVC-05, FR-SVC-06, FR-SVC-07, FR-SVC-08, FR-BKG-10, FR-PAY-05 |
| FL-46 | Sample data seed, reset and role test logins | FR-FND-11, FR-FND-15, FR-ACC-01 |
| FL-47 | Website content and brand change | FR-ADM-07, FR-ADM-09, FR-WEB-01, FR-WEB-02, FR-WEB-03, FR-NTF-03 |
| FL-48 | Retention auto-delete, backups and monitoring (system) | FR-FND-06, FR-FND-07, FR-FND-09, FR-FND-10 |
| FL-49 | Roles, staff and partner setup | FR-FND-01, FR-SVC-09, FR-FND-02 |
| FL-50 | AI switches and vendor change | FR-AIP-07, FR-AID-08, FR-CALL-12, FR-AID-03, FR-AIP-03 |
| FL-51 | Patient app settings change (language, large text, low data, notifications, app lock) | FR-ACC-09, FR-WEB-06, FR-WEB-07, FR-ACC-12, FR-NTF-01, BR-12 |
| FL-52 | Vault extras: read a printed prescription, value trends, wellness log | FR-VLT-06, FR-VLT-07, FR-VLT-08, FR-AIP-07 |
| FL-53 | Dashboards, reports and exports (admin, approver) | FR-ADM-01, FR-ADM-08, FR-FND-01, FR-NTF-04 |
| FL-54 | Doctor app lock (CR-03) | FR-ACC-12, FR-ACC-13, FR-FND-04 |
| FL-55 | Doctor publishes a health video and admin approves it | FR-EDU-02, FR-EDU-03, FR-EDU-04, FR-EDU-06, FR-NTF-01 |
| FL-56 | Patient watches a health video and reports one | FR-EDU-01, FR-EDU-04, FR-EDU-05, FR-EDU-06, FR-WEB-06 |
| FL-57 | Pass to a dearer doctor: wallet, pay now or due | FR-PAY-11, FR-DPT-09, FR-PAY-04, FR-PAY-03, FR-NTF-01 |
| FL-58 | Pass to a cheaper doctor: difference to the wallet | FR-PAY-11, FR-DPT-09, FR-PAY-03, FR-NTF-01 |
| FL-59 | Tokens earned and redeemed, with a loyalty discount tier | FR-PAY-12, FR-BNC-06, FR-PAY-08, FR-PAY-02 |
| FL-60 | Withdraw AI listening alone | FR-ACC-18, FR-ACC-15, FR-AIP-07, FR-AID-02 |
| FL-61 | Admin changes the brand and the apps follow | FR-ADM-09, FR-ADM-07, FR-WEB-01, FR-WEB-06 |
| FL-62 | Admin sets a recording mode rule | FR-CALL-09, FR-ADM-02 |
| FL-63 | Doctor sets medicine timing; patient sees pictograms and reminders | FR-RX-14, FR-RX-01, FR-RX-10, FR-RX-07 |

Flows: 63. FR ids touched by at least one flow: 172 of 174.

Not in any flow, by design: FR-FND-03 (encryption in transit and at rest) and FR-FND-13 (versioned REST API with OpenAPI) are server-only and run under every flow; see `spec/03` and `spec/05`.
