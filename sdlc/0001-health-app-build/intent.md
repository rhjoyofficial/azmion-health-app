# Intent: Azmion health app (working name BioHealth): build every feature on test data

- Change folder: `sdlc/0001-health-app-build/` · Tier: T2 (health data, money, logins) · Stage: 1b Plan, ACCEPTED 5 Dec (next: 2 Design) · Product owner: Joy
- Originator: Azmion / Bor de Guna management, through Joy · chat + his notes 3 Dec 2026, direction changed 5 Dec 2026
- Written by: Claude, from Joy's words (notes, 54 answers of 3 Dec, chat of 5 Dec, intent review form 5 Dec 14:47 Dhaka)
- Status: ACCEPTED with changes, 5 Dec 2026

## Problem
Patients in Bangladesh (first area Barguna) cannot reliably see a doctor online. The local apps' top complaints (research R3) are: paid and the doctor never came, slow refunds, dropped calls, upload limits, unreachable support. The company wants its own telemedicine product: video/audio consults, e-prescription, a family health record, services, Bionic perks and two AIs (a doctor co-pilot and a patient helper). Nothing is built yet. Today 15+ planning files overlap and none is the single record.

## Proposed outcome
Joy, 5 Dec: "1st priority with all features build it, then test it, when all complete then we will be concern about where to deploy, where to keep, how to." Done = the website, doctor console, admin, the patient app and the separate doctor app, each on Android AND iPhone (Flutter, one shared codebase), run every accepted feature end to end on TEST data, each one tested and shown in a demo. Order (his word 5 Dec): patient app first, then the doctor app, then both are tested together.

## Affected users and systems
- Users / roles: patient, family member / dependant, caregiver, doctor, duty doctor, health worker, admin, approver (Dr. Chowdhury Md Moin); sample pharmacy, lab, nursing and Bionic shop.
- Devices for building and testing (his word): Android phone, iPhone, this Windows PC, a Mac (iOS builds); emulators allowed.
- Systems: all new. Laravel + PostgreSQL, React via Inertia, Flutter, LiveKit, a small Python AI service, SSLCommerz sandbox, Figma ZwupI8SFRsgTUa8nXdtSSp.

## Constraints
- D1 (authority): AI listens silently, consent at registration only; in-call indicator = a switch, off by default.
- Every AI capability has its own switch. The legal shape (BMDC 7.4) is the company's choice; the system allows either.
- Stack fixed by his J1/J2. Every business value is an admin setting (K2 rule). I never decide legal or price questions.
- Test data only: sample medicines, sample danger signs, BMDC numbers marked "Sample". Bangla + English, Latin digits.
- Health data never feeds marketing; no ad pixels. Deployment and hosting are run by the team by hand, when and how they decide; I do no deploy or hosting work. I never type secrets.
- Code: private GitHub repo on Joy's account (rhjoyofficial, student pack); Alhaz is a collaborator with full access; I pull (sync) before every work session.

## Success measure
Every kept feature has a passing test and a demo. One full journey (sign up > book > call > prescription > record > sandbox payment > reminder) works on a real Android phone, a real iPhone and in a browser. Every module closes with a fresh-context verifier report and 0 open Important findings.

## Out of scope
Deployment and hosting, the Bangladesh server, real doctors and patients, licences and legal, store accounts, prices, the final name, publishing the case study. (Parked by his 5 Dec word; files kept. His intent-review word: the team manages these by hand; I skip that work.)

## Risks seen now
1. About 160 features before any real use = months without user feedback. Fix: a demo per module; he may cut at any module gate.
2. Live Bangla speech-to-text may be too weak for the doctor AI. Fix: after-call drafts first; acted test calls early.
3. A later legal answer (BMDC 7.4, data law 2026, DGDA) may force AI or pharmacy changes. Fix: switches and settings, not hard-coded rules.

## Assumptions
- ASSUMPTION: no link to the live ERP or live shops; a sample shop stands in. If wrong: an integration module is added.
- Testing on real Android and iOS phones plus emulators (his word). ASSUMPTION: the Android emulator on this PC needs BIOS virtualization turned on (off today); until then the real Android phone over USB is used. iOS builds and the iOS simulator run on the Mac.

## Open questions
1. The 3 Dec answer A5 promised "phase 1 with some features ... under this month". Does "all features first" replace it? · who answers: Joy (+ Dr. Moin) · default: yes, no December release, module demos instead. → ANSWER: default.
2. Must Dr. Moin OK this intent, or only the spec? · Joy · default: Joy's OK is enough for test-data building; Dr. Moin sees the spec. → ANSWER: default.
3. Who writes the code? · Joy · default: Claude writes the backend, web, doctor console and admin; Alhaz writes Flutter (patient app + doctor app, one shared codebase); Rahul reviews design; Joy accepts every module. → ANSWER (changed): Claude does ALL the work (design, development, testing). Ideas and approval come from Dr. Moin through Joy. Joy, Alhaz and Rahul act as instructors and reviewers who point out anything missed. Joy still gives every gate word.
4. Module order? · Joy · default: 15 modules, foundation first and public website last (list in the review form). → ANSWER: default (patient app before doctor app).
5. Code home: a local `git init` in this project folder now (no remote), with a private repo later when he names the owner account? · Joy · default: yes. → ANSWER (changed): a private GitHub repo on HIS account rhjoyofficial (he has the student pack), set up now.
6. Where does it run while we build? · Joy · default: only this PC; phones on the same Wi-Fi. → ANSWER: default; plus Alhaz as a git collaborator with full access; Claude syncs (git pull) before every work session.
7. The 162 features (keep / drop / change) and P1-P21? · CLOSED: requirements.md accepted 5 Dec with his changes (165 FR, DR-01 to DR-25 all decided).

(These replace W1-W6 of the 5 Dec build form. Requirements were accepted 5 Dec 14:07; this intent was reviewed after that.)

## Gate
- [x] Accepted by Joy on 5 Dec 2026 (form saved 14:47 Dhaka). His words: gate decision "Accept with the changes I wrote"; notes applied above (Android + iOS both, patient app first, all work by Claude, his GitHub account, Alhaz collaborator, sync first, deployment by the team).
- [ ] Management OK: not needed for this intent (question 2 = default); Dr. Moin sees the spec.

## Changed after acceptance
- 6 Dec 2026, CR-13 (spec review, Figma page 06 note: "we will first complete, website then app"): build order is now website first, then the patient app, then the doctor app. Replaces "patient app first" above. Record: requirements.md section 12.
