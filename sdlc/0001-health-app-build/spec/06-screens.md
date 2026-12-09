# 06 Screens: complete screen inventory (Stage 2 Design)

- Change: `sdlc/0001-health-app-build/` · Tier T2 · Stage 2 Design · owner of this file: A3 screens-flows
- Inputs: `DESIGN-PLAN-0001.md` (shared contract), `requirements.md` (174 FR after the spec review CRs of 6 Dec; accepted 5 Dec 2026), `intent.md`.
- Spec review of 6 Dec: 21 new screens (PA-105..109, DA-58..59, WB-30..32, DC-33..34, AD-67..75) and the changed screens are listed in section 11. Build order (CR-13): website and patient web first, then the patient app, then the doctor app.
- Purpose: a designer can draw every screen from this file alone, and every FR id lands on a screen (or is marked server only with a reason). Figma frame names start with the id, for example `PA-23 · Doctor profile`.
- v0.1 continuity: M0 sign-up consent = PA-05 · M1 home = PA-15 · M2a doctor directory = PA-21 · M2b doctor profile = PA-23 · M3a booking and intake = PA-27 · M3b consent and payment = PA-28 · M4 live video = PA-43 · M5a health vault = PA-53 · M5b e-prescription = PA-60 · M6 AI chat = PA-75 · D1 website landing = WB-01 · D2 doctor dashboard and queue = DC-04 · D3 live consultation workspace = DC-06 · D4 post-call workspace and prescription builder = DC-08.

## 0. Rules every screen follows

| Rule | Detail |
|---|---|
| States legend | **F** full (always drawn) · **E** empty · **L** loading (skeleton) · **X** error (with retry) · **P** partial (named per row: offline cached, AI unavailable, call service down, switch off) · **V** form validation error. Every list or data screen gets F + E + L + X as a compact row beside the full frame. Every form gets V. |
| Language | Patient app and website: Bangla first, EN toggle (DR-22). Doctor app, doctor console, admin: English first, BN toggle. Drug names always in English CAPITALS; advice text in Bangla. Digits Latin by default (setting, BR-12). Dates DD/MM/YYYY, time Asia/Dhaka. Money on every screen and document: whole taka with the taka sign, "500৳", never decimals (BR-11). "BDT" stays only in spec prose and export column headers. |
| Sizes | Phone frames 390x844 (both apps). Website 1440 wide + 390 for key pages. Doctor console and admin 1440x900; doctor console also 360 wide for queue, chat and sign (FR-DPT-08). |
| Test data | Every doctor name carries a "Sample" tag; BMDC numbers read "Sample A-00000"; no real patient data. |
| Global components (drawn once in `03 Design System`, used everywhere) | Offline banner · Acting-for bar (caregiver / guardian / health worker) · AI label chip (violet) · Perk chip (gold) · Emergency button (red) · "Sample" tag · Draft mark (legal pages) · Toast · Confirm dialog · Bottom sheet · Skeleton rows · Empty state · Error state with retry. |
| Platform differences | Incoming call: Android = full-screen intent notification with Answer / Decline; iOS = CallKit system call screen (app draws only the in-app part after answer). Biometric: Android "Fingerprint / face unlock", iOS "Face ID / Touch ID" labels. Permission prompts: our explainer screen first, then the OS dialog; iOS shows the OS dialog only once, so the denied state links to iOS Settings. Back: Android system back closes sheets; iOS uses swipe and a visible close button on every sheet. Android brands that kill background apps get a per-brand setup screen (PA-104, DA-55) and an SMS fallback for missed calls (RT-38). |
| Accessibility | Touch targets 44 px, contrast WCAG 2.2 AA, large text option up to 130% without breaking (NFR-08, FR-WEB-07). |

## 1. Patient app (PA), Flutter, Android 10+ and iOS 15+, Bangla first

Roles that use it: patient (account holder), family adult, caregiver (with the acting-for bar), guardian acting for a dependant. A dependant has no login.

### 1.1 Start, sign-up, sign-in, security

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| PA-01 | Splash and start checks | FR-WEB-05, FR-ADM-09 | brand mark (name from brand setting), checks session, app lock, consent version, network | none (auto); retry on error | F, X (no network: go to PA-19 state), P (maintenance message) | brand name and logo are settings, never hard-coded |
| PA-02 | Welcome and language pick | FR-ACC-09, FR-WEB-07 | 3 short cards (see a doctor, family record, perks) and a language choice | pick Bangla / English; turn on large text; next; skip; sign in | F | Bangla selected by default |
| PA-03 | Phone number entry | FR-ACC-01, FR-FND-05 | start sign-up or sign-in with a phone number | type number; send code; change language | F, V (bad number), X (rate limit: "try again in N minutes") | +880 prefix fixed; one field |
| PA-04 | One-time code entry | FR-ACC-01, FR-FND-05 | confirm the phone with a 6-digit code | type code; resend after timer; change number | F, L (verifying), V (wrong code, N tries left), X (too many tries, locked for N minutes) | testing note on screen: "code is in the message log" (AD-61); auto-read SMS on Android only |
| PA-05 | Sign-up consent (two ticks) | FR-ACC-06, FR-ACC-15, BR-01 | at most two ticks; tick 1 required (terms, privacy, call recording and AI listening); tick 2 optional (product improvement, offers) | read each text (opens PA-06); tick 1; tick 2; continue (enabled only with tick 1) | F, V (tick 1 missing), L (saving) | v0.1 M0; each tick saved with its text version; texts come from data (AD-36) |
| PA-06 | Consent text viewer | FR-ACC-06, FR-WEB-03 | full consent / terms / privacy text with its version and date | scroll; switch language; close | F, L, X | legal text carries the Draft mark until the company replaces it |
| PA-07 | Re-consent dialog | FR-ACC-08, FR-ACC-15 | a consent text changed: show what changed and ask again at login | read changes; accept; decline (required tick: sign out with explanation; optional tick: continue without it) | F | modal, cannot be dismissed for the required tick |
| PA-08 | Create profile | FR-ACC-02, FR-ACC-17, FR-ADM-04 | first profile: name, birth date, sex, district, upazila, language, allergies, conditions; NID and address optional | fill fields; pick district and upazila; add allergy chips; skip optional; save | F, V, L | outside coverage upazila shows PA-20; completeness bar preview at top |
| PA-09 | Set app lock | FR-ACC-12, FR-ACC-13 | set a 4 to 6 digit PIN and offer biometric unlock | type PIN twice; turn on biometric; skip biometric | F, V (PINs differ) | PIN is also the second step on a new device (see Gaps) |
| PA-10 | App lock unlock | FR-ACC-12, FR-ACC-16, FR-VLT-05 | unlock after the app returns from background or on account switch; also unlocks the encrypted offline cache | type PIN; use biometric; forgot PIN (phone code, then new PIN) | F, V (wrong PIN, N left), X (locked: verify by code), P (offline: local check with a hardware-backed key, attempt limit) | shows the account name and photo being unlocked; offline items are encrypted with a key held in Android Keystore / iOS Keychain (RT-39) |
| PA-11 | Second step on a new device | FR-ACC-13, FR-FND-04 | a new phone always needs the phone code plus the account PIN or biometric, even when two-step is off; two-step off only skips the PIN on known devices | type PIN; use biometric; help (support call-back) | F, V, X (locked) | G1 + RT-22: FR-ACC-13 is kept whole; lead to confirm (see section 10) |
| PA-12 | Permission explainer: notifications | FR-NTF-01, FR-CALL-05 | explain why we need notifications (reminders, calls) before the OS dialog | allow (opens OS dialog); not now | F, P (denied: steps to turn on in phone settings) | Android 13+ and iOS both ask; iOS asks once only |
| PA-13 | Permission explainer: camera and microphone | FR-CALL-01, FR-CALL-02, FR-BKG-08 | explain camera and mic before the first call or voice note | allow (OS dialog); use audio only; not now | F, P (denied: open settings; mic denied blocks the call, camera denied offers audio) | also used before PA-27 voice note (mic only) and PA-55 camera |
| PA-14 | Permission denied help | FR-CALL-01, FR-VLT-01 | step-by-step help to turn a permission back on | open phone settings; back | F | two variants: Android and iOS wording |

### 1.2 Home, accounts, navigation

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| PA-15 | Home | FR-ACC-17, FR-BKG-03, FR-BKG-06, FR-RX-10, FR-BNC-02, FR-NTF-07, FR-WEB-06, FR-EDU-01 | the main page: greeting, "for whom" chip, see a doctor now, book, vault, AI helper, next consult card, today's medicines, perk card, profile completeness banner, emergency button; Health videos card (CR-11) | tap each quick action; switch person (PA-17); switch account (PA-16); open notifications (PA-18); complete profile; join next consult; mark medicine taken; emergency | F, E (new user: no consult, no medicine), L, X, P (offline: cached cards with offline banner) | v0.1 M1; bottom nav: Home, Consults, Vault, Services, Me; low-data mode hides photos; 6 Dec: Health videos entry (PA-105) |
| PA-16 | Account switcher sheet | FR-ACC-16 | switch between family accounts signed in on this phone; add another account | pick account (then PA-10 unlock); add account (PA-03); remove account from phone (PA-103) | F, E (one account only: "add family account") | each account keeps its own login; switching never signs up again |
| PA-17 | Person picker and acting-for bar | FR-ACC-03, FR-ACC-04, FR-ACC-05 | choose who the action is for (me, dependants, people I care for); after a choice a coloured "acting for NAME" bar stays at the top | pick person; open sharing limits; clear (back to me) | F, E (no dependants: "add family member") | bar is a global component; caregiver actions are logged as acting for |
| PA-18 | Notifications centre | FR-NTF-02, FR-NTF-01 | all messages sent to this account, newest first, grouped by today / earlier | open item (deep link); mark all read; filter (consults, medicines, orders, offers) | F, E, L, X | offers appear only if tick 2 was given |
| PA-19 | Offline banner and no-connection state | FR-VLT-05, FR-WEB-06 | global: thin banner when offline; full page when a screen needs the network | retry; open offline vault items | F (banner), P (full-page no connection) | global component on PA-15, PA-53, PA-60; cached on the phone, encrypted, opened only after the app lock (RT-39): the last 10 prescriptions, vault items opened in the last 30 days, medicine reminders, helplines and hospitals for the own upazila; never recordings, transcripts or AI chats (counts are proposals for spec/08) |
| PA-20 | Outside coverage dialog | FR-ADM-04, BR-14 | the chosen upazila is not yet covered | change area; see emergency help; close | F | text from settings |

### 1.3 Find and book

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| PA-21 | Find a doctor | FR-BKG-01, FR-BKG-04, FR-DOC-06, FR-DOC-07 | doctor list sorted by soonest available, search, speciality chips | search; tap speciality chip; open filters (PA-22); open doctor (PA-23); book next slot | F, E (no match: clear filters), L, X | v0.1 M2a; each card: photo, name + Sample tag, degree, speciality, BMDC no., languages, fee, next free time; rating only when the ratings switch is on |
| PA-22 | Filter and sort sheet | FR-BKG-01 | filters: speciality, language, fee range, available today, sex of doctor; sort | set each filter; reset; apply | F | default sort = soonest available (DR-17) |
| PA-23 | Doctor profile | FR-DOC-07, FR-BKG-04, FR-NTF-06 | full BMDC 7.2 identity, fee per consult type, schedule strip, approved reviews (switch) | pick slot; see more slots; video or audio; share profile link | F, L, X, P (on leave: no slots, "next available DATE") | v0.1 M2b |
| PA-24 | Danger-sign check | FR-BKG-11, BR-10 | before any booking: a short list of danger signs (from medical lead data) | tick a sign (goes to PA-25); "none of these" (continue) | F, L, X (list not loaded: show emergency number and continue button) | appears at the start of every booking and of the instant queue; wording says it is a screening check, not triage (RT-46) |
| PA-25 | Emergency help screen | FR-BKG-11, FR-NTF-07, FR-NTF-08, FR-AIP-05 | stop booking; call 999 and helplines first, nearest hospitals by upazila, then "talk to the duty doctor" | call 999; call a helpline; call or map a hospital; talk to duty doctor (PA-39 priority); I am safe, go back | F, P (offline: helplines and hospitals from cache) | red; same screen opened by AI danger; lists are settings |
| PA-26 | Choose consult type and slot | FR-BKG-02, FR-BKG-04, FR-BKG-13, FR-ACC-05 | video or audio, date strip, free slots, consult label (first / follow-up) | pick type; pick date; pick slot; change person | F, E (no slot this day), L, X (slot just taken: pick another) | slot is held for the hold time (setting) while paying; child profile shows "guardian must join" |
| PA-27 | Pre-visit form and voice note | FR-BKG-07, FR-BKG-08, FR-VLT-04 | symptoms, since when, current medicines, attach reports, record a Bangla voice note | type symptoms; pick duration; record, play, delete voice note; attach vault items; next | F, V (symptom required), P (mic denied: type only) | v0.1 M3a; voice note max length = setting |
| PA-28 | Consent and payment summary | FR-ACC-07, FR-PAY-01, FR-PAY-04, FR-PAY-08, FR-BNC-02, FR-BNC-04, FR-BNC-06, FR-PAY-11, FR-PAY-12 | consult consent, price lines in whole taka: fee, perk discount, coupon, tokens, wallet, total; open due line (fee difference, never discounted, CR-08); loyalty tier discount line (CR-09); tokens line "N tokens = x৳, M kept" (rounded down) | tick consult consent; add coupon / tokens (PA-29); use wallet; pay; back | F, V (consent missing), L, X (price changed: refresh), P (caregiver variant: with "consult on my behalf" sharing the caregiver ticks for the patient; without it the line reads "patient will consent in the app or aloud to the doctor at call start") | v0.1 M3b; the consult row is created as "pending payment" with the booking, so the consent is saved to it (RT-31); caregiver rule RT-03; no ad pixels; 6 Dec: cannot pay without the open due; better of perk tier and loyalty tier unless the setting allows both |
| PA-29 | Coupon, perks and tokens sheet | FR-BNC-02, FR-BNC-04, FR-BNC-06, FR-PAY-12 | apply a promo code, see tier discount, spend reward tokens; tokens spent in whole-taka steps with "tokens kept" shown; loyalty tier shown next to the perk tier | type code; apply; choose tokens to spend; remove | F, V (code invalid / expired / not for this), E (no tokens) | gold perk colour only here and in perks; 6 Dec CR-09 |
| PA-30 | Payment gateway (sandbox) | FR-PAY-01, FR-PAY-09 | SSLCommerz sandbox web view (cards, bKash, Nagad inside it) | pay in gateway; cancel | F, L, X (gateway down: booking stays unpaid, retry) | "SANDBOX" ribbon; direct bKash / Nagad option only when its switch is on |
| PA-31 | Payment result | FR-PAY-01, FR-PAY-05, FR-PAY-03 | success, failed, pending, or paid after the hold ended | see booking (PA-32); retry payment; view receipt (PA-83); rebook in one tap | F (4 variants: success, failed, pending, "paid late": slot re-taken if still free, else full refund started + one-tap rebook) | pending polls the server; late-payment rule RT-09 |
| PA-32 | Booking confirmed | FR-BKG-02, FR-BKG-06 | consult time, doctor, reminders planned | add to calendar; set reminder preference; go to consult detail | F | reminder times from settings |

### 1.4 My consults and the instant queue

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| PA-33 | My consults | FR-BKG-05, FR-BKG-13, FR-NTF-06 | tabs upcoming / past / cancelled for the chosen person | open consult; join soon; review a past consult | F, E (per tab), L, X | label chip: first / follow-up / BMDC follow-up |
| PA-34 | Consult detail | FR-BKG-05, FR-BKG-12, FR-BKG-13, FR-BKG-14, FR-PAY-05, FR-CALL-09, FR-NTF-04 | status timeline, doctor, time, type, label, assisted-by line, files, receipt, prescription, recording link | join; reschedule (PA-35); cancel (PA-36); open prescription; open receipt; replay recording (PA-99); complain (PA-101); review (PA-52) | F, L, X, P (no-show applied: fee line explained) | buttons shown by status only |
| PA-35 | Reschedule sheet | FR-BKG-05 | pick a new slot under the reschedule window rule | pick date; pick slot; confirm | F, E, V (outside window: rule text), X | rule text comes from settings |
| PA-36 | Cancel consult dialog | FR-BKG-05, FR-PAY-03 | show the refund the rule gives before cancelling (full or partial, whole taka) | pick reason; see refund amount and method; confirm cancel; keep booking | F, L | refund to original method by default; partial refunds allowed, never above what was paid (RT-02) |
| PA-37 | Doctor emergency notice | FR-DPT-09, FR-PAY-11, FR-PAY-04 | the doctor had to cancel, pass or reschedule: patient sees what happened and chooses | accept new time; accept the new doctor; pick another slot; ask refund; wait for care call | F (4 variants: cancelled, passed to a cheaper doctor with "x৳ added to your wallet", passed to a dearer doctor (opens PA-109), rescheduled) | opened from a push; care call task already created; 6 Dec CR-08 |
| PA-38 | Referral and second-opinion consent | FR-BKG-09 | a doctor referred the patient: consent to share and book the second doctor | read reason; consent and book; decline | F | consent logged |
| PA-39 | See a doctor now (queue) | FR-BKG-03, FR-BKG-04, FR-DOC-05 | instant GP queue: position, live waiting time, price, leave queue | join queue (after PA-24 and PA-28); leave queue; switch to audio only | F, L, E (no duty doctor now: "next shift starts at TIME", book instead), X | waiting time updates live |
| PA-40 | Doctor assigned | FR-BKG-03, FR-DOC-07 | identity before the call: name, degree, BMDC no., speciality, photo | start call; leave | F | shown for at least 5 seconds before connect |
| PA-41 | Pre-call check | FR-CALL-01, FR-ACC-05, FR-CALL-08 | camera and mic test, network check, who will join, child: guardian confirm | test camera; test mic; switch to audio; invite family member (PA-49); join | F, P (weak network: suggests audio), X (call service unavailable: slot held) | consult consent already given at booking |

### 1.5 Calls

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| PA-42 | Incoming call | FR-CALL-05, FR-CALL-04 | ring even when the app is closed (doctor call-back or start) | answer; decline (asks a reason later) | F (2 variants: Android full-screen intent, iOS CallKit) | iOS: only the system screen, then PA-43; if not answered in N seconds an SMS "your doctor is calling, open the app" is sent (RT-38) |
| PA-43 | Live video call | FR-CALL-01, FR-CALL-03, FR-CALL-12, FR-DOC-07 | video with doctor header (name, BMDC no., speciality), controls | mute; camera on/off; flip camera; switch to audio; open chat (PA-45); share documents (PA-46); end (confirm) | F, P ("this call is recorded" note at call start for everyone, independent of the AI chip), P (AI indicator only when the indicator switch is on), P (weak network: video paused), P (waiting for spoken consent: "the doctor will ask for your consent") | v0.1 M4; recording notice from 05 `recording_notice` (RT-13) |
| PA-44 | Audio call | FR-CALL-02, FR-CALL-03 | audio only: doctor photo, timer, controls | mute; speaker; switch to video; chat; documents; end | F | 32 kbps target |
| PA-45 | In-call chat sheet | FR-CALL-07 | text chat saved to the consult | type; send; attach photo | F, E, X (send failed: retry) | |
| PA-46 | In-call documents sheet | FR-CALL-06, FR-VLT-01 | share a vault item or a new photo during the call; see what the doctor shared | pick vault item; take photo (goes through PA-56 reduce preview); open shared file | F, E, L | |
| PA-47 | Weak network and reconnecting overlay | FR-CALL-03, FR-CALL-04 | "network weak, switched to audio" banner; "reconnecting" overlay with a 20 s timer | wait; switch back to video when better; end | F (2 variants: switched to audio, reconnecting) | |
| PA-48 | Doctor disconnected | FR-CALL-04, FR-PAY-03 | the doctor dropped: slot held, call-back promised or refund under the rules | wait for call-back; ask refund; contact support | F (3 variants: waiting, call-back scheduled, refund started) | driven by the doctor's service answer (DA-21) |
| PA-49 | Add a family member to the call | FR-CALL-08 | invite a registered family member with a one-time join code | pick member; send code; copy code | F, E (no registered family member) | no link guests (DR-03) |
| PA-50 | Join with invite code | FR-CALL-08, FR-ACC-07 | invitee types the code, ticks the call terms (this call is recorded and an AI assistant listens for the doctor), then joins | type code; tick call terms; join | F, V (wrong or expired code; terms not ticked) | invitee must be signed in; RT-13 |
| PA-51 | Call ended | FR-DPT-03, FR-RX-12, FR-PAY-03 | what happens next: prescription coming, follow-up window days left | go home; open consult; review (PA-52) | F, P (consent not given at call start: "no recording kept, full refund started") | |
| PA-52 | Review form | FR-NTF-06 | rating 1 to 5 and comment after a closed consult; note: published only after approval | pick stars; type comment; send; skip | F, V | shown only for closed consults |

### 1.6 Health vault, prescriptions, reminders

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| PA-53 | Health vault | FR-VLT-02, FR-VLT-05, FR-ACC-10 | per-person tabs; items grouped: prescriptions, reports, consult notes, images | switch person; filter by type; search; add file (PA-55); open item (PA-57); share (PA-58); timeline (PA-54) | F, E, L, X, P (offline: last items with "saved on phone" mark) | v0.1 M5a |
| PA-54 | Health timeline | FR-VLT-03 | all events in date order (consults, prescriptions, reports, orders) | scroll; filter; open event | F, E, L, X | |
| PA-55 | Add file source sheet | FR-VLT-01 | camera, gallery or file | pick source | F, P (permission denied: PA-14) | allowed types from settings |
| PA-56 | Upload reduce preview and confirm | FR-VLT-01 | large file reduced first; show before / after size and the reduced preview | zoom preview; pick person; pick type and date; confirm upload; cancel | F, L (reducing, uploading with progress), V (type not allowed), X (upload failed: retry) | no size worry for the user; target = setting |
| PA-57 | Vault item viewer | FR-VLT-02, FR-VLT-07 | open image / PDF / report with its details | zoom; share; see value trend (PA-72); delete own upload (confirm); download | F, L, X | |
| PA-58 | Share with a doctor sheet | FR-VLT-04, FR-ACC-10 | choose items, doctor and time window | pick items; pick doctor; pick window (24 h, 7 days, custom); share | F, V | |
| PA-59 | My shares | FR-VLT-04 | active and expired shares | revoke (confirm); extend | F, E, L, X | |
| PA-60 | E-prescription | FR-RX-01, FR-RX-06, FR-RX-07, FR-RX-08, FR-RX-09, FR-RX-10, FR-RX-11, FR-BKG-13, FR-RX-14, FR-AIP-04 | the signed prescription: doctor identity, diagnosis, medicines in CAPITALS, tests, Bangla advice, QR, label; timing pictograms (medicine, clock, meal) under each medicine line (CR-14); "What is this medicine for?" link per medicine (explainer, CR-06) | download PDF (DOC-01); send to pharmacy (PA-62); order tests (PA-65); set reminders (PA-63); book follow-up; see versions (PA-61) | F, L, X, P (amended: banner "new version", cancelled: red banner) | v0.1 M5b; 6 Dec |
| PA-61 | Prescription version history | FR-RX-08 | every version with reason and time | open a version | F | read only |
| PA-62 | Send to pharmacy | FR-RX-13, FR-SVC-03 | choose any partner pharmacy or "my own pharmacy" (download only); consent before sending | pick pharmacy; tick consent; send; delivery address | F, V (consent missing), E (no partner in area), X | consent logged per send |
| PA-63 | Medicine reminders | FR-RX-10, FR-RX-14 | reminders made from the prescription: times per medicine | edit times; pause; turn off; add own reminder; "ring in quiet hours" per reminder (default on for doctor-set times) | F, E, L | quiet hours never silence a medicine reminder the user keeps on (RT-36); 6 Dec: times come from the doctor's timing on the prescription, shown with the same pictograms (CR-14) |
| PA-64 | Reminder alert | FR-RX-10, FR-NTF-01 | push with actions plus an in-app due card | taken; snooze; skip | F (2 variants: push, in-app card) | |
| PA-65 | Lab test order and home collection | FR-RX-09, FR-SVC-01 | tests from the prescription, choose partner lab, home collection address and time, pay | pick tests; pick lab; pick time; address; pay | F, E (no lab in area), V, X | |
| PA-66 | Book home nursing or physio | FR-SVC-04 | request a home nurse or physio visit | pick service; date; address; notes; pay | F, V, E | Should |
| PA-67 | Partner clinics and in-person follow-up | FR-SVC-05, FR-BKG-10 | list clinics and hospitals by area; book an in-person follow-up | pick area; open clinic; call; request follow-up booking | F, E, L, X | in-person booking is Could (switch) |
| PA-68 | Packages and plans | FR-SVC-06, FR-SVC-07 | health packages and family / corporate plans; plan benefits | open item; buy (sandbox); see my plan members | F, E, L, X | |
| PA-69 | Insurance or cashback claim | FR-SVC-08 | record a hospital cashback / insurance claim to a sample partner insurer | fill form; attach bills; submit; see status | F, V, P (switch off: hidden) | Could |
| PA-70 | My orders | FR-SVC-01, FR-SVC-03, FR-SVC-04, FR-SVC-06 | lab, pharmacy, nursing, package orders with status tracking; order detail | filter by type; open order; cancel if allowed; contact support | F, E, L, X | |
| PA-71 | Follow-up window: send reports | FR-RX-12 | free report upload to the same doctor inside the window (days left shown) | add report (PA-55); add note; send | F, P (window closed: book a follow-up) | |
| PA-72 | Report values trend | FR-VLT-07 | chart of one value over time with the report's own normal range | pick value; pick range | F, E (one value only) | Could |
| PA-73 | Wellness log | FR-VLT-08 | weight, BP, sugar entries and charts | add entry; edit; delete | F, E, V | Could |
| PA-74 | Read a printed prescription (OCR) | FR-VLT-06 | AI reads a photo of a printed prescription into the vault | take photo; check read medicines; fix lines; save | F, L, P (AI unavailable: save as image only) | Could; AI label |

### 1.7 AI helper and services hub

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| PA-75 | AI helper chat | FR-AIP-01, FR-AIP-02, FR-AIP-03, FR-AIP-04, FR-AIP-05, FR-AIP-07 | general health information, doctor finder, own report reader (switch), medicine explainer (switch); each answer has the AI label; triage tag normal / beyond normal / danger | type or speak; tap suggested question; open doctor cards; send to duty doctor (PA-76) | F, E (first use: what AI can and cannot do), L (typing), X, P (danger: PA-25 opens first), P (beyond normal: doctor card shown), P (capability switched off, for example medicine explainer: polite refusal + doctor link, RT-23) | v0.1 M6; violet AI colour; never prescribes, never changes a dose; 6 Dec CR-06: medicine explainer ON in the test build: answers only about medicines on the person's own signed prescriptions, AI label + "for your doctor's prescription only"; a dose-change question is refused with a doctor link; the switch-off state (polite refusal) stays drawn |
| PA-76 | Send to duty doctor sheet | FR-AIP-06, FR-PAY-01 | send this chat to the duty doctor; fee from `doctor_chat.fee_taka` (may be 0) | confirm; pay when the fee is above 0 (case waits in "awaiting payment", pay through PA-30) ; cancel | F, E (no duty doctor now: book instead), P (fee 0: sent at once), P (awaiting payment: pay button; unpaid case expires when its checkout expires) | pay step = `POST /doctor-chats/{id}/checkout` (05, RT-47) |
| PA-77 | Doctor-reviewed chat thread | FR-AIP-06, FR-DPT-07 | duty doctor's reply in own name with BMDC no. | read; reply once; book consult; pay (when awaiting payment) | F, L, E (waiting for doctor), P (awaiting payment), P (expired: not paid in time) | no open chat (DR-14) |
| PA-78 | Services hub | FR-SVC-01, FR-SVC-03, FR-SVC-04, FR-SVC-05, FR-SVC-06, FR-SVC-07, FR-SVC-08 | tiles: lab tests, medicines, nursing / physio, clinics, packages, plans, claims | open each tile | F, P (tiles with switch off hidden) | |

### 1.8 Perks, wallet

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| PA-79 | Perks home | FR-BNC-02, FR-BNC-04, FR-BNC-05, FR-BNC-06, FR-PAY-12 | tier card, customer type, token balance and ledger, coupons, invite; token value "N tokens = x৳"; loyalty tier card with progress to the next tier (CR-09) | link Bionic (PA-80); copy coupon; see token history; invite (PA-81) | F, E (not linked: link card), L, X | gold perk colour; 6 Dec |
| PA-80 | Link Bionic customer | FR-BNC-01, FR-BNC-03 | link a sample Bionic / Bor de Guna customer by phone with consent; note: health data never goes to the shop | type shop phone; get code; tick consent; link; unlink | F, V, X (no shop customer found), P (shop down: perks skipped) | one-way data note in plain words |
| PA-81 | Invite friends | FR-BNC-05 | share an invite code; reward comes after the friend's first paid purchase | copy code; share; see list (joined, purchased, rewarded) | F, E | Should; reward on first paid purchase, not sign-up (CR-04); reward shown in tokens and its taka value |
| PA-82 | Wallet and receipts | FR-PAY-04, FR-PAY-05, FR-PAY-03, FR-PAY-11 | credit balance, movements, refunds status, receipts list; dues section: open fee-difference dues with "pay now" or "added to your next booking"; fee-difference credits labelled (CR-08) | open receipt (PA-83); see refund status; pay a due now (wallet first, then PA-28 payment step) | F, E, L, X | whole taka; 6 Dec |
| PA-83 | Receipt or invoice viewer | FR-PAY-05 | opens DOC-02 receipt or DOC-03 invoice | download; share | F, L, X | |

### 1.9 Me, family, settings, rights

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| PA-84 | Me | FR-ACC-17, FR-ACC-02 | profile card, completeness % bar, menu (family, privacy, settings, recordings, complaints, support, rights) | edit profile; complete missing fields; open each menu | F, P (under 100%: "complete your profile" prompt) | |
| PA-85 | Edit profile | FR-ACC-02, FR-ACC-17 | edit all profile fields | edit; save | F, V, L | phone number change goes to PA-98 |
| PA-86 | Family group | FR-ACC-03, FR-ACC-16 | adults (own login) and dependants (no login); member limit; an adult may belong to several groups | switch group (if in several); add dependant (PA-87); invite adult (PA-88); open member; remove member (confirm); leave group | F, E, L, X, P (limit reached: add disabled with reason), P (last adult with dependants: leave disabled with reason) | dependant belongs to exactly one group (RT-30, G12) |
| PA-87 | Add dependant | FR-ACC-03, FR-ACC-05 | add a child or permitting adult profile | name; birth date; sex; relation; save | F, V | under 16 = child rules |
| PA-88 | Invite family adult | FR-ACC-16 | invite an adult by phone; they get their own login | type phone; pick relation; send; cancel invite | F, V, E (pending invites) | the invitee may already be in another group; that is allowed (RT-30) |
| PA-89 | Accept family invite | FR-ACC-16 | invitee accepts joining a family group | accept; decline | F | |
| PA-90 | Caregiver link and sharing | FR-ACC-03, FR-ACC-04, FR-ACC-10, FR-ACC-07 | link a caregiver adult and choose what they may see and do: book, join calls, consult on my behalf (gives the consult consent), see prescriptions, see vault, pay, see recordings | invite caregiver; tick sharing items; change; remove link | F, E, V | "consult on my behalf" is what lets a caregiver give the per-consult consent (RT-03) |
| PA-91 | Privacy and sharing controls | FR-ACC-10 | per person: what family adults, caregivers and doctors may see | toggle per item type; hide one item | F, L | |
| PA-92 | Move to own account (age 16) | FR-ACC-05 | the dependant reached the own-account age: move the profile to its own login | start move (phone of the young person); keep as is for now | F, P (number already has an account: merge the profile into it after a code, RT-43) | age = setting (16) |
| PA-93 | Settings | FR-ACC-09, FR-WEB-06, FR-WEB-07, FR-ACC-12, FR-NTF-01, FR-ACC-15 | language, digits, large text, low-data mode, notifications, background and autostart (PA-104, Android), app lock, two-step, devices, consent history, change phone, about, sign out | toggle or open each | F | |
| PA-94 | Two-step login on or off | FR-FND-04 | turn the second step off or on; turning off needs the current second step | turn off (confirm with PIN); turn on | F, V, P (role not on the list: no switch, text "Required by your role") | logged; off skips the PIN on known devices only, a new device still asks it (RT-22); 6 Dec CR-05: patients and family adults may turn it off; an account that also holds the caregiver role sees the P state (owner question) |
| PA-95 | Logged-in devices | FR-ACC-13 | list of devices with last use | sign out a device (confirm); sign out all others | F, L, X | |
| PA-96 | Consent history | FR-ACC-15, FR-ACC-06, FR-ACC-18 | every consent given or withdrawn with time and version; tick 1 purposes listed one by one | open text; withdraw AI listening alone (AI off for my consults, service continues); withdraw optional consent (confirm); withdraw all of tick 1 (goes to PA-97 close) | F, E, L | AI-only withdrawal = FR-ACC-18, CR-07 (decided 6 Dec); full tick 1 withdrawal = account close request (PA-97) |
| PA-97 | My data rights | FR-ACC-11 | download my data, ask for correction, ask for deletion; status of each request | request export; download when ready (DOC-04); request correction (form); request deletion (confirm with code) | F, E, L, X | deletion text: "we delete or anonymise your profile and health data; payment and consent records the law needs are kept under an anonymous id, never with your name or phone" (RT-11); tracked to closure |
| PA-98 | Change phone number | FR-ACC-14 | move the account to a new number with codes on old and new numbers, or a support check if the old SIM is lost | type new number; code on old; code on new; "I lost my old number" (support check) | F, V, X | logged |
| PA-99 | My call recordings | FR-CALL-09, FR-ADM-05 | recordings of own consults; replay for 7 days; older: request | play (PA-100); request older recording (reason); see request status | F, E, P (expired: request button) | stream only, no download |
| PA-100 | Recording player | FR-CALL-09 | stream-only player | play; pause; seek | F, L, X (day 8: refused with request link) | no download, no share |
| PA-101 | Complaints | FR-NTF-04 | new complaint (about a consult, payment, order, other), list and detail with status to closure | pick topic; link consult; write; attach; submit; reply; confirm closed / reopen | F, E, L, X, V | complaint id shown |
| PA-102 | Support chat and call-back | FR-NTF-05 | chat with support; request a call-back with time | type; attach; request call-back; pick time | F, E, L, X | |
| PA-103 | Sign out or remove account dialog | FR-ACC-16, FR-ACC-13 | sign out this account or remove it from the switcher | sign out; remove from phone; cancel | F | |
| PA-104 | Allow background and autostart | FR-CALL-05, FR-NTF-01 | Android only: steps per phone brand (Xiaomi, Oppo, Vivo, Realme, Tecno, Samsung) to allow autostart and no battery limit so calls ring | open the phone's setting page; mark done; later | F (one variant per brand + generic), P (phone without Google services: SMS fallback explained) | shown after PA-12 and from Settings; RT-38 |

### 1.10 Health videos and fee-difference decision (spec review 6 Dec)

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| PA-105 | Health videos home | FR-EDU-01, FR-WEB-06 | general health and lifestyle videos: topic chips, featured, new, continue watching | open a topic (PA-106); open a video (PA-107); search | F, E (no videos yet), L, X, P (low-data mode: small covers, low-data plays first; area hidden when `videos.enabled` is off) | CR-11; entry from Home (PA-15) and the services hub |
| PA-106 | Video topic list | FR-EDU-01 | videos of one topic, newest first, language filter | filter bn / en; open a video | F, E, L, X | paginated |
| PA-107 | Video player | FR-EDU-01, FR-EDU-04, FR-EDU-05, FR-EDU-06 | streamed video with the publisher card (doctor photo, name, BMDC no., speciality, or the company logo) and the line "General information, not personal medical advice"; description; more from this publisher | play; pause; standard / low data; full screen; report (PA-108); book this doctor (PA-23, doctor videos only) | F, L, X, P (low-data version; video withdrawn while open: "No longer available") | stream only, no download, no comments (ASSUMPTION) |
| PA-108 | Report a video | FR-EDU-05 | why this video is wrong: wrong information, unsafe advice, offensive, not about health, other + optional note | pick a reason; send | F, V, X (already reported) | one open report per person per video |
| PA-109 | Pass to a dearer doctor: your choice | FR-PAY-11, FR-DPT-09, FR-PAY-04 | your doctor passed the consult; new doctor card (name, BMDC no., speciality, same time), old fee, new fee, difference, wallet balance, time left to decide | accept: wallet first, then pay the rest now (PA-28 pay step) or keep it as a due (shown only when allowed); decline (the original doctor's choices on PA-37) | F, V (due not allowed or above the limit), X (time ran out: original doctor's cancel / reschedule path), P (wallet covers all: one button) | CR-08; ASSUMPTION: nothing is final until the patient agrees here; opened from push `pass_offer` and PA-37 |

## 2. Doctor app (DA), Flutter, Android 10+ and iOS 15+, English first

Separate app from the patient app (FR-WEB-08), same codebase and shared packages. Roles: doctor, duty doctor (shift features appear only when rostered), duty supervisor (shift board lives in the console DC-19; the app shows a read-only shift summary). Night + teal icon so it is clearly different.

### 2.1 Start and account

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| DA-01 | Splash | FR-WEB-08 | doctor brand mark, session check | none (auto) | F, X | night theme icon |
| DA-02 | Sign in | FR-WEB-08, FR-FND-05 | doctor signs in with the phone number and a one-time code (no password) | type phone; send code; type code; register instead | F, V, X (rate limit) | G2, RT-18 |
| DA-03 | Second step | FR-FND-04 | second step after the phone code: authenticator code (TOTP) or PIN | type TOTP or PIN; switch method; help (admin reset) | F, V, X (locked) | never a second SMS code (RT-18) |
| DA-04 | Wrong app | FR-WEB-08 | a patient login is refused here | open the patient app; sign in with another account | F | |
| DA-05 | Register as a doctor | FR-DOC-01, FR-DOC-06 | steps: personal, BMDC number (Sample), degrees, speciality, languages, documents upload, consult fees request, onboarding consent (DA-56) | fill each step; upload documents (reduce preview reused); give consent; save draft; submit | F, V, L, X | 6-step progress bar |
| DA-06 | Application status | FR-DOC-01, FR-DOC-02 | pending / needs more info / rejected with reason / approved | upload missing item; edit and resubmit; start | F (4 variants) | |
| DA-07 | Permissions setup | FR-NTF-01, FR-CALL-01, FR-CALL-05 | notifications, camera, microphone explained, then OS dialogs | allow each; later | F, P (denied: settings help) | Android and iOS wording |
| DA-08 | Quick confirm setup | FR-RX-06 | optional fingerprint / face to confirm signing | turn on; skip | F, P (device has no biometric: hidden) | session signing works without it |

### 2.2 Work: queue, consults, prescriptions

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| DA-09 | Today | FR-DPT-01, FR-DOC-03, FR-DPT-05, FR-VLT-09 | next consult, queue counts, duty status, alerts (credential due, critical values), earnings snapshot | open queue; set duty status (DA-10); open alert; open earnings | F, E (no consults today), L, X | |
| DA-10 | Duty status sheet | FR-DOC-05, FR-BKG-04 | on duty / short break / off, only during a rostered shift | pick status; confirm | F, P (not rostered: explains why disabled) | patients see live waiting time from this |
| DA-11 | Queue | FR-DPT-01, FR-BKG-13, FR-BKG-14 | tabs: today, instant, follow-ups, referrals; live updates | open consult (DA-13); start call; emergency action (DA-39) | F, E (per tab), L, X | chips: first / follow-up / assisted |
| DA-12 | Instant offer ring | FR-BKG-03, FR-CALL-05 | the server offers one waiting patient to me only; I have `queue.instant.accept_seconds` to accept, then it goes to the next free duty doctor | accept (answer); decline with reason | F (2 variants: Android full-screen intent, iOS real CallKit call where answer = accept) | one doctor at a time, no broadcast list (RT-06); iOS offer is a true CallKit call (RT-37) |
| DA-13 | Consult pre-brief | FR-AID-01, FR-BKG-07, FR-BKG-08, FR-DPT-02, FR-VLT-04, FR-ACC-18 | patient summary, pre-visit form, voice note player, AI brief (with AI label), shared items, allowed history | play voice note; open shared items; open history (DA-14); start call | F, L, X, P (AI unavailable: brief hidden, form shown) | 6 Dec: badge "AI off for this patient" when the patient withdrew AI listening (CR-07); brief hidden |
| DA-14 | Patient record (consult-scoped) | FR-DPT-02, FR-VLT-02, FR-FND-14 | only what this consult or a share allows; hidden items shown as locked | open item; emergency access (DA-15) | F, E, L, X | the emergency access button shows only to a duty doctor or duty supervisor for a patient in their open case, queue or a danger alert (RT-04) |
| DA-15 | Emergency access reason dialog | FR-FND-14 | open a hidden record for 30 minutes with a written reason; warning: admin is alerted at once, the patient sees it afterwards in the access history | type reason; confirm; cancel | F, V (reason required) | scope and timing RT-04 |
| DA-16 | Live call (doctor) | FR-CALL-01, FR-CALL-02, FR-CALL-03, FR-CALL-12, FR-AID-02, FR-AID-03, FR-ACC-18 | video / audio, patient header (name, age, sex), checklist status, consent status (from the consult's consent row, not a checklist item), timer | mute; camera; switch to audio; checklist (DA-17); spoken consent (DA-57, only in pending-spoken mode); chat and documents (DA-18); AI panel (DA-19); end call (always allowed) | F, P (weak network: audio), P (AI off), P (indicator switch on: indicator shown), P (pending spoken consent: red strip, no recording, no AI until confirmed) | ending the call never waits for the checklist; closing the consult does (RT-24); 6 Dec: "AI off for this patient" badge, no transcript panel (CR-07) |
| DA-17 | In-call checklist sheet | FR-CALL-11, FR-ACC-05 | three items: said name and degree; confirmed patient age and identity; adult present for a child | tick each item | F, V (consult cannot CLOSE with items open; "unable to complete" needs a reason) | consent is NOT a checklist item (05 `/consults/{id}/checklist`) |
| DA-18 | In-call chat and documents sheet | FR-CALL-06, FR-CALL-07 | chat lines and files shared by both | type; send; share a file; open file | F, E | |
| DA-19 | AI transcript and prompts panel | FR-AID-02, FR-AID-03 | live transcript (silent listening, D1); doctor-only prompts if the switch is on | read; pin a line; hide panel | F, L, P (prompts switch off), P (AI unavailable) | AI label; patient never sees it |
| DA-20 | Patient disconnected | FR-CALL-04 | patient dropped: reconnecting timer, call back button | wait; call patient back; end consult | F (2 variants: reconnecting, gone) | |
| DA-21 | Service answer dialog | FR-CALL-04 | after any dropped call: did the patient get enough service? yes / no + note | yes (closes consult path); no + note (opens call-back or refund under rules) | F, V (note required for no) | drives PA-48 |
| DA-22 | Notes (SOAP) with AI draft | FR-DPT-03, FR-AID-04, FR-AID-06, FR-AID-07 | AI draft of the SOAP note; each line shows confidence and the source transcript line; doctor edits | accept line; edit; delete; write own; next to prescription | F, L, P (AI unavailable: empty note to write by hand) | edits are stored as a diff |
| DA-23 | Prescription builder | FR-RX-01, FR-RX-03, FR-RX-14, FR-AID-04, FR-AID-05, FR-DPT-04, FR-BKG-13, FR-RX-09, FR-RX-11 | diagnosis (required), medicines, tests, Bangla advice (AI care-plan draft to approve), follow-up, label; per medicine the "Rx timing" picker (CR-14): timing kind (before food with minutes, after food, with food, bedtime) and dose marks morning-noon-night (for example 1-0-1, half steps), with a pictogram preview | add diagnosis; add medicine (DA-24); use template; add tests; approve AI advice; set follow-up; preview (DA-26) | F, V (no diagnosis), P (AI draft shown in violet until approved) | only the legal minimum required; 6 Dec |
| DA-24 | Medicine search sheet | FR-RX-04, FR-RX-03, FR-RX-14 | search brands and generics (sample list); rule badge per drug (O / A / B / blocked); after the pick, the "Rx timing" picker: timing kind (before food + minutes, after food, with food, bedtime) and dose marks morning-noon-night (CR-14) | search; pick; set dose marks, timing kind and minutes, route, duration; favourite; for B-2: tick "seen prior prescription" and link the vault item | F, E, L, X, P (A drug when video was held less than the set seconds: refused with reason), P (blocked: cannot add), P (B rule: warn or refuse with the rule text) | names in CAPITALS; A rule uses video seconds actually held (RT-32); B-2 accepts a doctor-verified vault prescription (RT-33) |
| DA-25 | Interaction and allergy warning | FR-RX-05 | warning against the patient's allergies and current medicines | change medicine; keep with reason | F | Should |
| DA-26 | Prescription preview | FR-RX-07, FR-RX-14 | A4 preview, only filled sections | zoom; back to edit; sign (DA-27) | F, L | 6 Dec: preview shows the timing pictograms (CR-14) |
| DA-27 | Sign sheet | FR-RX-06, FR-RX-02 | sign from the logged-in session; optional biometric quick confirm | sign; confirm with biometric; cancel | F, V (no diagnosis: refused), X (session expired: sign in again) | |
| DA-28 | Signed | FR-RX-06, FR-RX-10 | signed with QR; sent to patient vault; reminders made | open PDF; close consult; next patient | F | |
| DA-29 | Close without prescription dialog | FR-DPT-03, FR-CALL-11 | close the consult with "no prescription" and a reason; if the checklist is incomplete, an "unable to complete" reason is also asked | pick reason; confirm | F, V | |
| DA-30 | Amend or cancel prescription | FR-RX-08, BR-13 | new version or cancel, reason required; versions listed | pick amend / cancel; type reason; edit (amend); sign | F, V | old versions kept |
| DA-31 | Referral or second opinion | FR-BKG-09 | refer the patient to another doctor with a reason | pick speciality / doctor; reason; send (patient consents in PA-38) | F, V, E | Should |
| DA-32 | Templates and favourites | FR-DPT-04 | prescription templates, favourite medicines and advice | create; edit; delete; use | F, E, L | |
| DA-33 | Doctor-reviewed chats | FR-DPT-07, FR-AIP-06 | inbox of chats sent to the duty doctor; thread; reply in own name | open; read AI summary; reply; suggest booking; close | F, E, L, X | |
| DA-34 | Follow-up reports inbox | FR-RX-12 | free reports sent inside the follow-up window | open; reply note; book follow-up | F, E, L | |
| DA-35 | Critical value alerts | FR-VLT-09 | uploaded values in a danger range (duty doctor) | open; call patient in the app (creates a free follow-up consult and rings the patient); record outcome: called in app, phoned outside the platform, not reached, advised emergency, booked a doctor | F, E, L, P (escalated: no acknowledgement in time or not reached, operations and governance alerted) | `/duty/critical-alerts/{id}/call` and `/outcome` (05, RT-25, RT-35) |
| DA-36 | Weekly schedule | FR-DOC-04 | days, hours, slot length, breaks | add hours; edit; set slot length; add break; save | F, E, V | |
| DA-37 | Add leave sheet | FR-DOC-04, FR-BKG-04 | leave dates; booked consults in that range are listed | pick dates; reason; save; handle affected consults (DA-39) | F, V | |
| DA-38 | My duty roster | FR-DOC-05 | my shifts by week; supervisor name | view week; swap request (to supervisor) | F, E, L | |
| DA-39 | Emergency action on a booked consult | FR-DPT-09 | cancel, pass to another available doctor, or reschedule, with a reason | pick action; reason; pick doctor (DA-40) or new time; confirm | F, V | patient notified at once; care-call task created |
| DA-40 | Pass to another doctor | FR-DPT-09, FR-PAY-11 | only doctors of the same speciality who have a free slot at the same time; each doctor shows the fee and the difference (cheaper: refund to the patient's wallet; dearer: the patient must accept within `pass.decision_minutes`) | pick doctor; confirm (books their free slot) | F, E (none with a free slot: reschedule or cancel), P (dearer pass sent: "waiting for the patient" until accepted, declined or lapsed) | RT-26; 6 Dec CR-08 |

### 2.3 Money, profile

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| DA-41 | Earnings | FR-DPT-05, FR-PAY-10, FR-PAY-07 | pending (inside the earnings hold), available, paid, any clawback; progress of AVAILABLE balance to the minimum withdrawal | withdraw (DA-42); see statements (DA-43) | F, E, L, X, P (negative balance after a refund clawback: withdraw disabled, netted from next earnings) | whole taka; hold days = setting (RT-44) |
| DA-42 | Withdraw sheet | FR-PAY-10 | request a withdrawal; allowed only when the available balance has reached the minimum; finance pays approved requests in the next payout batch | type amount (up to available); confirm | F, V (available below minimum: "N৳ more needed"; amount above available) | single payout mechanism RT-10 |
| DA-43 | Payout statements | FR-PAY-07, FR-DPT-05 | list of payout statements; open DOC-06 | open; download | F, E, L | |
| DA-44 | Performance | FR-DPT-06 | consults, average times, ratings (if switch on) | pick period | F, E, L | Should |
| DA-45 | Credentials | FR-DOC-03, FR-DOC-08 | each credential with expiry; due / expired warning; upload renewal | upload renewal; see review status | F, P (due soon, expired: hidden from booking) | |
| DA-46 | Notifications | FR-NTF-02 | doctor notifications | open; mark read | F, E, L | |
| DA-47 | Profile and settings | FR-ACC-09, FR-FND-04, FR-ACC-13 | profile (read only BMDC fields), language, two-step, devices, quick confirm, sign out | open each | F | |
| DA-48 | Two-step on or off | FR-FND-04 | as PA-94 for doctors | turn off with current step; turn on | F, V, P (another role of the doctor is not on the list: "Required by your role") | 6 Dec CR-05: doctors and duty doctors may turn it off |
| DA-49 | Devices | FR-ACC-13 | logged-in devices | sign out one | F | |
| DA-50 | Consult feedback (doctor) | FR-NTF-06 | optional doctor feedback about a closed consult | write; send; skip | F | waits for admin approval |
| DA-51 | Offline and call service unavailable | FR-FND-07 | global: offline banner; "call service unavailable, slot held" page | retry | F (2 variants) | |
| DA-52 | Recording replay (own consult) | FR-CALL-09 | the consult's doctor may watch the recording (DR-23) | play; pause | F, L, X | stream only; view logged |
| DA-53 | App lock | FR-ACC-12 | unlock the doctor app after background with PIN or biometric | type PIN; use biometric; forgot PIN (phone code, then DA-54) | F, V (wrong PIN, N left), X (locked: verify by phone code) | CR-03 (accepted 6 Dec, JQ-05) |
| DA-54 | Set or reset PIN | FR-ACC-12 | set the app-lock PIN at first sign-in, or reset it after a phone code | type PIN twice; turn biometric on | F, V (PINs differ) | CR-03 |
| DA-55 | Allow background and autostart | FR-CALL-05, FR-NTF-01 | Android only: per-brand steps so instant offers and calls ring | open phone setting; mark done | F (per brand), P (no Google services: keep app open on duty) | RT-38 |
| DA-56 | Doctor onboarding consent | FR-ACC-06, FR-ACC-15 | doctor agrees to call recording and silent AI listening in own consults, with text version | read text; tick; continue | F, V | RT-13 lead decision; also a step of DC-02 |
| DA-57 | Spoken consent sheet | FR-ACC-07, FR-CALL-09 | only when the call joined in pending-spoken mode (booking made by a caregiver, health worker or acting-for adult and no consent row): two steps with a 2-minute timer. Step 1 "Patient agreed" starts the recorder only (no AI, consult still waiting). Step 2 the doctor asks again on the recording and taps "Confirmed": the doctor_verbal consent row is written, the consult starts and the AI listener starts | patient agreed; confirmed; patient refused | F (2 steps), P (timer running), P (refused or no confirmation in 2 minutes: recorded part deleted, end the call, consult cancelled with full refund) | `POST /consults/{id}/spoken-consent` steps agreed / confirmed / refused (05, RT-03); also a panel in DC-06 |

### 2.4 Health videos (spec review 6 Dec)

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| DA-58 | My videos | FR-EDU-02, FR-EDU-03 | own health videos with status (processing, in review, published, rejected with the reviewer's note, withdrawn) and play numbers | upload (DA-59); open; edit; withdraw (reason) | F, E (first video: what makes a good one), L, X | CR-11; a rejected video shows the note |
| DA-59 | Upload or edit a video | FR-EDU-02, FR-EDU-06, FR-EDU-04 | pick a file, title, topic, language, cover; size and length limits shown; preview of the publisher line and the disclaimer | pick file; fill; save draft; submit for review | F, V (too large, too long, no title), L (upload progress, then processing), X (upload failed: resume) | resumable upload; Wi-Fi hint for big files; editing a published video sends it back to review |

## 3. Website and patient web (WB), React via Inertia, Bangla first

Public pages: no login, no ad pixels (BR-09). Patient web: same patient rules as the app. 1440 wide and 390 mobile for key pages (marked "key").

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| WB-01 | Home landing | FR-WEB-01, FR-ADM-09, FR-WEB-07 | hero (photo), see a doctor now, how it works, services, sample doctors, perks, FAQ teaser, app download | see a doctor now; book; download app; switch language; low-data toggle | F, L | key; v0.1 D1; content from CMS |
| WB-02 | Services | FR-WEB-01, FR-SVC-01, FR-SVC-06 | consults, lab, medicine, nursing, packages | open service; book | F | CMS |
| WB-03 | How it works | FR-WEB-01 | steps, safety, recording and AI explained in plain words | book; read privacy | F | CMS |
| WB-04 | Doctors (public directory) | FR-BKG-01, FR-DOC-07 | search and filters as PA-21 | search; filter; open profile | F, E, L, X | key |
| WB-05 | Doctor public profile | FR-DOC-07, FR-NTF-06 | identity, fees, next time, approved reviews (switch) | book (sign in first) | F, L, X | |
| WB-06 | FAQ | FR-WEB-01 | questions by topic | expand; search | F | CMS |
| WB-07 | Blog list | FR-WEB-02 | posts by topic | open post; filter | F, E, L | Should |
| WB-08 | Blog post | FR-WEB-02 | article with author and date | read; share | F | |
| WB-09 | Legal page | FR-WEB-03 | terms, privacy, refund, consent texts with the Draft mark | switch language; print | F | Draft mark until replaced |
| WB-10 | For doctors | FR-DOC-01 | why join, requirements, register button | register (DC-02) | F | |
| WB-11 | Emergency help page | FR-NTF-07, FR-NTF-08, BR-10 | helplines and hospitals by upazila, public | pick upazila; call | F | red |
| WB-12 | Partner clinics and hospitals | FR-SVC-05 | public list by area | pick area | F, E | Should |
| WB-13 | Contact and complaint (public) | FR-NTF-04, FR-NTF-05 | contact details, support request, complaint start (sign in for consult complaints) | write; submit | F, V | |
| WB-14 | Sign in / sign up | FR-ACC-01, FR-FND-05 | phone and code in the browser | phone; code; resend | F, V, X | key |
| WB-15 | Sign-up consent (web) | FR-ACC-06, FR-ACC-08 | same two ticks as PA-05; re-consent variant | tick; continue | F, V | |
| WB-16 | Second step (web) | FR-FND-04, FR-ACC-13 | second step on a new browser: account PIN (always on a new browser, RT-22) | type PIN | F, V | |
| WB-17 | Patient web home | FR-WEB-04, FR-ACC-16, FR-EDU-01 | next consult, book, vault, prescriptions, person picker | each quick action; switch person | F, E, L, X | key; 6 Dec: Health videos entry (WB-30) |
| WB-18 | Book: danger check | FR-BKG-11 | as PA-24 with link to WB-11 emergency | tick sign; none of these | F | |
| WB-19 | Book: slot, form, consent and pay | FR-BKG-02, FR-BKG-07, FR-BKG-08, FR-ACC-07, FR-PAY-01, FR-BNC-04, FR-PAY-11, FR-PAY-12, FR-BNC-06 | one stepper page: type and slot, pre-visit form and voice note (browser mic), consent and price, pay | each step; back; pay | F, V, L, X | key; 6 Dec: same price lines as PA-28 (open due, loyalty, tokens rounded down) |
| WB-20 | Payment result (web) | FR-PAY-01, FR-PAY-05 | success / failed / pending | view booking; retry; receipt | F (3 variants) | |
| WB-21 | Instant queue (web) | FR-BKG-03, FR-BKG-04 | position, wait, doctor identity before call | join; leave | F, E, L | |
| WB-22 | My consults and detail (web) | FR-BKG-05, FR-WEB-04, FR-CALL-09 | list and detail with join, reschedule, cancel, prescription, recording replay | each action as PA-34 | F, E, L, X | |
| WB-23 | Browser pre-call check | FR-CALL-01, FR-CALL-08 | browser camera and mic permission, device pick, network test | allow; pick device; join | F, P (blocked by browser: help per browser) | |
| WB-24 | Web video call | FR-CALL-01, FR-CALL-02, FR-CALL-03, FR-CALL-04, FR-CALL-06, FR-CALL-07, FR-CALL-12 | same as PA-43 in a browser window | mute; camera; audio; chat; documents; end | F, P (reconnecting, audio fallback) | key |
| WB-25 | Vault (web) | FR-VLT-01, FR-VLT-02, FR-VLT-03, FR-VLT-04 | vault, timeline and upload with the reduce preview | upload; preview; confirm; share | F, E, L, X | |
| WB-26 | Prescription (web) | FR-RX-01, FR-RX-07, FR-RX-13 | prescription view, PDF, send to pharmacy with consent | download; send; order tests | F, L, X | |
| WB-27 | Account, family and settings (web) | FR-ACC-02, FR-ACC-03, FR-ACC-10, FR-ACC-11, FR-FND-04, FR-WEB-06 | profile, family, privacy, two-step, data rights, low-data mode | edit; each setting | F, V | |
| WB-28 | Notifications (web) | FR-NTF-02 | notification centre in the browser | open; mark read | F, E | |
| WB-29 | Not found and maintenance | FR-FND-07 | 404 and planned downtime pages | go home | F (2 variants) | |
| WB-30 | Health videos (patient web) | FR-EDU-01, FR-WEB-04, FR-WEB-06 | topics and video list for signed-in patients | filter topic and language; search; open (WB-31) | F, E, L, X | CR-11; signed-in only, as the app (ASSUMPTION) |
| WB-31 | Video page (patient web) | FR-EDU-01, FR-EDU-04, FR-EDU-05, FR-EDU-06 | player, publisher card with BMDC no., disclaimer line, description | play; standard / low data; report (dialog as PA-108); book this doctor | F, L, X, P (low data) | stream only |
| WB-32 | Pass to a dearer doctor (patient web) | FR-PAY-11, FR-DPT-09 | same choice as PA-109 in the browser | accept with wallet, pay now or keep as due; decline | F, V, X (time ran out) | CR-08; key |

## 4. Doctor console (DC), React via Inertia, English first, 1440x900 and 360 wide

Roles: doctor, duty doctor, duty supervisor. Same rules as the doctor app; the console is the large-screen workspace.

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| DC-01 | Sign in and second step | FR-FND-04, FR-FND-05 | doctor sign-in in the browser: phone code, then TOTP or PIN; no password | phone; code; second step | F, V, X | G2, RT-18 |
| DC-02 | Doctor registration (web) | FR-DOC-01, FR-DOC-06, FR-ACC-06 | same steps as DA-05 on a wide page, including the onboarding consent (as DA-56) | fill; upload; consent; submit | F, V, L | |
| DC-03 | Application status | FR-DOC-02 | as DA-06 | resubmit | F (4 variants) | |
| DC-04 | Dashboard and queue | FR-DPT-01, FR-DOC-03, FR-VLT-09, FR-DPT-05 | today's queue (today / instant / follow-ups / referrals), duty status, alerts, earnings tile | open consult; start call; set duty status; emergency action | F, E, L, X | v0.1 D2; live updates |
| DC-05 | Consult pre-brief | FR-AID-01, FR-BKG-07, FR-BKG-08, FR-DPT-02 | as DA-13 in two columns | play voice note; start call | F, P (AI unavailable) | |
| DC-06 | Live consultation workspace | FR-CALL-01, FR-CALL-02, FR-CALL-03, FR-CALL-06, FR-CALL-07, FR-CALL-11, FR-CALL-12, FR-AID-02, FR-AID-03, FR-DOC-07, FR-ACC-07, FR-ACC-18 | video left; transcript and prompts right; checklist strip (3 items); consent status and, in pending-spoken mode, the two-step spoken consent panel (as DA-57); chat and files tab; patient panel | mute; camera; audio; tick checklist; patient agreed / confirmed / refused; chat; share file; pin transcript line; end call (always allowed) | F, P (weak network), P (AI off), P (patient reconnecting), P (pending spoken consent) | v0.1 D3; RT-03, RT-24; 6 Dec: "AI off for this patient" badge (CR-07) |
| DC-07 | Service answer dialog | FR-CALL-04 | as DA-21 | yes; no + note | F, V | |
| DC-08 | Post-call workspace and prescription builder | FR-DPT-03, FR-AID-04, FR-AID-05, FR-AID-06, FR-AID-07, FR-RX-01, FR-RX-03, FR-RX-05, FR-RX-09, FR-RX-11, FR-RX-14, FR-DPT-04, FR-BKG-13 | SOAP draft with source lines; prescription form; AI care plan to approve; tests; follow-up; template picker | accept / edit lines; add diagnosis; add medicines; approve advice; preview; sign | F, V, P (AI unavailable) | v0.1 D4; 6 Dec: "Rx timing" picker (timing kind, minutes, dose marks) and pictogram preview per medicine, as DA-23 (CR-14) |
| DC-09 | Medicine search and rule panel | FR-RX-03, FR-RX-04, FR-RX-14 | search with rule badges and the reason a drug is refused; after the pick, the "Rx timing" picker: timing kind (before food + minutes, after food, with food, bedtime) and dose marks morning-noon-night (CR-14) | search; pick; set dose marks, timing kind and minutes; favourite (keeps the timing as the doctor's default) | F, E, P (refused), V (minutes only with before / after food; dose marks all three or none) | 6 Dec CR-14; Figma component "Rx timing" 109:2442 |
| DC-10 | Sign dialog and A4 preview | FR-RX-06, FR-RX-02, FR-RX-07 | preview then sign from the session | sign; back | F, V, X (session expired) | |
| DC-11 | Amend or cancel prescription | FR-RX-08 | as DA-30 | amend; cancel; reason | F, V | |
| DC-12 | Close without prescription | FR-DPT-03, FR-CALL-11 | as DA-29 incl. "unable to complete checklist" reason | reason; confirm | F, V | |
| DC-13 | Patient history and emergency access | FR-DPT-02, FR-FND-14 | consult-scoped history; locked items; reason dialog (duty doctor / supervisor only, patient in their case, queue or danger alert, 30 minutes, admin alerted) | open; request emergency access | F, E, V | RT-04 |
| DC-14 | Doctor-reviewed chats | FR-DPT-07, FR-AIP-06 | inbox and thread | reply; close | F, E, L | |
| DC-15 | Follow-up reports | FR-RX-12 | as DA-34 | open; reply | F, E | |
| DC-16 | Critical value alerts | FR-VLT-09 | as DA-35: call in app and record the outcome | call patient; record outcome | F, E, P (escalated) | RT-25, RT-35 |
| DC-17 | Schedule and leave | FR-DOC-04 | weekly grid, slot length, breaks, leave | edit; add leave | F, V | |
| DC-18 | My roster | FR-DOC-05 | my shifts | view | F, E | |
| DC-19 | Shift board (duty supervisor) | FR-DOC-05, FR-BKG-03 | live shift: duty doctors, statuses, queue, waits, current offer per patient | assign a waiting patient to a doctor by hand (confirm); message a doctor; open incident (DC-20) | F, E, L, X | the server offers one doctor at a time; manual assign is the supervisor's only override (RT-06) |
| DC-20 | Clinical incident entry | FR-ADM-10 | report an incident from the shift | type; severity; link consult; submit | F, V | goes to AD-29 |
| DC-21 | Emergency action on a booked consult | FR-DPT-09, FR-PAY-11 | as DA-39 and DA-40 (pass shows only doctors with a free slot at that time) | cancel; pass; reschedule | F, V, E | RT-26; 6 Dec: fee and difference per doctor; dearer pass waits for the patient, as DA-40 (CR-08) |
| DC-22 | Templates and favourites | FR-DPT-04 | as DA-32 | create; edit | F, E | |
| DC-23 | Earnings and withdrawal | FR-DPT-05, FR-PAY-10 | as DA-41 and DA-42 | withdraw | F, V, P (negative balance) | RT-10, RT-44 |
| DC-24 | Payout statements | FR-PAY-07 | as DA-43 | open DOC-06 | F, E | |
| DC-25 | Performance | FR-DPT-06 | as DA-44 with charts | pick period | F, E | |
| DC-26 | Credentials | FR-DOC-03, FR-DOC-08 | as DA-45 | upload renewal | F, P | |
| DC-27 | Recording replay (own consult) | FR-CALL-09 | as DA-52 | play | F, L, X | |
| DC-28 | Referral | FR-BKG-09 | as DA-31 | send | F, V | |
| DC-29 | Notifications | FR-NTF-02 | doctor notifications | open | F, E | |
| DC-30 | Settings | FR-ACC-09, FR-FND-04, FR-ACC-13 | profile, language, two-step, devices | edit | F, P (a role not on the list: "Required by your role") | 6 Dec CR-05 |
| DC-31 | Phone layout set (360 wide) | FR-DPT-08 | queue, doctor-reviewed chat and sign on a phone browser | same actions in one column | F (3 frames) | phone browser route; the doctor app is the main phone route |
| DC-32 | Session expired dialog | FR-RX-06, NFR-01 | staff session timeout; unsaved prescription draft kept | sign in again | F | |
| DC-33 | My videos | FR-EDU-02, FR-EDU-03 | as DA-58 on the large screen, with play numbers per video | upload (DC-34); edit; withdraw | F, E, L, X | CR-11 |
| DC-34 | Upload or edit a video | FR-EDU-02, FR-EDU-06, FR-EDU-04 | as DA-59 with drag and drop | drop file; fill; save draft; submit | F, V, L, X | resumable upload |

## 5. Admin panel (AD), React via Inertia, English first, 1440x900

One panel; the menu shows only what the signed-in role may do (FR-FND-01). Roles here: admin (super), approver (read only), operations staff, finance staff, content editor, medical lead (held by Admin now, CR-02), partner user (partner portal, same app, own small menu), health worker (assisted consults). Content editors never see health data (BR-09). Every list has search, filters, pagination and CSV/XLSX export where the role allows.

### 5.1 Common and access

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| AD-01 | Staff sign in and second step | FR-FND-04, FR-FND-05 | staff sign-in for every staff role: phone code, then TOTP or PIN; no password | phone; code; second step; lost authenticator (asks an admin reset in AD-08) | F, V, X (locked) | G2, RT-18; no "forgot password"; 6 Dec CR-05: staff never see a two-step off switch; their profile shows "Two-step: required by your role" |
| AD-02 | Session timeout dialog | NFR-01, FR-ADM-02 | staff session timeout (setting) warning, then sign-out | stay signed in; sign out | F (2 variants: warning, signed out) | |
| AD-03 | Role home and role switch | FR-FND-01, FR-FND-15 | landing per role with its menu; staff holding several roles pick one | pick role; open menu item | F (one variant per role: 8) | sample mode shows a "SAMPLE DATA" ribbon |
| AD-04 | Admin dashboard | FR-ADM-01 | consults, revenue (whole taka), queue health, complaints, open tasks | pick period; open each tile | F, E, L, X | admin |
| AD-05 | Approver dashboard | FR-ADM-01, FR-ADM-08 | the same figures read only plus reports | pick period; open report; export | F, L, X | approver (read); no edit buttons anywhere |
| AD-06 | Staff notifications | FR-NTF-02 | tasks and alerts for staff | open; mark read | F, E | |
| AD-07 | Roles and permission sets | FR-FND-01 | 15 roles as configurable permission sets | open role; tick permissions; save (confirm); duplicate role | F, L, V | admin |
| AD-08 | Staff users | FR-FND-01, FR-FND-04 | staff accounts, roles, two-step status | invite; assign role; disable (confirm); reset second step | F, E, L, X | admin; 6 Dec CR-05: two-step column shows "Required (role)" for staff and On / Off only for PAT, FAD, DOC, DUT accounts |

### 5.2 Operations staff

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| AD-09 | Patient accounts lookup | FR-ACC-14, FR-ACC-13 | find an account by phone (minimum data only, no clinical data); support check for a phone number move | search; open; start number-move support check; sign out devices | F, E, L, X | operations; every open is logged |
| AD-10 | Doctor applications queue | FR-DOC-01, FR-DOC-02 | new and resubmitted applications | open; filter by status | F, E, L, X | operations (if granted) or admin |
| AD-11 | Doctor application review | FR-DOC-02, FR-DOC-03 | checklist (BMDC number checked, degrees, documents, expiry dates entered) and decision | tick checklist; enter expiry dates; approve; reject with reason; ask for more info | F, V (reason required for reject) | |
| AD-12 | Doctors list and detail | FR-DOC-03, FR-DOC-07, FR-DOC-08 | doctors with status, credential expiry, renewals to review | open; approve renewal; block or unblock (reason); edit fees (setting link) | F, E, L, X, P (expired: hidden from booking badge) | |
| AD-13 | Specialities and departments | FR-DOC-06 | manage the list | add; rename; deactivate | F, E, V | admin |
| AD-14 | Roster builder | FR-DOC-05, FR-BKG-04 | week grid of shifts, duty doctors and the supervisor per shift | add shift; assign doctor; set supervisor; copy week; publish | F, E, V (shift without supervisor; shift overlaps that doctor's open or booked slots) | operations / admin; overlap check RT-27 |
| AD-15 | Bookings and consults | FR-BKG-12, FR-BKG-14 | all consults with status, type, label, assisted flag | filter; open detail (AD-16) | F, E, L, X | no clinical content |
| AD-16 | Consult detail (operations) | FR-CALL-10, FR-BKG-12, FR-PAY-03, FR-CALL-04 | timeline, call quality line (bitrate, drops), no-show, service answer, payment and refund links | open payment; start refund; open recording review (AD-22) | F, L | |
| AD-17 | Instant queue monitor | FR-BKG-03, FR-BKG-04 | queue length, waits, duty doctors online | open shift; contact supervisor | F, E, L | |
| AD-18 | Support inbox | FR-NTF-05, FR-DPT-09 | support chats, call-back requests, care-call tasks from doctor emergencies | open; reply; claim task; log call outcome; close | F, E, L, X | operations |
| AD-19 | Complaints | FR-NTF-04, FR-ADM-10 | complaint list and detail: assign, investigate, reply, close; escalate to incident | assign; add note; reply; set status; close with outcome; escalate | F, E, L, X, V | |
| AD-20 | Review moderation | FR-NTF-06 | patient and doctor reviews waiting for approval; public switch shown | approve; reject with reason; edit nothing | F, E, L | ratings switch default OFF |
| AD-21 | Recording requests | FR-ADM-05, FR-CALL-09 | requests for recordings older than 7 days: request, approve, deliver, close | approve; refuse with reason; deliver (secure link, time-limited); close | F, E, L | |
| AD-22 | Recording quality review | FR-CALL-09 | reason dialog with a case link (complaint, incident, quality sample, other), then stream-only player; every view logged | pick case link; type reason; play; add quality note | F, V (reason required), L, P (role limited by spec/03: audio only until a second person approves video) | admin / operations / medical lead; scope per spec/03 (RT-41) |
| AD-23 | Data rights requests | FR-ACC-11 | export, correction and deletion requests to closure | open; approve; apply correction; run deletion (confirm); close | F, E, L | deletion = delete or anonymise; finance and consent rows kept under a tombstone id; audit points to the tombstone (RT-11) |
| AD-24 | Fraud queue | FR-FND-12 | signals: many accounts per device (family group excluded from the count only), repeated refunds, coupon abuse, invite abuse | open; mark safe; block (reason) | F, E, L | coupons and invite rewards stay one per device per period even inside a family (RT-49) |

### 5.3 Medical lead (held by Admin now)

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| AD-25 | Medicine rule data | FR-ADM-03, FR-RX-03, FR-RX-04 | medicine list with O / A / B-1 / B-2 / blocked tags; versions; one import replaces the sample list | search; edit draft; import file; compare versions; publish new version (confirm) | F, E, L, X, V (import errors per line), P ("single-person publish, sample mode" flag on every version) | new version applies to new prescriptions only; RT-14 |
| AD-26 | Danger-sign list | FR-ADM-03, FR-BKG-11, FR-AIP-05 | versioned danger signs (Bangla + English) used by booking and AI | add; edit; reorder; publish version | F, V | sample list until the medical lead's |
| AD-27 | Critical value ranges | FR-VLT-09 | danger ranges for uploaded values | add; edit; publish | F, V | |
| AD-28 | Quality review of sampled consults | FR-ADM-06 | sample of consults to score | open consult; score; note | F, E, L | Should |
| AD-29 | Clinical incident log | FR-ADM-10 | report, investigate, close | new incident; assign; add findings; close | F, E, L, V | |
| AD-30 | Emergency access review | FR-FND-14 | every emergency access with its reason; admin alerted at the moment of access | open; mark reviewed (same day); flag (opens incident) | F, E, L | RT-04 |
| AD-31 | AI settings | FR-AIP-07, FR-AID-08, FR-CALL-12, FR-AID-03 | one switch per AI capability, vendor choice, AI indicator switch, AI rule text | toggle (confirm); pick vendor; edit rule text; test vendor | F, P (vendor down) | admin / medical lead only; content editors cannot edit AI rule text |

### 5.4 Admin settings and content

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| AD-32 | Settings catalogue | FR-ADM-02, FR-PAY-02, FR-BKG-05, FR-BKG-12, FR-RX-12, FR-FND-09, FR-FND-04 | every business setting in requirements section 8, grouped; history per setting | search; edit; see history | F, L | admin; 6 Dec: new groups for colour tokens, loyalty, dues and health videos; `two_step.roles_may_disable` offers only PAT, FAD, DOC, DUT; recording mode moved to AD-74, tokens to AD-72 |
| AD-33 | Setting change confirm | FR-ADM-02 | old value, new value, reason, effect note | type reason; confirm; cancel | F, V | logged |
| AD-34 | Coverage areas | FR-ADM-04 | division, district, upazila on / off | toggle; bulk import | F, E | |
| AD-35 | Helplines and hospitals | FR-NTF-07, FR-NTF-08 | helpline list and hospitals per upazila | add; edit; order | F, E, V | |
| AD-36 | Consent texts and versions | FR-ACC-06, FR-ACC-08 | consent list (max two ticks at sign-up) and consult consent; version bump forces re-consent | edit draft; preview; publish new version (confirm) | F, V | |
| AD-37 | Message templates | FR-NTF-03 | push, SMS, email templates in BN and EN | edit; preview; save | F, V | |
| AD-38 | Brand settings | FR-ADM-09 | product name, logo, colours; Bangla display name (empty = "BioHealth" in Bangla screens), colour tokens editor with contrast check, live preview of patient app, doctor app, website and PDF header (CR-12) | upload logo; set name; preview apps, PDF, site; save; edit colour tokens; preview live; see brand version history | F, V | name = "BioHealth" working; 6 Dec: one save changes every app, the site and new PDFs on next load |
| AD-39 | CMS pages | FR-ADM-07, FR-WEB-01, FR-WEB-03 | website pages and FAQ | edit; preview; publish; mark draft | F, E, V | content editor; no health data |
| AD-40 | Blog editor | FR-ADM-07, FR-WEB-02 | blog posts | write; schedule; publish | F, E, V | content editor |

### 5.5 Finance staff

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| AD-41 | Payments | FR-PAY-01, FR-PAY-08 | gateway payments (sandbox) with ledger links; wallet use shows only as a ledger movement | filter; open | F, E, L, X | whole taka; RT-45 |
| AD-42 | Refunds | FR-PAY-03 | automatic and manual refunds, full or partial, each its own ledger entry; the rule that fired; doctor clawback line | open; approve manual refund (confirm); retry failed | F, E, L | total refunded never above paid (RT-02) |
| AD-43 | Reconciliation | FR-PAY-06 | gateway report vs payments; mismatch queue | import report; open mismatch; resolve with note | F, E, L, X | |
| AD-44 | Payout batches | FR-PAY-07, FR-PAY-02 | a batch is made only from approved withdrawal requests; available balance re-checked under a lock at create and at approval; a second finance person (not the creator) approves; mark paid per item | create batch (all approved, or picked requests); review items; approve (second person, step-up); mark each item paid with bank / MFS reference or failed | F, E, L, V (a request no longer covered goes back to "requested" with a note; a failed item goes back to "approved") | `/admin/payout-batches` (05, RT-10, RT-53) |
| AD-45 | Withdrawal requests | FR-PAY-10 | doctor requests made when available balance reached the minimum; available re-checked at approval | approve (adds to next batch); reject with reason | F, E, L, V (available fell below the request) | RT-10, RT-53 |
| AD-46 | Ledger, wallet and token ledger | FR-PAY-08, FR-PAY-04, FR-BNC-06 | money ledger and token ledger with balances | filter; export | F, L | read only lines |
| AD-47 | Invoices and receipts | FR-PAY-05 | list; reissue | open DOC-02 / DOC-03; resend | F, E | |

### 5.6 Services and perks

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| AD-48 | Partners and partner users | FR-SVC-09, FR-SVC-05 | labs, pharmacies, nursing, clinics, insurer; their users | add partner; add user; disable | F, E, V | admin / operations |
| AD-49 | Service orders tracking | FR-SVC-10, FR-SVC-01, FR-SVC-03 | lab, pharmacy, nursing orders with status | filter; open; escalate | F, E, L | |
| AD-50 | Packages and plans | FR-SVC-06, FR-SVC-07 | create packages and family / corporate plans | add; edit; deactivate | F, E, V | |
| AD-51 | Insurance claims | FR-SVC-08 | claims sent to the sample insurer | open; status | F, E | Could |
| AD-52 | Perk tiers, customer types, tokens | FR-BNC-02, FR-BNC-06 | tiers, customer types, token earn rate, value, expiry | edit (via setting confirm) | F, V | 6 Dec: token value and earn rules moved to AD-72, loyalty tiers to AD-73; this screen keeps perk tiers and customer types |
| AD-53 | Coupons and invite rewards | FR-BNC-04, FR-BNC-05 | coupon rules and invite reward | add coupon; deactivate; see uses | F, E, V | 6 Dec: invite reward set in tokens with its taka value (default 6,000 = BDT 50), paid after the friend's first paid purchase (CR-04) |
| AD-54 | Bionic links | FR-BNC-01, FR-BNC-03 | linked customers (no health data shown) | search; unlink (reason) | F, E | |

### 5.7 Reports and system

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| AD-55 | Reports and exports | FR-ADM-08 | consults, money, doctors, complaints reports | pick report; filter; export CSV / XLSX | F, E, L | |
| AD-56 | Audit log | FR-FND-02, NFR-09 | who, when, what, before / after; nobody can edit | filter; open entry | F, E, L | read only for every role |
| AD-57 | Consent log | FR-ACC-15, FR-ACC-06 | consent given / withdrawn with version | filter | F, E, L | read only |
| AD-58 | Retention and deletion log | FR-FND-09 | records deleted at retention end | filter | F, E | read only |
| AD-59 | System health and backups | FR-FND-07, FR-FND-06 | web, API, call server, AI service status; last backup and last restore test | open alert; acknowledge | F, P (one service down) | admin |
| AD-60 | Sample data status | FR-FND-11, FR-FND-15 | read only: sample mode on / off, last seed time, where the 15 role logins are listed (seed file), the commands `sample:seed` and `sample:reset` to run on the server | none (read only) | F, P (not in sample mode: page says so) | no seed or reset button on the web (RT-07) |
| AD-61 | Message log | FR-ACC-01, FR-NTF-03, FR-NTF-01 | OTP codes, SMS, email and push log for testing | search by phone | F, E | test mode only |

### 5.8 Partner portal and health worker

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| AD-62 | Partner orders inbox | FR-SVC-09, FR-SVC-01, FR-SVC-03, FR-SVC-04, FR-BKG-10 | only orders sent to this partner (lab, pharmacy, nursing, clinic follow-up) | accept; decline (reason); open | F, E, L, X | partner user; minimum patient data |
| AD-63 | Partner order detail | FR-SVC-02, FR-SVC-10 | status steps; upload lab report into the patient vault | update status; upload report (reduce preview); mark delivered | F, V, L | |
| AD-64 | Health worker home | FR-BKG-14 | look up a patient by exact phone number (answer: found + name initials only); send a code to that phone; the assist session is created ONLY after the code read out by the patient or phone owner is verified; or register a new patient here (session opened as "registered here") | type phone; send code; type the code read out; pick person (holder or a dependant); register patient; end session | F, E (not found: register), V (wrong code) | health worker in the admin web app, phone-width (G8, RT-08); no patient search; phone already has an account: person added to the owner's family (RT-43); `/hw/assist-sessions`, `/verify`, `/hw/patients` (05) |
| AD-65 | Assisted booking | FR-BKG-14, FR-BKG-11, FR-ACC-07 | inside an assist session: danger check, slot, form, consult consent proved by a code to the patient's phone (or spoken consent at call start), payment | each step as WB-19 | F, V | record shows "assisted by"; consent proof RT-40 |
| AD-66 | Assisted consults | FR-BKG-14, FR-CALL-01 | my assist sessions and consults; join the call with the patient; session ends at consult close | join; open | F, E, L | scope = the assist session (RT-08) |

### 5.9 Spec review additions (6 Dec)

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| AD-67 | Video library | FR-EDU-03, FR-EDU-05, FR-EDU-01 | every health video: filter status, publisher (doctor or company), topic, language; play numbers | open; upload a company video (AD-68); unpublish (reason) | F, E, L, X | CR-11; ADM, ML, CE (company videos) |
| AD-68 | Upload company video | FR-EDU-03, FR-EDU-06 | as DA-59 with the company as publisher; publishes as soon as both versions are ready | pick file; fill; publish | F, V, L, X | |
| AD-69 | Video review queue | FR-EDU-03, FR-EDU-04 | doctor videos waiting, oldest first: player, doctor card (name, BMDC no., credential status), title, topic, language | approve; reject with a note | F, E (nothing waiting), L, X | never the uploader; the doctor is told; ASSUMPTION: approval needed while the setting is on |
| AD-70 | Video reports | FR-EDU-05 | open reports with reason and count per video | open the video; dismiss (note); unpublish (reason) | F, E, L, X | |
| AD-71 | Video topics and settings | FR-EDU-01, FR-EDU-06 | topics (bn / en, order, active) and the `videos.*` settings: approval switch, size and length limits, low-data bitrate, disclaimer text | add topic; reorder; deactivate; edit a setting (confirm with reason) | F, V | disclaimer text = ML (safety text) |
| AD-72 | Token value and earn rules | FR-PAY-12, FR-BNC-06 | `tokens.per_taka` (default 120 = BDT 1), default earn, expiry, max share of a bill; earn rules table (transaction type, consult type and mode, doctor, speciality, service, amount band, tokens per taka or fixed, priority, validity); worked example "500৳ paid = N tokens = x৳"; tiles: tokens issued, redeemed, expired, open and their taka value | edit token value (step-up; dialog shows the old and new value of all open tokens); add rule; end rule | F, E (no rules: default earn applies), V | CR-09; FIN read only |
| AD-73 | Loyalty discount tiers | FR-PAY-12 | tiers (measure: spend or paid consults, threshold, discount %, cap, applies to), window days, stack with perk tier, members per tier | add tier; edit; deactivate (step-up) | F, E, V | CR-09 |
| AD-74 | Recording mode rules | FR-CALL-09 | default mode (audio + video) and rule rows per speciality, per consult type, or both; how many upcoming consults each rule affects | add rule (mode + reason); change; remove | F, E (no rules: every consult records audio + video), V | CR-10; no presets; ADM, ML |
| AD-75 | Patient dues | FR-PAY-11 | open and settled fee-difference dues: person, booking, old and new doctor, amount, age | open the booking; waive (reason, step-up, second person above the threshold) | F, E, L, X | CR-08; FIN, ADM; OPS read |

## 6. Documents (DOC)

| id | screen | FR ids | purpose | main actions | states needed | notes |
|---|---|---|---|---|---|---|
| DOC-01 | A4 e-prescription | FR-RX-01, FR-RX-06, FR-RX-07, FR-RX-08, FR-RX-14, FR-BKG-13, FR-ADM-09 | light A4 layout: brand header, doctor name, degrees, BMDC no., contact; patient; label; diagnosis; medicines in CAPITALS; tests; Bangla advice; follow-up; signature line; QR | print; download | F (minimum: diagnosis + 1 medicine on one page), F (all sections), P (amended version mark), P (cancelled watermark) | prints only filled sections; paper size = setting; 6 Dec CR-14: under each medicine line, line pictograms (medicine per dose time, clock with minutes, meal with before / after / with), black and white, print-safe |
| DOC-02 | Payment receipt | FR-PAY-05, FR-PAY-08, FR-PAY-11, FR-PAY-12 | receipt per payment, whole taka lines | print; download | F | 6 Dec: due paid and loyalty discount lines when present |
| DOC-03 | Invoice | FR-PAY-05 | invoice for packages, plans and services | print; download | F | |
| DOC-04 | Patient data export | FR-ACC-11, FR-FND-08 | readable PDF summary plus a FHIR-shaped data file in a zip | download | F | |
| DOC-05 | QR verify page | FR-RX-06, FR-RX-08 | public page opened by the QR | none | F (4 variants: valid, amended (shows current version), cancelled, not found) | shows doctor name, BMDC no., date; no clinical content |
| DOC-06 | Doctor payout statement | FR-PAY-07, FR-DPT-05 | payout lines per paid withdrawal: consults, list fee, discount borne (per the discount setting), platform share, clawbacks, total | download | F | whole taka; RT-29 |

## 7. Coverage: every FR id to its screens

Built by script from the FR ids column of every table above, so it cannot drift from the inventory. A screen listed here carries the FR in its row. Server-side work behind each screen is in `spec/01`, `spec/03`, `spec/05`.

| FR id | screens |
|---|---|
| FR-FND-01 | AD-03, AD-07, AD-08 |
| FR-FND-02 | AD-56 |
| FR-FND-03 | server only: encryption in transit (HTTPS / WSS / SRTP) and at rest is infrastructure; no screen shows it |
| FR-FND-04 | PA-11, PA-94, DA-03, DA-47, DA-48, WB-16, WB-27, DC-01, DC-30, AD-01, AD-08, AD-32 |
| FR-FND-05 | PA-03, PA-04, DA-02, WB-14, DC-01, AD-01 |
| FR-FND-06 | AD-59 |
| FR-FND-07 | DA-51, WB-29, AD-59 |
| FR-FND-08 | DOC-04 |
| FR-FND-09 | AD-32, AD-58 |
| FR-FND-10 | server only: storage and database endpoints are configuration; moving to a Bangladesh server changes config, not screens |
| FR-FND-11 | AD-60 |
| FR-FND-12 | AD-24 |
| FR-FND-13 | server only: the versioned REST API and its OpenAPI file are a developer artefact used by every app |
| FR-FND-14 | DA-14, DA-15, DC-13, AD-30 |
| FR-FND-15 | AD-03, AD-60 |
| FR-ACC-01 | PA-03, PA-04, WB-14, AD-61 |
| FR-ACC-02 | PA-08, PA-84, PA-85, WB-27 |
| FR-ACC-03 | PA-17, PA-86, PA-87, PA-90, WB-27 |
| FR-ACC-04 | PA-17, PA-90 |
| FR-ACC-05 | PA-17, PA-26, PA-41, PA-87, PA-92, DA-17 |
| FR-ACC-06 | PA-05, PA-06, PA-96, DA-56, WB-15, DC-02, AD-36, AD-57 |
| FR-ACC-07 | PA-28, PA-50, PA-90, DA-57, WB-19, DC-06, AD-65 |
| FR-ACC-08 | PA-07, WB-15, AD-36 |
| FR-ACC-09 | PA-02, PA-93, DA-47, DC-30 |
| FR-ACC-10 | PA-53, PA-58, PA-90, PA-91, WB-27 |
| FR-ACC-11 | PA-97, WB-27, AD-23, DOC-04 |
| FR-ACC-12 | PA-09, PA-10, PA-93, DA-53, DA-54 |
| FR-ACC-13 | PA-09, PA-11, PA-95, PA-103, DA-47, DA-49, WB-16, DC-30, AD-09 |
| FR-ACC-14 | PA-98, AD-09 |
| FR-ACC-15 | PA-05, PA-07, PA-93, PA-96, DA-56, AD-57 |
| FR-ACC-16 | PA-10, PA-16, PA-86, PA-88, PA-89, PA-103, WB-17 |
| FR-ACC-17 | PA-08, PA-15, PA-84, PA-85 |
| FR-ACC-18 | PA-96, DA-13, DA-16, DC-06 |
| FR-DOC-01 | DA-05, DA-06, WB-10, DC-02, AD-10 |
| FR-DOC-02 | DA-06, DC-03, AD-10, AD-11 |
| FR-DOC-03 | DA-09, DA-45, DC-04, DC-26, AD-11, AD-12 |
| FR-DOC-04 | DA-36, DA-37, DC-17 |
| FR-DOC-05 | PA-39, DA-10, DA-38, DC-18, DC-19, AD-14 |
| FR-DOC-06 | PA-21, DA-05, DC-02, AD-13 |
| FR-DOC-07 | PA-21, PA-23, PA-40, PA-43, WB-04, WB-05, DC-06, AD-12 |
| FR-DOC-08 | DA-45, DC-26, AD-12 |
| FR-BKG-01 | PA-21, PA-22, WB-04 |
| FR-BKG-02 | PA-26, PA-32, WB-19 |
| FR-BKG-03 | PA-15, PA-39, PA-40, DA-12, WB-21, DC-19, AD-17 |
| FR-BKG-04 | PA-21, PA-23, PA-26, PA-39, DA-10, DA-37, WB-21, AD-14, AD-17 |
| FR-BKG-05 | PA-33, PA-34, PA-35, PA-36, WB-22, AD-32 |
| FR-BKG-06 | PA-15, PA-32 |
| FR-BKG-07 | PA-27, DA-13, WB-19, DC-05 |
| FR-BKG-08 | PA-13, PA-27, DA-13, WB-19, DC-05 |
| FR-BKG-09 | PA-38, DA-31, DC-28 |
| FR-BKG-10 | PA-67, AD-62 |
| FR-BKG-11 | PA-24, PA-25, WB-18, AD-26, AD-65 |
| FR-BKG-12 | PA-34, AD-15, AD-16, AD-32 |
| FR-BKG-13 | PA-26, PA-33, PA-34, PA-60, DA-11, DA-23, DC-08, DOC-01 |
| FR-BKG-14 | PA-34, DA-11, AD-15, AD-64, AD-65, AD-66 |
| FR-CALL-01 | PA-13, PA-14, PA-41, PA-43, DA-07, DA-16, WB-23, WB-24, DC-06, AD-66 |
| FR-CALL-02 | PA-13, PA-44, DA-16, WB-24, DC-06 |
| FR-CALL-03 | PA-43, PA-44, PA-47, DA-16, WB-24, DC-06 |
| FR-CALL-04 | PA-42, PA-47, PA-48, DA-20, DA-21, WB-24, DC-07, AD-16 |
| FR-CALL-05 | PA-12, PA-42, PA-104, DA-07, DA-12, DA-55 |
| FR-CALL-06 | PA-46, DA-18, WB-24, DC-06 |
| FR-CALL-07 | PA-45, DA-18, WB-24, DC-06 |
| FR-CALL-08 | PA-41, PA-49, PA-50, WB-23 |
| FR-CALL-09 | PA-34, PA-99, PA-100, DA-52, DA-57, WB-22, DC-27, AD-21, AD-22, AD-74 |
| FR-CALL-10 | AD-16 |
| FR-CALL-11 | DA-17, DA-29, DC-06, DC-12 |
| FR-CALL-12 | PA-43, DA-16, WB-24, DC-06, AD-31 |
| FR-RX-01 | PA-60, DA-23, WB-26, DC-08, DOC-01 |
| FR-RX-02 | DA-27, DC-10 |
| FR-RX-03 | DA-23, DA-24, DC-08, DC-09, AD-25 |
| FR-RX-04 | DA-24, DC-09, AD-25 |
| FR-RX-05 | DA-25, DC-08 |
| FR-RX-06 | PA-60, DA-08, DA-27, DA-28, DC-10, DC-32, DOC-01, DOC-05 |
| FR-RX-07 | PA-60, DA-26, WB-26, DC-10, DOC-01 |
| FR-RX-08 | PA-60, PA-61, DA-30, DC-11, DOC-01, DOC-05 |
| FR-RX-09 | PA-60, PA-65, DA-23, DC-08 |
| FR-RX-10 | PA-15, PA-60, PA-63, PA-64, DA-28 |
| FR-RX-11 | PA-60, DA-23, DC-08 |
| FR-RX-12 | PA-51, PA-71, DA-34, DC-15, AD-32 |
| FR-RX-13 | PA-62, WB-26 |
| FR-RX-14 | PA-60, PA-63, DA-23, DA-24, DA-26, DC-08, DC-09, DOC-01 |
| FR-VLT-01 | PA-14, PA-46, PA-55, PA-56, WB-25 |
| FR-VLT-02 | PA-53, PA-57, DA-14, WB-25 |
| FR-VLT-03 | PA-54, WB-25 |
| FR-VLT-04 | PA-27, PA-58, PA-59, DA-13, WB-25 |
| FR-VLT-05 | PA-10, PA-19, PA-53 |
| FR-VLT-06 | PA-74 |
| FR-VLT-07 | PA-57, PA-72 |
| FR-VLT-08 | PA-73 |
| FR-VLT-09 | DA-09, DA-35, DC-04, DC-16, AD-27 |
| FR-PAY-01 | PA-28, PA-30, PA-31, PA-76, WB-19, WB-20, AD-41 |
| FR-PAY-02 | AD-32, AD-44 |
| FR-PAY-03 | PA-31, PA-36, PA-48, PA-51, PA-82, AD-16, AD-42 |
| FR-PAY-04 | PA-28, PA-37, PA-82, PA-109, AD-46 |
| FR-PAY-05 | PA-31, PA-34, PA-82, PA-83, WB-20, AD-47, DOC-02, DOC-03 |
| FR-PAY-06 | AD-43 |
| FR-PAY-07 | DA-41, DA-43, DC-24, AD-44, DOC-06 |
| FR-PAY-08 | PA-28, AD-41, AD-46, DOC-02 |
| FR-PAY-09 | PA-30 |
| FR-PAY-10 | DA-41, DA-42, DC-23, AD-45 |
| FR-PAY-11 | PA-28, PA-37, PA-82, PA-109, DA-40, WB-19, WB-32, DC-21, AD-75, DOC-02 |
| FR-PAY-12 | PA-28, PA-29, PA-79, WB-19, AD-72, AD-73, DOC-02 |
| FR-NTF-01 | PA-12, PA-18, PA-64, PA-93, PA-104, DA-07, DA-55, AD-61 |
| FR-NTF-02 | PA-18, DA-46, WB-28, DC-29, AD-06 |
| FR-NTF-03 | AD-37, AD-61 |
| FR-NTF-04 | PA-34, PA-101, WB-13, AD-19 |
| FR-NTF-05 | PA-102, WB-13, AD-18 |
| FR-NTF-06 | PA-23, PA-33, PA-52, DA-50, WB-05, AD-20 |
| FR-NTF-07 | PA-15, PA-25, WB-11, AD-35 |
| FR-NTF-08 | PA-25, WB-11, AD-35 |
| FR-DPT-01 | DA-09, DA-11, DC-04 |
| FR-DPT-02 | DA-13, DA-14, DC-05, DC-13 |
| FR-DPT-03 | PA-51, DA-22, DA-29, DC-08, DC-12 |
| FR-DPT-04 | DA-23, DA-32, DC-08, DC-22 |
| FR-DPT-05 | DA-09, DA-41, DA-43, DC-04, DC-23, DOC-06 |
| FR-DPT-06 | DA-44, DC-25 |
| FR-DPT-07 | PA-77, DA-33, DC-14 |
| FR-DPT-08 | DC-31 |
| FR-DPT-09 | PA-37, PA-109, DA-39, DA-40, WB-32, DC-21, AD-18 |
| FR-ADM-01 | AD-04, AD-05 |
| FR-ADM-02 | AD-02, AD-32, AD-33 |
| FR-ADM-03 | AD-25, AD-26 |
| FR-ADM-04 | PA-08, PA-20, AD-34 |
| FR-ADM-05 | PA-99, AD-21 |
| FR-ADM-06 | AD-28 |
| FR-ADM-07 | AD-39, AD-40 |
| FR-ADM-08 | AD-05, AD-55 |
| FR-ADM-09 | PA-01, WB-01, AD-38, DOC-01 |
| FR-ADM-10 | DC-20, AD-19, AD-29 |
| FR-AID-01 | DA-13, DC-05 |
| FR-AID-02 | DA-16, DA-19, DC-06 |
| FR-AID-03 | DA-16, DA-19, DC-06, AD-31 |
| FR-AID-04 | DA-22, DA-23, DC-08 |
| FR-AID-05 | DA-23, DC-08 |
| FR-AID-06 | DA-22, DC-08 |
| FR-AID-07 | DA-22, DC-08 |
| FR-AID-08 | AD-31 |
| FR-AIP-01 | PA-75 |
| FR-AIP-02 | PA-75 |
| FR-AIP-03 | PA-75 |
| FR-AIP-04 | PA-60, PA-75 |
| FR-AIP-05 | PA-25, PA-75, AD-26 |
| FR-AIP-06 | PA-76, PA-77, DA-33, DC-14 |
| FR-AIP-07 | PA-75, AD-31 |
| FR-SVC-01 | PA-65, PA-70, PA-78, WB-02, AD-49, AD-62 |
| FR-SVC-02 | AD-63 |
| FR-SVC-03 | PA-62, PA-70, PA-78, AD-49, AD-62 |
| FR-SVC-04 | PA-66, PA-70, PA-78, AD-62 |
| FR-SVC-05 | PA-67, PA-78, WB-12, AD-48 |
| FR-SVC-06 | PA-68, PA-70, PA-78, WB-02, AD-50 |
| FR-SVC-07 | PA-68, PA-78, AD-50 |
| FR-SVC-08 | PA-69, PA-78, AD-51 |
| FR-SVC-09 | AD-48, AD-62 |
| FR-SVC-10 | AD-49, AD-63 |
| FR-BNC-01 | PA-80, AD-54 |
| FR-BNC-02 | PA-15, PA-28, PA-29, PA-79, AD-52 |
| FR-BNC-03 | PA-80, AD-54 |
| FR-BNC-04 | PA-28, PA-29, PA-79, WB-19, AD-53 |
| FR-BNC-05 | PA-79, PA-81, AD-53 |
| FR-BNC-06 | PA-28, PA-29, PA-79, WB-19, AD-46, AD-52, AD-72 |
| FR-EDU-01 | PA-15, PA-105, PA-106, PA-107, WB-17, WB-30, WB-31, AD-67, AD-71 |
| FR-EDU-02 | DA-58, DA-59, DC-33, DC-34 |
| FR-EDU-03 | DA-58, DC-33, AD-67, AD-68, AD-69 |
| FR-EDU-04 | PA-107, DA-59, WB-31, DC-34, AD-69 |
| FR-EDU-05 | PA-107, PA-108, WB-31, AD-67, AD-70 |
| FR-EDU-06 | PA-107, DA-59, WB-31, DC-34, AD-68, AD-71 |
| FR-WEB-01 | WB-01, WB-02, WB-03, WB-06, AD-39 |
| FR-WEB-02 | WB-07, WB-08, AD-40 |
| FR-WEB-03 | PA-06, WB-09, AD-39 |
| FR-WEB-04 | WB-17, WB-22, WB-30 |
| FR-WEB-05 | PA-01 |
| FR-WEB-06 | PA-15, PA-19, PA-93, PA-105, WB-27, WB-30 |
| FR-WEB-07 | PA-02, PA-93, WB-01 |
| FR-WEB-08 | DA-01, DA-02, DA-04 |

Result: 171 of 174 FR ids are on at least one screen; 3 are server only with a reason; 0 missing.

## 8. Counts per surface

| surface | prefix | screens | Figma page |
|---|---|---|---|
| Patient app | PA | 109 | 04 Patient App |
| Doctor app | DA | 59 | 05 Doctor App |
| Website + patient web | WB | 32 | 06 Website |
| Doctor console | DC | 34 | 07 Doctor Console |
| Admin panel | AD | 75 | 08 Admin |
| Documents | DOC | 6 | 09 Documents |
| **Total** | | **315** | |

Frames to draw are more than the screen count: each list or data screen adds a compact E / L / X row, forms add V, and rows marked "variants" add one frame per variant (for example PA-42 Android and iOS, DOC-05 four results).

## 9. Gaps for the lead

Found while drawing every screen. requirements.md is NOT changed. **All G1 to G20 were closed by the lead on 5 Dec (DESIGN-PLAN section 9); the screens follow those decisions. G1 is refined by RT-22 and G4 by RT-42 (section 10).** Settings named in G5 to G7 now exist in `spec/08` (`queue.instant.max_wait_minutes`, `queue.instant.accept_seconds`, `doctor_chat.fee_taka`, `calls.invite_code.expiry_minutes`).

| # | Gap or contradiction | FR ids | What the screens assume now | Who should close it · status |
|---|---|---|---|---|
| G1 | Patient second step is not defined. The first factor is the phone code; FR-ACC-13 says a new device needs "code + PIN"; FR-FND-04 says the user may turn two-step off. These two conflict when two-step is off. | FR-FND-04, FR-ACC-13 | Second step = the account PIN (same PIN as app lock). Two-step off = phone code only, also on a new device. | A2 (`spec/03`) + Joy · CLOSED by lead 5 Dec |
| G2 | Sign-in method for doctors and staff (password, phone code, authenticator) is not stated. | FR-FND-04, FR-WEB-08 | Drawn as phone + one-time code, then second step (DA-02, DC-01, AD-01). | A2 · CLOSED by lead 5 Dec |
| G3 | Forgotten app-lock PIN recovery is not stated. | FR-ACC-12 | Re-verify by phone code, then set a new PIN (PA-10). | A2 · CLOSED by lead 5 Dec |
| G4 | What happens when a patient withdraws the REQUIRED consent (tick 1) is not stated. | FR-ACC-06, FR-ACC-15, FR-ACC-11 | Withdrawing tick 1 opens the account close / deletion request (PA-96 to PA-97); tick 2 can be withdrawn freely. | lead + Joy · CLOSED by lead 5 Dec |
| G5 | Instant GP: pay before joining the queue or after a doctor is assigned? And what if no doctor takes the patient? | FR-BKG-03, FR-PAY-03 | Pay before joining (PA-28 then PA-39); automatic refund if no doctor within a max wait. Needs a new setting "instant queue max wait before refund". | A1 (`spec/08`) · CLOSED by lead 5 Dec |
| G6 | "Send to duty doctor" from the AI chat: free or a fee? | FR-AIP-06, BR-08 | Fee from a setting (can be 0); PA-76 shows the price if above 0. Needs setting "doctor-reviewed chat fee". | A1 · CLOSED by lead 5 Dec |
| G7 | Settings the screens need that are not in the section 8 catalogue: instant assignment accept timer, voice note max length, call invite code expiry, share window presets, reminder snooze minutes, doctor-reviewed chat fee, instant queue max wait. | FR-ADM-02 | Drawn as setting-driven values in AD-32. | A1 · CLOSED by lead 5 Dec |
| G8 | Where the health worker works is not stated (field staff may only have a phone). | FR-BKG-14 | Admin panel web pages AD-64 to AD-66, responsive to phone width. Option later: a health-worker mode in the doctor app. | lead · CLOSED by lead 5 Dec |
| G9 | Partner user portal location not stated. | FR-SVC-09 | Inside the admin web app with its own small menu (AD-62, AD-63). | A1 (architecture) · CLOSED by lead 5 Dec |
| G10 | Patient web scope: FR-WEB-04 names booking and calls only. AI helper, services, perks, recordings list, complaints are drawn app-only. | FR-WEB-04 | Web = booking, queue, calls, consults, vault, prescription, account, notifications. | Joy (cut or add) · CLOSED by lead 5 Dec |
| G11 | Phone-number move when the old SIM is lost: "support check" evidence is not defined. | FR-ACC-14 | PA-98 "I lost my old number" opens a support check task in AD-09; the evidence list is TBD. | A2 + operations · CLOSED by lead 5 Dec |
| G12 | Leaving or removing a family adult: who keeps the dependants? | FR-ACC-16, FR-ACC-03 | Dependants stay with the group; the last adult cannot leave while dependants remain. | lead · CLOSED by lead 5 Dec |
| G13 | Doctor's optional consult feedback (FR-NTF-06): about the patient, the call, or the service? Who sees it? | FR-NTF-06 | Free text about the consult and service, internal only after admin approval (DA-50, AD-20). | Joy · CLOSED by lead 5 Dec |
| G14 | Doctor performance "ratings if on": same switch as public ratings or a separate one? | FR-DPT-06, FR-NTF-06 | Same ratings switch (default OFF). | A1 · CLOSED by lead 5 Dec |
| G15 | Who may replay a dependant's consult recording? | FR-CALL-09 | The family adults who manage the dependant, inside the 7 days. | A2 · CLOSED by lead 5 Dec |
| G16 | App lock in the DOCTOR app is not required, but the doctor app shows health data. | FR-ACC-12, FR-WEB-08 | Not drawn yet; recommend the same PIN / biometric lock (would add 2 DA screens). | lead · CLOSED by lead 5 Dec |
| G17 | Invoice vs receipt: when each is issued is not stated. | FR-PAY-05 | Receipt for every payment (DOC-02); invoice for packages, plans and service orders (DOC-03). | A1 · CLOSED by lead 5 Dec |
| G18 | Prescription PDF language of labels (patient reads Bangla, doctor writes English). | FR-RX-01, DR-22 | Section labels bilingual (EN / BN), drug names CAPITALS, advice Bangla. | lead · CLOSED by lead 5 Dec |
| G19 | Medicine rule "B follow-up rules" (B-1 / B-2) are named in test data but their exact behaviour on screen is not defined. | FR-RX-03 | DA-24 shows a B badge with the rule reason text from the rule data; refuse or warn per the rule data. | A1 / medical lead data · CLOSED by lead 5 Dec |
| G20 | Queue for patients outside coverage: FR-ADM-04 says "booking outside coverage shows a message", but the danger-sign emergency screen must still work everywhere. | FR-ADM-04, BR-10 | Emergency help (PA-25) is shown regardless of coverage; only booking is stopped (PA-20). | lead (confirm) · CLOSED by lead 5 Dec |

## 10. Red-team fixes (round 2)

Source: `spec/RED-TEAM-0001.md` (53 findings) and the lead decisions in `DESIGN-PLAN-0001.md` sections 9 and 10. Screen ids are stable; new ids only added at the end of each surface. Findings that live only in other agents' files (tables, endpoints, channels, settings, AI text) are not listed here.

| RT id | what changed | where |
|---|---|---|
| G1 / G2 / RT-18 | Patient: phone code, then account PIN or biometric. Doctors and staff: phone code, then TOTP or PIN; no password, no "forgot password", never a second SMS code | PA-11, DA-02, DA-03, DC-01, AD-01, FL-02, FL-04, FL-54 |
| RT-03 | Caregiver sharing item "consult on my behalf" lets the caregiver give the consult consent; without a consent row the doctor asks aloud and records spoken consent at call start (checklist item) | PA-28, PA-90, DA-16, DA-17, DC-06, FL-05, FL-09 |
| RT-04 | Emergency access only for a duty doctor / duty supervisor, patient in their open case, queue or danger alert; 30 minutes; admin alerted at once; patient told afterwards; same-day review | DA-14, DA-15, DC-13, AD-30, FL-36 |
| RT-05 | CLOSED 6 Dec by CR-05: only patients, family adults, doctors and duty doctors may turn two-step off; everyone else sees "Required by your role" | PA-94, DA-48, DC-30, AD-01, AD-08, FL-04 |
| RT-06 | One instant-queue model: the server offers each patient to ONE free duty doctor for `queue.instant.accept_seconds`, then the next; supervisor manual assign is the only override | DA-12, DC-19, FL-06 |
| RT-07 | Seed and reset are server commands only (`sample:seed`, `sample:reset`), refused outside sample mode; AD-60 is a read-only "Sample data status" page with no reset button | AD-60, FL-46 |
| RT-08 | Health worker in the admin web app (phone width): exact-phone lookup returns only found + initials; a code read out by the patient opens an assist session that ends at consult close | AD-64, AD-65, AD-66, FL-37 |
| RT-09 | Late valid payment: re-take the slot if still free, else full automatic refund + one-tap rebook | PA-31 (4th variant), FL-05 step 9b |
| RT-10 / RT-53 | One payout mechanism: withdrawal request (available >= minimum) > finance approval (re-check) > payout batch of approved requests (re-check) > paid | DA-41, DA-42, DC-23, AD-44 (renamed "Payout batches"), AD-45, FL-27 |
| RT-11 | Deletion = delete or anonymise; finance and consent rows kept under a tombstone id; plain-words text for the patient | PA-97, AD-23, FL-31 |
| RT-13 | Doctor onboarding consent to recording and silent AI listening | new DA-56, DA-05, DC-02, FL-23 |
| RT-14 | "Single-person publish, sample mode" flag on every rule-data version | AD-25, FL-34 |
| RT-16 | Invite reward after the friend's first paid purchase (CR-04, accepted 6 Dec) | PA-81, FL-29 |
| RT-21 / G16 | Doctor app lock, CR-03 (accepted 6 Dec) | new DA-53 App lock, DA-54 Set or reset PIN, FL-54 |
| RT-22 | A new device always asks the account PIN, even with two-step off; two-step off only skips the PIN on known devices (keeps FR-ACC-13 whole; confirmed 6 Dec, JQ-02) | PA-11, PA-94, WB-16, FL-02 |
| RT-23 | Medicine explainer ON in the test build (CR-06); the switch-off state (polite refusal + doctor link) stays drawn | PA-75, PA-60, FL-30 |
| RT-24 | Ending the call is always allowed; closing the consult needs the checklist or an "unable to complete" reason | DA-16, DA-17, DA-29, DC-06, DC-12, FL-09, FL-11, FL-12 |
| RT-25 | "Call patient" from a critical alert creates a free alert follow-up consult; patient consents on the ring screen (needs the endpoint in 05: A2) | DA-35, DC-16, FL-44 |
| RT-26 | Pass shows only doctors with a free slot at that time and books it through the no-double-booking rule | DA-40, DC-21, FL-25 |
| RT-27 | Roster publish refused when a shift overlaps the doctor's open or booked slots | AD-14, FL-24 |
| RT-29 | Payout statement shows list fee, discount borne (per setting), platform share, clawbacks | DOC-06 |
| RT-30 | An adult may be in several family groups (group switch); a dependant in exactly one | PA-86, PA-88, FL-03 |
| RT-31 | Consult row created "pending payment" with the booking; the consent tick is saved to it | PA-28, FL-05 |
| RT-32 / RT-33 | A rule uses video seconds actually held; B-2 accepts a doctor-verified prior prescription from the vault | DA-24, FL-12 |
| RT-35 | Critical alert escalation: no shift or no acknowledgement in time = patient sees emergency text + operations alerted | DA-35, DC-16, FL-44 |
| RT-36 | Medicine reminders ring in quiet hours unless the user turns that off per reminder | PA-63, FL-16 |
| RT-37 | iOS instant offer is a real CallKit call, answer = accept | DA-12, FL-06 |
| RT-38 | Per-brand background / autostart setup and SMS fallback for missed calls | new PA-104, new DA-55, PA-42, section 0 rules, FL-01, FL-09, FL-10 |
| RT-39 | Offline cache encrypted (Keystore / Keychain key), opened only after the app lock; offline unlock is a local hardware-backed check | PA-10, PA-19 |
| RT-40 | Assisted-consult consent proved by a code to the patient's phone, or spoken consent at call start | AD-65, FL-37 |
| RT-41 | Staff recording view needs a case link (complaint, incident, quality sample, other) + reason; audio-only / second approval as spec/03 sets | AD-22, FL-32 |
| RT-42 | AI listening can be withdrawn alone (service continues), CR-07 / FR-ACC-18; full tick 1 withdrawal = close request | PA-96, DA-13, DA-16, DC-06, FL-31, FL-43, FL-60 |
| RT-43 | Patient without own phone = dependant of the phone owner's family; move at 16 merges into an existing account | AD-64, PA-92, FL-37, FL-41 |
| RT-44 | Earnings pending during the hold days, then available | DA-41, FL-27 |
| RT-45 | Payments list shows gateway payments only; wallet use is a ledger movement | AD-41 |
| RT-46 | Danger check described as screening, not triage | PA-24 |
| RT-47 | Pay step before "send to duty doctor" when `doctor_chat.fee_taka` is above 0 | PA-76, FL-30 |
| RT-49 | Coupons and invite rewards stay one per device per period inside a family | AD-24, FL-03, FL-29 |
| RT-51 | Closed gaps marked closed; stale "Gap G5 / G11" text replaced with setting keys and spec/03 6.4 | section 9, FL-06, FL-38 |
| RT-02 | Partial refunds, each its own entry; doctor clawback; never above paid | PA-36, AD-42, FL-26 |
| Low note (AI rule text) | Only admin / medical lead may edit AI rule text, not the content editor | AD-31 |

Open for the lead (not decided by me): RT-17 (one phone with several roles, for example a doctor who is also a patient) decides whether DA-04 "wrong app" stays a hard refusal. RT-22, RT-42 and RT-16 were confirmed by Joy on 6 Dec (JQ-02, CR-07, CR-04); RT-25 has its endpoint in 05.

### Round 3 (alignment with the finished spec/03 and spec/05)

| item | what changed | where |
|---|---|---|
| RT-15 channels | 04 and 06 name realtime channels only as listed in 05 section 5 (for example `private-doctors.{doctor_id}` `queue.offer`, `private-consults.{consult_id}`, `presence-duty-shifts.{duty_shift_id}`, `private-ops`, `private-finance`, `private-governance`); no old names used | 04 intro + FL-06, FL-27, FL-36, FL-44 |
| RT-18 | No password field and no "forgot password" on any screen; staff and doctors = phone code, then TOTP or PIN | DA-02, DA-03, DC-01, AD-01 (checked) |
| RT-03 spoken consent | Two steps: "Agreed" starts the recorder only; "Confirmed" on the recording writes the doctor_verbal consent, starts the consult and the AI listener; refused or no confirmation in 2 minutes = recorded part deleted, call ended, full refund. Only for bookings made by a caregiver, health worker or acting-for adult; otherwise the join is refused until the patient ticks in the app | new DA-57 Spoken consent sheet, DA-16, DC-06, PA-43, PA-51, FL-09 |
| checklist | Consent removed from the in-call checklist (3 items only) | DA-17, FL-11 |
| RT-08 / RT-40 | Assist session exists only after the patient's (or phone owner's) code is verified, or when the patient is registered here | AD-64, FL-37 |
| RT-47 | Doctor chat case "awaiting payment" with pay step `POST /doctor-chats/{id}/checkout`; paid = waiting; unpaid = expired | PA-76, PA-77, FL-30 |
| RT-25 / RT-35 | Critical alert: `/duty/critical-alerts/{id}/call` (free follow-up consult, patient consents on the ring screen) and `/outcome` (called in app, phoned outside, not reached, advised emergency, booked doctor); not reached keeps it open and escalates | DA-35, DC-16, FL-44 |
| RT-10 | Payout batches on `/admin/payout-batches`: second-person approval, per-item paid or failed | AD-44, FL-27 |
| RT-13 | "This call is recorded" note for everyone at call start; invitees tick the call terms | PA-43, PA-50 |
| RT-39 | List of items cached offline (encrypted) | PA-19 |

## 11. Changes from the spec review 6 Dec

Joy's answers of 6 Dec (JQ-01..14) and the new CRs (CR-03..CR-14) in requirements.md section 12. Figma pages: 04 Patient App, 05 Doctor App, 06 Website, 07 Doctor Console, 08 Admin, 09 Documents.

### 11.1 New screens (21)

| page | id | screen | purpose |
|---|---|---|---|
| 04 | PA-105 | Health videos home | topics, featured, new, continue watching (CR-11) |
| 04 | PA-106 | Video topic list | videos of one topic (CR-11) |
| 04 | PA-107 | Video player | publisher card with BMDC no. or company, disclaimer line, low-data switch, report, book this doctor (CR-11) |
| 04 | PA-108 | Report a video | reason + note (CR-11) |
| 04 | PA-109 | Pass to a dearer doctor: your choice | accept (wallet, pay now or due) or decline, with a countdown (CR-08) |
| 05 | DA-58 | My videos | own videos and their review status (CR-11) |
| 05 | DA-59 | Upload or edit a video | file, title, topic, language, cover; submit for review (CR-11) |
| 06 | WB-30 | Health videos (patient web) | topics and list for signed-in patients (CR-11) |
| 06 | WB-31 | Video page (patient web) | player, publisher card, disclaimer, report (CR-11) |
| 06 | WB-32 | Pass to a dearer doctor (patient web) | same choice as PA-109 (CR-08) |
| 07 | DC-33 | My videos | as DA-58 (CR-11) |
| 07 | DC-34 | Upload or edit a video | as DA-59 with drag and drop (CR-11) |
| 08 | AD-67 | Video library | all videos, filters, unpublish (CR-11) |
| 08 | AD-68 | Upload company video | publishes when ready (CR-11) |
| 08 | AD-69 | Video review queue | approve or reject doctor videos (CR-11, ASSUMPTION) |
| 08 | AD-70 | Video reports | dismiss or unpublish (CR-11) |
| 08 | AD-71 | Video topics and settings | topics and `videos.*` settings (CR-11) |
| 08 | AD-72 | Token value and earn rules | token value, earn rules, outstanding token value tiles (CR-09) |
| 08 | AD-73 | Loyalty discount tiers | usage tiers (CR-09) |
| 08 | AD-74 | Recording mode rules | default audio + video, rules per speciality and consult type, no presets (CR-10) |
| 08 | AD-75 | Patient dues | open and settled dues, waive with reason (CR-08) |

### 11.2 Changed screens

| page | id | what changes |
|---|---|---|
| 04 | PA-15 | Health videos card (CR-11) |
| 04 | PA-28 | open due line, loyalty discount line, tokens "N tokens = x৳, M kept" (CR-08, CR-09) |
| 04 | PA-29 | tokens in whole-taka steps; loyalty tier beside the perk tier (CR-09) |
| 04 | PA-37 | variants: passed to a cheaper doctor ("x৳ added to your wallet"), passed to a dearer doctor (opens PA-109) (CR-08) |
| 04 | PA-60 | timing pictograms under each medicine (CR-14); "What is this medicine for?" (CR-06) |
| 04 | PA-63 | reminders from the doctor's timing, same pictograms (CR-14) |
| 04 | PA-75 | medicine explainer ON state (CR-06) |
| 04 | PA-79 | token value and loyalty tier card (CR-09) |
| 04 | PA-81 | reward after the friend's first paid purchase (CR-04) |
| 04 | PA-82 | dues section, fee-difference credits (CR-08) |
| 04 | PA-94 | "Required by your role" state (CR-05) |
| 04 | PA-96 | withdraw AI listening alone (CR-07, FR-ACC-18) |
| 05 | DA-13, DA-16 | "AI off for this patient" badge (CR-07) |
| 05 | DA-23 | "Rx timing" picker per medicine: timing kind (before food + minutes, after food, with food, bedtime) and dose marks morning-noon-night, pictogram preview (CR-14) |
| 05 | DA-24 | "Rx timing" picker after the medicine pick (CR-14) |
| 05 | DA-26 | preview shows the pictograms (CR-14) |
| 05 | DA-40 | fee and difference per doctor; dearer pass waits for the patient (CR-08) |
| 05 | DA-48 | "Required by your role" state (CR-05) |
| 05 | DA-53, DA-54 | doctor app lock is CR-03 (accepted) |
| 06 | WB-17 | Health videos entry (CR-11) |
| 06 | WB-19 | due, loyalty and token lines as PA-28 (CR-08, CR-09) |
| 07 | DC-06 | "AI off for this patient" badge (CR-07) |
| 07 | DC-08 | "Rx timing" picker and pictogram preview (CR-14) |
| 07 | DC-09 | "Rx timing" picker after the medicine pick; a favourite keeps the timing (CR-14) |
| 07 | DC-21 | fee and difference per doctor (CR-08) |
| 07 | DC-30 | "Required by your role" state (CR-05) |
| 08 | AD-01, AD-08 | staff show "Two-step: required by your role" (CR-05) |
| 08 | AD-32 | new setting groups; recording mode moved to AD-74, tokens to AD-72 (CR-05, CR-09, CR-10, CR-11, CR-12) |
| 08 | AD-38 | Bangla name, colour tokens with contrast check, live preview, brand version (CR-12) |
| 08 | AD-52 | tokens and loyalty moved out to AD-72 and AD-73 (CR-09) |
| 08 | AD-53 | invite reward in tokens, after the first paid purchase (CR-04) |
| 09 | DOC-01 | timing pictograms in black and white (CR-14) |
| 09 | DOC-02 | due paid and loyalty discount lines (CR-08, CR-09) |
| all | all | money on screens = amount first, then the taka sign, no space: "500৳" (Joy, 6 Dec) |

The Figma component for CR-14 is "Rx timing" (node 109:2442, page 03; variants Before food, After food, With food, Bedtime, Dose marks; props Minutes, Morning, Noon, Night, Show label, Show English). Build order (CR-13): website and patient web, then patient app, then doctor app.

## 12. CR-15 (9 Dec): site map and sidebar

- New Figma page `11 Site Map`: every screen in this file, one card per section ("Surface - Area"), each screen with its state letters and its sheets and dialogs; built from this file, so this file stays the source of truth (a screen added here is added there).
- Global component `Sidebar` (page 03): 3 levels (group > item > sub-item); variants expanded (240 wide) and rail (72 wide, icons, tooltip on hover); each group folds; the open/closed state is saved per user; only items the role may open are shown (AD-03); the active item and its parents are highlighted; keyboard: Tab through items, Enter or Space opens a group; at 360 wide it becomes a drawer behind a menu button.
- Used by: admin panel (all AD screens after sign-in), doctor console (all DC screens after sign-in), signed-in patient web (WB account area). Not used by: public website pages (top menu) or the phone apps (bottom tabs).
- Built in WP-06 (layouts).

