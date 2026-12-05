# A3: Independent audit of the health app planning documents (4 Dec 2026)

Auditor roles: healthcare product architect, clinical safety officer, privacy/security reviewer, UX researcher (low-literacy Bangladeshi users), questionnaire methodologist.
Read in full: 00-SOURCE-INPUT, HEALTH-APP-QUESTIONS (54) + answers JSON, ANSWERS notes, HEALTH-APP-PLAN (10 p), HEALTH-APP-ADVISER-QUESTIONS (28 + 8), build/_feature_list.html (144), R5 BMDC audit, R1 regulation. Skimmed: R2 (stores, video, Bangla STT, drug data), R3 (complaints, AI lessons, devices), R4 (payments, SMS, identity, hosting, push). HTML read as text. PDFs not opened (they are renders of the same HTML).
Not verified: no research fact was re-checked against its primary source; legal readings below are leads for the lawyer, clinical readings are leads for the medical lead.

Fixed facts respected:
- D1 (AI listens silently, consent at registration only) is recorded once, in D0, as accepted by management. Only switchable mitigations are proposed.
- No prices or business numbers are recommended. Where a value is fixed in wording, it is flagged so it becomes a setting. Legal points go to the adviser sheet.

Counts checked and correct: 54 form questions, 54 answers; 28 lawyer + 8 accountant = 36; 26 tagged "before real patients" (19 lawyer + 7 accountant), as the plan says; 144 features; recording storage arithmetic (60,000 consults x 40 to 70 MB = 2.4 to 4.2 TB) adds up.

Severity: CRITICAL = can cause patient harm or a shutdown and must be fixed before design; HIGH = must be settled before the screens it touches are designed or before real patients; MEDIUM = fix before Phase 2; LOW = tidy-up.

---

## Top 10 (most severe first)

1. **C1 CRITICAL: there is no danger-sign path in Phase 1 or 2, and the one planned points the wrong way.** Danger signs live only in the Phase 3 patient chatbot (features 64-71). Booking has no screening, so a patient with chest pain can book a slot for next week. When present, the first action is "one button to a doctor", not emergency care, and outside duty hours no doctor exists. Put a danger-sign screen in the booking intake from Phase 1, emergency number and nearest facility first, doctor second.
2. **B1 HIGH: Phase 1 as written is not buildable this month by the stated team.** Ten deliverables, Figma before any code (J5), one part-time backend lead who also runs the ERP, designer and Flutter developer both employed elsewhere (A7), QA "to be named". Cut to one thin end-to-end slice (sign-up, book, consent, browser call, signed sample prescription, minimal admin). Also settle what "must on" (A5) means: live to the public, or a private demo.
3. **F7 + C10 HIGH: clinical governance is a name, not a system.** The plan gives the medical lead 13 jobs but no question sheet exists for him. Clinical questions went to the lawyer (B2, B3, C1a). Nobody has asked about danger signs, child weight, prescription fields, antibiotics by audio, or critical lab values. The "duty supervisor" in the plan is not a role in the feature list and has no person.
4. **A1 HIGH: the patient helper reading the patient's own reports is recorded three different ways.** D1 (agreed) sends anything about the patient's own condition to a doctor. D3 was ticked "Agree", but the typed text allows "is my platelet normal". R5 rates exactly this RED (blacklist risk under 7.6). The plan lists it as something the AI does alone, while adviser C1 is still open. Design it behind a switch that is OFF until C1 and the medical lead answer.
5. **C3 + B2 HIGH: the e-prescription engine has no data and the wrong inputs.** No licensed Bangladesh drug list exists (MedEx forbids commercial use; access to the DGDA registry is unknown). The BMDC annex is by drug group and contradicts itself. The engine must use the mode the call actually ran in: auto audio fallback turns a video consult into audio, and List A needs video. It must also stamp the version of the rule set on each prescription.
6. **D1 HIGH: the consent model has holes even inside D1.** Guests who join by link (feature 37), and dependants added by a caregiver (children, elderly parents), never register, so they never accept the terms. Doctors are recorded too. There is no way to withdraw consent. Fix: a terms screen before any guest joins, adult-dependant consent when the profile is added, doctor consent in the doctor agreement, and a per-patient AI-off switch.
7. **D2 + D3 HIGH: the role model and the shared family phone.** The plan names 6 roles. It leaves out caregiver, dependant, guest, medical lead, verification officer and recording officer, and it has no break-glass. One OTP phone often serves a whole family. With no profile PIN, no device list and no re-check before playing a recording, a women's-health consult or its 5-year video is open to whoever holds the phone.
8. **C5 HIGH: no rule for a call that drops mid-consult, or a prescription that is never signed.** Dropped calls are a top market complaint (R3: "the doctor moves to the next patient"). Undefined today: how long the slot is held, who calls back, the phone fallback (with a masked number), what happens to the fee, and who tells the patient when the post-call time limit passes.
9. **A2 HIGH: the plan narrows the "no AI abroad" decision from speech and records to speech only.** E2 covered "patient speech and records". The plan says only "real patient speech". The pre-visit brief, prescription OCR, SOAP drafting and the patient chatbot all read records, so all of them need an in-country model. The Bangla test (10 acted calls) is too small to decide this, and it leaves out the Barguna dialect.
10. **G1 + G2 HIGH: the designer has no roles matrix, journey map or screen list, and 14 open decisions change Phase 1 screens.** This report supplies the inventory (section G). The decisions that block the screens must be answered or given a default before the Figma file is frozen.

---

## A. Contradictions, stale statements, decisions recorded differently

### A1 HIGH: Patient helper reading the patient's own records
- Form D1 (answered "Agree"): "Anything specific to this patient's own condition: the AI prepares it and a duty doctor replies in his or her own name."
- Form D3 question: "The chatbot reads the patient's profile only to pick the right doctor and to prepare the doctor's draft. Agree?" Answer JSON `D3_c: "Agree"`, but `D3_t`: "from the files is patient ask to see his any data and pull them. like what was my platelet rate on the last report, AI will answer, will shere general answer is it normal or not". The tick says one thing; the text says the opposite.
- R5 section B: "Patient chatbot giving advice specific to THIS patient (reads profile ...) ... RED ... Sanction = blacklist (7.6)."
- Plan p5 states it as decided: "Alone: ... the patient's own report values with the normal range printed on that report". Feature 66 "My report reader" and 26 "Report value tracking" the same.
- Adviser C1(a) asks exactly this, tagged "before real patients", so it is still open.
- Fix: in the plan, mark it "pending adviser C1 + medical lead", not "decided". Design the report reader so that "normal / not normal" wording is a separate switch, default OFF; reading back the raw value with the printed range can be a second switch. Add medical-lead question M9 (section F7).

### A2 HIGH: E2 "speech and records" became "speech" in the plan
- Form E2: "Is the authority content for patient speech and records to be processed by an AI company outside Bangladesh?" Answer: "it won't processed by an AI company outside Bangladesh".
- Plan p5: "Real patient speech is not to be processed by an AI company outside Bangladesh (management decision)." Records are dropped.
- Effect: the pre-visit brief (reads uploads), prescription OCR (feature 25), SOAP and prescription drafts (44, 45), the care plan (46) and the patient chatbot (64-67) all send record content to a model. Under E2 as answered, every one of them needs an in-country model before real patients. The plan only plans an in-country speech model. R2 shows the open Bangla models are weak (Bengali-Loop: best Whisper fine-tune 34% WER; the Hishab model is non-commercial).
- The test is also too small: plan p8 "10 acted consultations"; R2 D2 recommends "30 to 50 real, consented consultation clips". First area is Barguna; plan p5 names "regional speech" as a hard part, but staff-acted calls will not carry Barishali speech.
- Fix: restate E2 in the plan as "speech, documents and chat"; add an in-country LLM/OCR line to the AI architecture and the risk table; extend the trial to dialect speakers and real noisy rooms (wording in F1).

### A3 MEDIUM: B2 answer moved a phase without a note
- Form B2 rec (chosen): "Launch with the pre-visit brief and after-call drafts for a few pilot doctors."
- Plan p9 Phase 2 (the first real launch): "Not in it: AI, pharmacy, lab." Phase 3: "Doctor's brief and after-call drafts for pilot doctors".
- The move is probably right (A2 above: no in-country AI yet), but the owner chose otherwise and the plan does not say why. Fix: one line in the plan: "B2 moved to Phase 3 because of E2; confirm."

### A4 MEDIUM: Registration consent is described two ways
- Feature 5: "শর্তাবলি ও AI শোনার আলাদা টিক রেজিস্ট্রেশনে নেওয়া ও লগ রাখা" (terms, and a SEPARATE tick for AI listening, at registration).
- Adviser intro: "Patient consent to recording and to the AI is taken once, as a clearly worded item in the terms". Plan p10: "shown to the patient in the registration terms only".
- Both are inside D1 (consent at registration), but they are different screens. Open: is recording covered by the same tick (feature 5 names only AI)? Can a person register without ticking it? If not, the lawyer must judge whether the consent is "freely given" (PDPA s.2(20), R1 5.2). If yes, the system needs a per-patient AI-off and recording-off state.
- Fix: one decision, written once, used in all three documents; put it to the lawyer inside D1.

### A5 MEDIUM: Feature 91 misstates payment model (b)
- Form G1: "(b) a licensed payment company pays each party directly". Answer: "can be a and b both".
- Feature 91: "রোগী ডাক্তারকে বা প্ল্যাটফর্মকে পেমেন্ট, দুই মডেলই চালু করা যাবে" (patient pays the doctor OR the platform). Model (b) is a split by a licensed PSO, not the patient paying the doctor directly (R4 1.3).
- A lawyer or doctor reading the feature list would judge the wrong thing. Fix: reword to "(a) company sells and pays doctors as suppliers; (b) licensed payment operator settles each party". Build only the model the lawyer picks; (b) depends on a gateway that offers split settlement, which R4 1.4 could not find.

### A6 MEDIUM: "Follow-up" means three different things
- BMDC 5.6.2 (R5 row 12): follow-up = same doctor within 6 weeks of an IN-PERSON consult; decides List B-1.
- Form G5 / plan p4: "Free follow-up to show test reports" = BMDC 5.5.1 "paused" consult.
- Form H3 / plan p6 perk: "one free follow-up".
- If the data model stores a perk "free follow-up" or a paused consult as type "follow-up", the rule engine could open List B-1 for a tele-only patient. Fix: three names in the data model and the UI: "BMDC follow-up (in-person base)", "report review (paused consult)", "free repeat consult (perk)". Only the first feeds the prescribing rules.

### A7 LOW: Business values still fixed in wording, and one stale package model
- "First one free" for the doctor-reviewed chat (form D2, plan p5, feature 70): count and scope (per person, per family, per phone, lifetime) should be settings, also a fraud point (feature 124).
- "7 days" recording boundary (E1 answer, plan p5, adviser intro): not stated as a setting.
- Package lengths "3, 6, 12 months" sit inside a setting name (plan p6); feature 77 says "মাসিক বা বার্ষিক মেম্বারশিপ" (monthly or yearly membership), which conflicts with G3 "prepaid for 3, 6 or 12 months, no automatic renewal".
- Form C4 recommendation carries "3 minutes" and "10" minutes; the plan correctly turns them into settings.
- Fix: list every such value in the settings catalogue with a default and an owner; align feature 77 with G3.

---

## B. Scope realism

### B1 HIGH: Phase 1 is too big for December and the team
- Plan p9 Phase 1: "Public site; patient sign-up with phone code; doctor profiles with BMDC number; appointment booking; video call in the browser; consent step; e-prescription with the BMDC rules; record with uploads; admin panel with all settings; sample payment (gateway test mode)." Gate: "Call technology chosen by the trial. Design led in Figma."
- Team (A7 answer, plan p9): Joy (lead + backend, also the ERP), Flutter developer and designer both "currently at" other companies, "Backend support and testing: To be named". J5: Figma "before writing production code". The two-phone trial needs Flutter ringing builds, which is mobile work inside a web phase.
- About 27 days remain, with design first and one part-time backend person. "Admin panel with all settings" alone is a large module (fees, hours, specialities, coverage, helplines, refunds, retention, perks, packages, rule data).
- A5 answer "phase 1 with some features must on under this month" gives room ("some features") but its meaning of "on" is open (see F1).
- Fix: Phase 1 = one thin slice built end to end on sample data: (1) OTP sign-up + consent screen, (2) one adult + one dependant profile, (3) directory, doctor profile, slot booking with intake and danger-sign screen, (4) browser call with audio fallback and reconnect, (5) doctor post-call workspace with e-prescription on a SAMPLE rule set + PDF, (6) admin: doctor approval + only the settings these screens read, (7) audit log and consent log tables from day one. Designed in Figma but NOT built in December: payment, vault timeline and OCR, perks, packages, notification centre, CMS/blog, reports/export.

### B2 HIGH: No drug master data for "e-prescription with the BMDC rules"
- R2 E3: MedEx terms forbid commercial use; the DGDA registry on the DGHS terminology server, "whether the OCL server is open to private companies is unknown"; R2 E4: the free US interaction API ended 2 Jan 2024; DrugBank is commercial. R5 B: lists are "by drug GROUP" and the annex is "internally inconsistent"; R1 3n: Narcotics Control Act 2018 schedule "NOT VERIFIED".
- Plan p5 promises checks "from a medicine database, never from the AI's memory", and features 54, 56, 57 assume one exists. Nobody owns getting it, and it is not on the adviser sheet.
- Fix: name an owner for drug data (licence request to DGHS MIS and to a commercial list holder); add lawyer question L12 (section F6); build the model for brand > generic > BMDC group > list from day one; Phase 1 uses a small sample list, clearly marked sample.

### B3 MEDIUM: What Phase 1 lacks for a safe consult, and what can wait
- Missing from the Phase 1 list but needed to show a safe consult end to end, even on sample data: danger-sign intake (C1), patient identity and age confirmation by the doctor (E2), the doctor's name and qualification banner (E2), the doctor-late path (no-show timer, then refund or new slot), call drop and reconnect (C5), the post-call workspace and paused consult (the plan's own promise 3, p3), "prescription ready" SMS, the caregiver/child flow (C7).
- Can wait: payment in test mode (cheap, but last), "all settings" (only those Phase 1 screens read), marketing pages beyond a landing page, doctor ratings (legal, E3), FHIR exchange (keep the data shape, defer the exchange).

---

## C. Clinical safety

### C1 CRITICAL: Danger signs and the emergency path
- Feature 68 "Danger sign alert" sits in the chatbot group (64-71). Plan p9 puts the chatbot in Phase 3. Phase 1's list and feature 18 "Pre-visit symptom form" have no screening. So in Phases 1 and 2 nothing stops a scheduled booking for an emergency.
- Form D5: "warning shown first, with one button to reach a doctor now". Plan p5: "warning first, one button to a doctor, helpline numbers". BMDC 3.6.3.3 / 6.4 (R5 row 5): "In all cases of emergency, the patient must be advised for an in-person interaction ... at the earliest." A telemedicine doctor is the wrong first action for chest pain, and outside the fixed hours (B3) there is no doctor at all.
- Missing for the doctor: an "emergency referral" outcome in the call (advice given, facility named, follow-up check), required by 6.4.
- Fix: (1) a short danger-sign screen in every booking and every instant request, from Phase 1; (2) on a positive answer: national emergency number and the nearest facility for the patient's area first, doctor button second, and only if a doctor is on duty; (3) the helpline and facility lists are settings per coverage area, owned by the medical lead; (4) a doctor-side emergency outcome with a follow-up task. Wording and list: medical-lead questions M1, M2.

### C2 HIGH: Critical values in uploads have no duty to act
- Upload is "anytime" (feature 22). The AI reads uploads for the brief (plan p5) and, per D3 text, may tell the patient "normal or not". No document says what happens when an upload between consults shows a dangerous value (for example a very low platelet count in dengue season or very high potassium).
- The printed reference range does not fit children, pregnancy or context; "normal" from the AI can falsely reassure.
- Fix: a critical-value list (medical lead, M8) that, when matched, alerts the duty doctor/supervisor and shows the patient the emergency path; never "normal" wording for listed tests until M9 is answered.

### C3 HIGH: Prescribing rule engine inputs
- R5 row 15: "List A: VIDEO; first consultation, or follow-up for continuation". Feature 32 / plan p4: "The call falls to audio by itself". Feature 70: duty-doctor chat is text mode. Plan p7: "an ordinary phone call as last route". So the mode of a consult can change during it, and the engine must use the mode actually achieved, with a threshold (minimum video time) set by the medical lead (M5).
- BMDC follow-up (5.6.2) needs the date of the last IN-PERSON consult with the same doctor; nothing captures it (see A6).
- Feature 109 lets the medical lead edit the lists from admin. There is no versioning and no second approval. A mis-edit could unblock a prohibited drug. Plan p10: "a blocked list no doctor can pass" covers only part of it.
- Fix: store per consult: planned mode, achieved mode, minutes per mode; store the rule-set version on each prescription; publish rule changes with two-person approval and a change log; block list kept separate and edited only with the lawyer's list (adviser B3).

### C4 MEDIUM: Patient profile is too thin for safe prescribing
- Feature 2: "বয়স, লিঙ্গ, রক্তের গ্রুপ, অ্যালার্জি, দীর্ঘমেয়াদি রোগ ও চলমান ওষুধ" (age, sex, blood group, allergy, chronic illness, current medicines). No weight (child doses), no pregnancy or breastfeeding status (women's health is a launch speciality, B4), no kidney or liver problems. Interaction checks (57) cannot work without them.
- Feature 25 OCR builds a medicine list from handwritten prescriptions; plan p5 says "the doctor or patient confirms". A low-literacy patient "confirming" a misread drug name turns it into fact for the interaction check.
- Fix: add weight (required under an age the medical lead sets), pregnancy and lactation, kidney and liver flags to intake (M3, M17); OCR results stay "patient-reported, unverified" until a doctor confirms them.

### C5 HIGH: Call drop mid-consult, and an unsigned prescription
- R3 1.1: "If the call drops for network reasons, the doctor moves to the next patient". R3 gap 3: no "doctor will call your phone number" rescue.
- Plan p4 has reconnect and audio fallback, and p4 step 5: "If not signed inside the set time, the duty supervisor is alerted." Not defined: how long the slot is held; who calls back; whether the doctor may finish on an ordinary phone call (and through a masked number, so the doctor's own number is not exposed); whether recording/AI continue on that call; what mode then counts for prescribing (C3); what the patient pays if the consult cannot be finished; who completes the case if the doctor cannot sign (another doctor cannot sign for a call they did not do).
- Fix: an owner-approved rule set (question N3, section F4); all times are settings; patient states designed for "reconnecting", "doctor will call your phone", "consult could not finish: refund / new slot".

### C6 HIGH: AI omissions and a self-cancelling metric
- Plan p5 guards fabrication only: "A line with no source sentence or record entry is not shown." R3 2.6: "omissions in 18% and hallucinations in 11.5%"; "The common error is leaving something out, more than making something up."
- A brief that silently skips an unreadable or unread document is the main risk. Fix: the brief must show what it covered ("7 documents, 2 unreadable, 1 not yet read"), link every item to its source page, and keep the originals one tap away.
- Plan p3 H2 pass mark: "Under one quarter changed" (fewer edits = success). Plan p5: "the share of text changed is measured per doctor" (as an automation-bias check: too few edits = warning). The same number is a success and a red flag. Fix: judge H2 only with the spot-check error rate; set a spot-check sample per doctor per month (M13).

### C7 MEDIUM: Minors and proxies
- Form F5 (agreed): "A child may consult only with an identified adult present." BMDC 5.2.3 also requires the doctor to "explicitly ask the age". PDPA: child = under 18, guardian consent (R1 5.2).
- Not defined: the age limit in the app; who counts as the identified adult (any adult, or only the account holder?); how the doctor confirms the adult is present on an audio-only call; whether a 16 or 17 year old may consult alone (for example on reproductive health); what happens to parent access when the child turns 18.
- Fix: question N6 + M3; an "adult present" confirmation the doctor ticks in the call, recorded.

### C8 MEDIUM: Doctor identity during the consult
- C3 (agreed): BMDC check, NID, certificates, interview, yearly re-check. Feature 130: two-step login for doctors. Nothing checks that the person on the call is the registered doctor (account sharing with an unregistered junior is a known risk), and BMDC 5.2.4 "Doctor begins by stating name and qualifications" has no feature.
- Fix: doctor photo + name + BMDC number banner in the patient's call screen; a one-line intro prompt for the doctor; optional selfie check at shift start as a setting; re-check due dates in the verification queue.

### C9 HIGH: No incident, adverse event or prescription-correction path
- No feature for: a patient reporting a problem with a prescription or a side effect; a clinical incident register (wrong drug, AI error caught or missed, wrong patient); reporting adverse drug reactions to the drug authority; amending or revoking a signed prescription. Feature 58 adds a QR that "any pharmacy will verify", but there is no "revoked" state, and dose reminders (61) would keep running for a stopped drug.
- Feature 118 "Quality review" is sampling, not incident handling.
- Fix: incident form (patient and staff), incident queue for the medical lead, prescription amend/revoke with reason, QR shows current status, reminders follow the latest signed version (M15).

### C10 HIGH: Accountability and clinical governance
- "Duty supervisor" appears in plan p4 (unsigned-prescription alert) and p7 (role list) but in no feature and no row of the people table (p9).
- "Medical lead" is named as owner 13 times in the plan (rules, danger signs, AI wording, Bangla test scoring, pass marks, rule data, quality review, risk owner). The answer (A3) describes a part-time doctor based at the Sangram Patharghata branch. No deputy, no time allocation, no clinical review group, no escalation chain for duty doctors.
- Duty-doctor replies prepared by AI (feature 70): who is accountable if the doctor sends the draft unread? The doctor, by BMDC 7.4; but the platform designed the flow.
- Fix: a one-page clinical governance note: medical lead hours, a named deputy, duty supervisor per shift (N7), monthly review of incidents and spot checks, sign-off on rule-set versions.

### C11 MEDIUM: Medicine reminders from prescriptions
- Form D4 answer: "can set alarm or reminder the time when needs to take dose". Feature 61: alarms made "from the prescription".
- Safe only if the prescription carries structured dosing (Bangladesh "1+0+1" style, before or after food, duration), reminders stop or change when a new version is signed, and none are made from unconfirmed OCR or from prescriptions written outside the platform without a doctor's check.
- Fix: structured dose fields in the e-prescription builder (53); reminders tied to the prescription version; an explicit end date.

---

## D. Privacy and security

### D0 Accepted by management (D1)
AI listens silently during calls; patient consent is given only at registration (terms). Accepted. Switchable mitigations: the AI-on mark in the call (feature 50, already planned); a per-patient "AI off / recording off" state for a patient who withdraws (the data Act makes consent withdrawable, R1 5.2); the exact terms text and version stamped on each patient's consent record.

### D1 HIGH: Consent coverage gaps inside the D1 model
- Feature 37: "পরিবারের আরেকজন লিংক দিয়ে কলে যোগ দিতে পারবেন" (another family member joins by link). A guest never registers, so never accepts the terms, yet is recorded and heard by the AI. R1 6b: silent platform recording of others' talk is the Telecommunication Act s.71 risk if consent is missing.
- Features 3 and 4: dependants (children, elderly parents) are created by the account holder. The dependant never accepted anything. An adult dependant is a separate data subject.
- Doctors are recorded too (voice and face are biometric data, R1 5.2), and nothing records their consent.
- No withdrawal path: feature 9 "My data rights" lists download, delete, request recordings, but not withdraw consent.
- Consent proof: feature 132 keeps "date and version". PDPA s.5(4) puts the burden of proof on the company: also store who consented, on whose behalf, the language and the exact text shown.
- Fix: guest link opens a one-screen terms acceptance (name + phone) before joining, logged; adding an adult dependant records that adult's consent (OTP to their phone or the doctor's recorded confirmation, as a setting); doctor consent clause in the doctor agreement (L5); withdrawal action in "My data rights" that sets the per-patient AI/recording state.

### D2 HIGH: Role model, access rules, break-glass
- Plan p7: "Each role sees only its own screens: patient, doctor, duty supervisor, support, finance, admin. Every sensitive action is logged." Missing roles: caregiver/proxy, dependant, guest, medical lead / clinical reviewer, doctor-verification officer, recording/data-request officer, AI service account, auditor.
- Feature 8: "কোন ডাক্তার কোন রেকর্ড দেখবেন, রোগী নিজে ঠিক করবেন" (the patient decides which doctor sees which record). This conflicts with the brief reading "all newly uploaded documents alongside the patient's longitudinal history" (source input) and with duty doctors answering chats. A hidden allergy is a safety risk.
- Not defined: who may play recordings; whether support staff see clinical content (they handle complaints and recording requests); production access for developers and admins; break-glass for an emergency or an investigation; who reads the audit log and how long it is kept (PDPA s.19: processing records at least 5 years).
- Fix: a roles x data matrix (section G1 gives the roles); allergies and current medicines always visible to the treating doctor, with a "some records hidden by the patient" notice; break-glass = reason required, time-limited, alerted to the medical lead, reviewed weekly; support sees tickets, not charts; recordings play only through a logged request flow.

### D3 HIGH: Shared family phones and account takeover
- Feature 1 phone OTP is the only patient login factor; feature 130 two-step login is "for doctors and admins" only. In many homes one phone serves the family. Women's health is a launch speciality (B4), and recordings are kept 5 years (plan p2).
- Missing: a PIN or fingerprint lock per adult profile; re-check before playing a recording, downloading data or changing the phone number; a device/session list with "log out everywhere"; a "sensitive consult" hide option; SIM-swap protection on high-risk actions; feature 29 "Offline view" caches prescriptions on the device.
- Fix: all of the above as settings with safe defaults; the "acting for" banner always visible in caregiver mode (G3).

### D4 MEDIUM: Recordings: retention, access, deletion, legal hold
- Plan p5: "audio and video are kept in the company's own storage for 5 years (a setting) ... A patient's request for a recording older than 7 days is handled by an authorised officer". Open: can the patient watch a recording in the app during the first 7 days (no feature says so)? Are video, audio and transcript kept for the same time? What happens on account deletion (Apple requires in-app deletion, R2 C1) against record-keeping duties (BMDC 5.2.5, 5.8.2)? Deletion must reach backups (PDPA s.14, R1 5.2). There is no legal hold for a complaint, dispute or preservation order (Cyber Security Act s.36, R1 5.3).
- Fix: separate retention settings for video, audio and transcript; legal-hold flag that pauses auto-deletion; deletion job that covers object storage, backups and any AI vendor copies, with a log; recordings encrypted with keys separate from the database; exported copies watermarked with the requester and date.

### D5 MEDIUM: Residency beyond the database and recordings
- Plan p7 names the database, recordings and "back up the database ourselves". Not covered: where backups go, error tracking and logs, CDN, and message channels. Plan p7 uses "SMS or WhatsApp" and app push (FCM/APNs are foreign); the content of those messages must not carry health data (diagnosis, drug, speciality).
- Build phase: the adviser intro says made-up data "on a server abroad". A2 answer: "Already have some [doctors], will share the list". Real doctors' NID and certificate scans are personal data; keep them off the build server. If the build server also runs other company systems, the health app should be isolated before any real data arrives.
- Fix: one residency rule that lists every store and every third-party channel; message templates (feature 120) checked for health content; "sample data" defined to include doctor data.

### D6 MEDIUM: Third-party scripts and pixels
- Form H2 / plan p6: "No ad tracking code inside the health app." The website is the same Laravel application (plan p7). Doctor and speciality pages ("/doctors/gynaecology") reveal health interest to any pixel. The rule says "app", not "website".
- Fix: the rule reads "no advertising or analytics pixel on any page of the health website or app, public pages included; self-hosted fonts and analytics only"; a build check that fails if a known tracker domain appears.

### D7 MEDIUM: Food-shop link leaks in both directions
- Plan p6: "matched by phone number, after the customer agrees" and "A shop order can carry a message: 'Your health account benefit is ready.'" If the health app looks up a phone number at the shop, the shop learns that this person uses the health app. The order message tells shop staff the same.
- Plan p6 "After a long-term diagnosis: a follow-up package." This uses diagnosis data for selling. Apple 5.1.3 bars health data for marketing (R2 C1); PDPA purpose limits apply; BMDC inducement wording (5.8.1.4).
- Fix: a linking code the customer brings from the shop into the health app (the shop never learns who redeemed it); a neutral shop message ("You have a health benefit code"); diagnosis-based offers OFF by default and on the lawyer's sheet (L8).

---

## E. Feature list quality

### E1 MEDIUM: No phase, owner or priority on 144 items
- The list has no phase tags (by request, it is a print list), and no other document maps features to phases. A designer cannot tell which 30 of the 144 are Phase 1. Overlaps: 41/42 (listener vs live transcript), 69/70/101 (one duty-doctor chat flow seen three ways), 51/52/121 (AI vendor and settings), 63/82 (free follow-up twice, see A6).
- Fix: keep the print list, add a working backlog with columns: phase, owner, legal dependency (adviser id), clinical dependency (medical-lead id).

### E2 HIGH: Missing BMDC and DGHS must-haves
- BMDC 5.2.1-5.2.2 (R5 row 6): "Doctor verifies the patient (name, age, address, email, phone, ID)". Not anonymous. No feature for the doctor's in-call identity confirmation; feature 2 has no address or ID.
- BMDC 5.2.4: doctor states name and qualification. No feature (C8).
- BMDC 5.2.3: age asked explicitly before prescribing. Not in the rule engine features.
- BMDC 5.6 consult type (first or follow-up) and achieved mode feeding feature 54 (C3).
- BMDC 3.5 telemedicine course certificate (adviser B4 already asks): no field in feature 96.
- BMDC 7.3: platform must report non-compliance to BMDC: no admin action.
- DGHS 12.5 (R1 1.4): record "shall contain Health ID, NID/BRN and registered mobile number"; status of that guideline unclear, but the fields are cheap to reserve now.
- Fix: add these as features; put the DGHS fields behind the lawyer's answer (L2).

### E3 MEDIUM: Items that carry legal exposure, listed as plain features
- 11, 12, 92: public doctor ratings and "filter by rating": BMDC Code bars comparative or superiority claims (R1 10a); adviser F1 asks, but the features read as decided.
- 84 coupons, 85 invite reward, 79 corporate plan, 76 partner discounts: "inducements" (BMDC 5.8.1.4); F1 covers only sister-brand perks.
- 26, 66: "normal or not" reading (A1).
- 46 care plan "কী করবেন, কী এড়াবেন" (what to do, what to avoid): counselling, valid only if the doctor sends it (R5 B); diet content touches the DGHS diet-advice rule (L9).
- 91: wrong payment model text (A5).
- Fix: tag each with its adviser question; switches default OFF until answered.

### E4 LOW: Market-complaint gaps
- OTP lockouts are in the R3 complaint group 4; R4 2.3 advises "two SMS vendors with automatic failover, a resend timer, a second channel". Feature 1 has a single route.
- No pre-call camera, microphone and network check (calls failing is complaint 3).
- No "doctor will call your phone" rescue (R3 gap 3; see C5).
- No visible "BMDC number checked on <date>" badge (R3 gap 7 "no visible BMDC number check").
- Fix: add four small features.

---

## F. Questionnaire audit

### F1 MEDIUM: Ambiguous answers carried into the plan as decisions
- E1 asked only about "call audio". The answer brings in video ("to see more than 7days old video") and says "Authority saying, they will keep the data". The plan records "audio + video, 5 years". Whether video is recorded at all, and who keeps what, was never asked directly.
- E2: ticked "Later", text says "will not". The question also has a typo ("Is the authority content for" should read "consent").
- A5: "phase 1 with some features must on under this month": live for the public, or a private demo?
- G1: "both" without the lawyer's pick; fine for the system, but both must not be built (A5).
- Proposed follow-up wording:
  - E1b: "You said recordings are kept 5 years. Please tick: keep (a) audio, (b) video, (c) transcript. For each, how long? Does '7 days' mean the patient can watch it in the app for the first 7 days, and is 7 a setting?"
  - E2b: "For real patients, may an AI company outside Bangladesh process (a) call speech, (b) uploaded reports and prescriptions, (c) chat messages with the patient helper? Answer yes or no for each."
  - A5b: "'Phase 1 must be on this month' means (a) open on the internet to the public, or (b) running on a private link for management, on sample data?"

### F2 MEDIUM: I2 answer promoted to the whole service; A2 partner clinic left open
- Form I2: "Lab tests and home sample collection: partner labs, starting in which city?" Answer: "Start from the Barisal division. specific Barguna district." ANSWERS notes: "I2 ... First area = Barguna." Plan p1/p2: "Barguna first service area". Feature 111: "কোন এলাকায় সেবা চালু, প্রথমে বরগুনা" (service area, Barguna first). The first area for consultations was never asked; telemedicine is not tied to a place, and if sign-up is gated to Barguna, people elsewhere are turned away.
- Form A2 rec: "Sign one partner clinic or hospital before design is frozen." The answer is about doctors, not a clinic. Form F6 (agreed): "Phone plus partner clinics". So the model depends on a clinic nobody has named.
- Proposed wording: N10 (section F4) for the area; A2b: "Which clinic or hospital will host the in-person first visit for long-term patients (F6)? If none yet, should long-term patients be told at booking that a first in-person visit is needed?"

### F3 LOW: Bundled or leading questions in both questionnaires
- Form C3 bundles five checks; C4 bundles three rules plus numbers; D1 combines the split with legal pressure ("BMDC may blacklist") and offers only "Agree"; D5 bundles the list and its owner; J1 approves five stack items in one tick.
- Adviser A1 (3 questions), A3 (3), B3 (2: which rule wins + the list), D1 (5 sub-questions: terms wording, Telecom s.71, family member, children, withdrawal), F1 (3 practices), G1 (3).
- Proposed splits for the adviser sheet (most important first):
  - D1a "Is one clearly worded item in the registration terms enough consent for recording and AI listening under the Act and Telecom Act s.71? What exact wording must it carry?" D1b "A family member who joins by link without registering: what is needed before they join?" D1c "Children and adult dependants added by another person: whose consent, and how proven?" D1d "When a patient withdraws consent: what must stop, what may be kept?"
  - B3a (lawyer) "Give the list of medicines controlled under the Narcotics Control Act 2018 that the app must block." B3b goes to the medical lead (M6).
  - F1a "May we advertise the service?" F1b "May doctor profiles show patient ratings?" F1c "May shop customers get discounts, a free repeat consult or a priority slot?"

### F4 HIGH: Questions never asked that change the system
Proposed wording for the owner/management (form style, one decision each):
- N1 Family on one phone: "When a son or daughter adds a parent, is the parent (a) a profile inside the son's account, or (b) a linked account of their own? May the account holder see an adult family member's consultations, prescriptions and recordings: (a) always, (b) only if that adult agrees once, (c) never?"
- N2 Recordings: "Record (a) audio only or (b) audio and video? Who may play a recording: the patient in the app, the doctor, the medical lead for quality review, support staff?"
- N3 Dropped call: "When a call drops mid-consult: how long is the slot held, who calls back, may the doctor finish on an ordinary phone call through a masked number, and what happens to the fee if it cannot be finished?" (times become settings)
- N4 Emergency outside hours: "When no doctor is on duty and a patient reports a danger sign, the app shows first: (a) national emergency number and the nearest hospital for the patient's area, (b) helpline numbers, (c) both. Who keeps the hospital list per area up to date?"
- N5 Patient identity: "How do we confirm who the patient is: (a) phone code only, (b) phone code plus the doctor confirming name, age, sex and address at the start of each call (BMDC 5.2), (c) also NID?"
- N6 Children: "Up to what age is a patient a child in the app? May a teenager ever book alone? When a child turns 18, does the parent lose access?"
- N7 Duty supervisor: "Who is the duty supervisor on each shift (unsigned prescriptions, no-show doctors, danger-sign cases): a named doctor, the medical lead, or an operations person?"
- N8 Doctors: "Will doctors agree in their contract to recording and AI listening? May their edit rate and on-time rate be used for pay or removal?"
- N9 Assisted consults: "Should a health worker or partner-clinic staff member be able to sit with a patient and connect to a doctor (BMDC 6.2; List B-2 when a medical graduate is present)?" This changes screens for rural Barguna.
- N10 Service area: "May anyone in Bangladesh book from day one, with Barguna as the pilot and marketing area, or is sign-up limited to Barguna until a set date?"
- N11 Bangla test: "May the speech test include Barguna speakers in real home noise, and 30 to 50 consented real consultations at a partner clinic, instead of 10 staff-acted calls?"

### F5 MEDIUM: Adviser sheet priority tags that are too late
- A4 (medical device) tagged "before that later service". Google Play requires every health app to declare whether it is a regulated medical device, or to carry a "not a medical device" disclaimer (R2 C2). The e-prescription rule engine may fall inside s.2(33) too. Retag: "before store release (Phase 2)".
- A5 (CII and incident reporting) tagged "later". R1 5.3: the proviso to s.9(4) requires "any government, private or autonomous organisation to promptly inform the National CERT". This applies now. Split: A5a incident reporting = "before real patients"; A5b CII = later.
- D5 (access, correction, deletion requests) tagged "later". The duties apply now (R1 5.1d), Apple requires in-app account deletion (R2 C1), and E1's recording requests start with the first real patient. Retag "before real patients", and add: "When a patient deletes the account, which records must we keep (BMDC 5.2.5, 5.8.2; Act s.18-19), for how long, and what must we delete?"

### F6 HIGH: Missing lawyer questions (proposed wording and tag)
- L1 (before real patients): "The DGHS National Telehealth Guideline says a provider's price list should be approved by the licensing authority (12.4) and that a clinician may not be paid more for telehealth than for the same work in person (12.3.b). Do these apply to us now? Must fees be filed anywhere before we charge them?"
- L2 (before real patients): "The same guideline (3.3.1, 12.5) asks for Health ID, NID or birth registration number in the record, upload to the shared health record as the Ministry requires, and says apps joined to the National Telemedicine Market Place need no separate licence. Is upload mandatory for us? Is joining the Market Place a lawful alternative to an independent-app licence?"
- L3 (before real patients): "When harm follows a consultation, who is liable and in what share: the doctor, the operating company, the partner clinic, the software builder? Must doctors, or the company, carry professional indemnity insurance? What must the doctor agreement and the patient terms say?"
- L4 (before that later service, AI): "If a doctor signs an AI draft that contains an error, is the company exposed in addition to the doctor? Does any wording in the terms change that?"
- L5 (before real patients): "Doctors and guest participants are also recorded (voice and face are biometric under the Act). What consent or contract clause is needed from each?"
- L6 (before real patients): "May the platform give invite rewards, promo codes, a free first consultation or corporate plans without breaching BMDC 5.8.1.4 ('inducements') or the BMDC Code?"
- L7 (before real patients): "May the app or the doctor console show patient ratings of doctors, or sort doctors by rating?" (if not split out of F1)
- L8 (before that later service): "May the app suggest a paid package because of a diagnosis in the patient's record? Is that marketing use of health data under the Act, and an inducement under BMDC?"
- L9 (before real patients): "The DGHS guideline (3.3.1) reserves diet advice to graduate nutritionists and mental health advice to registered professionals. Does this limit what a doctor's care plan or the patient helper may say about food and lifestyle, given that the sister brands sell food?"
- L10 (before store release): "Trademark check on the three app names management shortlists." (Form A8 promised "the lawyer checks the trademark"; the sheet has no such question.)
- L11 (before real patients): "If police, a court or an investigator asks for a record or recording, or orders it preserved (Cyber Security Act s.36), what must we do? Does a preservation order override our automatic deletion?"
- L12 (before real patients): "May we use a Bangladesh medicine list inside the prescription screen (the DGDA registry via the DGHS terminology server, or a licensed commercial list)? What licence do we need? The MedEx terms forbid commercial use."
- L13 (before real patients): "Must the doctor or the platform notify the government of certain diseases (the communicable disease law of 2018; please confirm the name and section)? If yes, what must the software record and send?"

### F7 HIGH: No medical-lead sheet; doctor questions sent to the lawyer
- Sent to the lawyer but clinical: B2 (whether a video-only doctor may start a B-1 medicine: the force of the rule is legal, the clinical reading is the doctor's); B3 ("which rule wins" for psychotropics: law sets the minimum, the block list beyond it is clinical policy); C1(a) (whether "inside or outside the printed range" is safe to tell a patient).
- Plan p3/p5/p10 hand the medical lead the danger-sign list, AI wording, pass marks and test scoring, but no document asks him anything. The form's A3 rec said "Name one doctor before design starts"; the doctor is named, the questions are not written.
- Proposed medical-lead sheet (one decision each; values become settings):
  - M1 "List the danger signs for adults, children and pregnancy, in plain Bangla, and what the app shows first for each."
  - M2 "Which hospitals and health complexes in Barguna (and each later area) go on the emergency list, in which order with the national emergency number?"
  - M3 "Age bands for 'child'; under what age is weight required before a prescription; who counts as the identified adult; how the doctor confirms the adult is present on an audio-only call."
  - M4 "Required fields of an e-prescription (the annex has no sample format, R5 C). How many days is a prescription valid; refills allowed?"
  - M5 "Confirm the List O / A / B-1 / B-2 reading by mode and consult type. If a video call drops to audio, how many minutes of video still count as a video consult?"
  - M6 "Psychotropic and sedative medicines that appear in the allowed lists (for example clonazepam, zolpidem, tramadol): block all, block some, or warn?"
  - M7 "Antibiotics by audio or text consult: allow, warn, or block?"
  - M8 "Which lab values in an uploaded report must trigger a same-day alert to a duty doctor, and what is the patient told?"
  - M9 "Is it safe for the patient helper to say a value is inside or outside the printed range? Which tests and which patients (children, pregnancy) must be excluded?"
  - M10 "Report-review window (days) for a paused consult; when does a new problem need a new consultation?"
  - M11 "Which questions may a duty doctor answer by text; when must it become a call or an in-person referral?"
  - M12 "Time limit to sign after the call; if the doctor cannot sign, who tells the patient and what is offered?"
  - M13 "Which parts of an AI note must the doctor confirm one by one; how many signed notes per doctor per month are spot-checked, by whom?"
  - M14 "Pass mark for the Bangla speech test, for example errors allowed in medicine names and doses; who scores?"
  - M15 "What counts as a clinical incident; who reviews; when is a side effect reported to the drug authority?"
  - M16 "Which interaction or allergy severity blocks, which warns; may the doctor override with a written reason?"
  - M17 "Which questions must the intake ask: pregnancy, breastfeeding, kidney or liver disease, weight?"
  - M18 "The 5 or 6 launch specialities, and conditions that must never be handled by telemedicine (send in person)."
  - M19 "Wording of the doctor's opening (name, qualification, BMDC 5.2.4) and of the patient identity check (5.2.1-5.2.2)."
  - M20 "Who writes and approves health education content for the patient helper and the blog; how often reviewed?"

### F8 MEDIUM: Missing accountant questions (proposed wording)
- T9 "Paying foreign services (video, AI, app store fees, D-U-N-S, design tools): what VAT (reverse charge) and tax deduction at source apply, and which documents do we keep?"
- T10 "Free items (first doctor chat free, free report review, perks for shop customers): how are they shown for VAT and in the accounts?"
- T11 "Shop-customer perks: which company bears the discount cost (shop or health unit), and how is it charged between them? How is the software built by Azmion charged to the health unit?"
- T12 "Unused in-app balances that are never used or refunded: when and how are they recognised?"
- T13 "Gateway charges on refunded payments: who bears them, how are they recorded?"
- T14 "Duty doctors paid by shift: employees or contractors? What changes for tax deduction and documents?" (extends T3)

---

## G. Design readiness for Figma

### G1 HIGH: Roles, journeys and screens (no document lists them; here they are)

**Roles (Phase 1 in bold; others get placeholders so the navigation does not need rework)**
- **Visitor** (public site).
- **Patient** (adult account holder).
- **Caregiver / proxy** (account holder acting for a dependant; same login, "acting for" context).
- **Dependant profile** (child; adult dependant with own consent; not a login).
- **Guest participant** (joins a call by link after a terms screen).
- **Doctor** (scheduled consults).
- Duty doctor (instant queue and text chat; Phase 2/3).
- Duty supervisor (alerts, escalations; Phase 2).
- **Medical lead / clinical reviewer** (rule data, danger-sign list, quality review, incidents).
- **Doctor-verification officer** (onboarding, BMDC checks, re-checks).
- Support agent (tickets; no clinical content by default; Phase 2).
- Data and recording request officer (authorised officer; Phase 2).
- Finance (refunds, payouts; Phase 2).
- **Admin** (settings, users); break-glass is a separate, logged action, not a role default.

**End-to-end journeys for Phase 1**
1. Sign-up: language, phone code (resend + second channel state), terms and consent (per A4 decision), profile.
2. Add a dependant: relationship, guardian rule for a child, adult-dependant consent, profile PIN.
3. Find and book: speciality, doctor, slot, mode, intake (typed or voice note), danger-sign screen, uploads, consultation consent (F4), confirmation, reminders.
4. Before the call: waiting room, camera/mic/network check, doctor-late timer, refund or new slot choice.
5. The call: doctor banner (photo, name, qualification, BMDC number), doctor's identity and age check, adult-present check for a child, shared report view, chat, audio-fallback and reconnecting states, guest joined, end.
6. After the call: patient "doctor is finishing" state; doctor workspace (diagnosis required, prescription builder with rule feedback, advice, tests, follow-up date, sign); prescription view, PDF and QR.
7. Paused consult: patient uploads the test report into the same consult; doctor reviews inside the window.
8. Emergency: danger sign at intake or in the call, emergency-first screen, doctor-side emergency outcome.
9. Doctor onboarding: register, upload documents, pending state, verification by the officer, schedule and leave.
10. Admin and medical lead: doctor approval queue, the settings Phase 1 reads, rule data with versions, danger-sign and helpline lists, consent log, audit log, sample-data mode.

**Screen inventory for Phase 1**
- Public (mobile-web first): home, how it works, specialities, doctor directory + filters, doctor profile (BMDC number + "checked on" date), fees page (values from settings), FAQ, terms / privacy / refund, emergency information page (reachable from every page).
- Patient: phone sign-in + code (error, lockout, resend states), language, terms + consent, profile setup, dependant add, profile switcher with PIN, booking steps (5 to 6 screens), danger-sign interstitial, appointments list with status chips, waiting room + device check, doctor-late state, in-call (video, audio-only, reconnecting, document viewer, chat, guest banner), "doctor is finishing", prescription view (drug names in capitals, Bangla or English directions, QR, revoked state), paused-consult upload, record vault (list, document detail, upload, OCR confirm marked "unverified"), notifications, data rights (download, delete request, recording request, withdraw consent), devices and sessions.
- Doctor console (desktop first, tablet usable): registration, pending verification, schedule and slots, today's queue (intake summary, danger flags, uploads ready), patient chart (allergies and current medicines always visible, "some records hidden" notice), in-call doctor view (identity, age, adult-present checklist, mode indicator, notes), post-call workspace with prescription builder (allowed / needs video / blocked / interaction feedback, templates), signing, amend or revoke, unsigned-timer warning, emergency outcome.
- Admin / medical lead: dashboard, doctor verification queue (checked by, date, result, re-check due), users and roles, settings (each with change history), specialities, coverage areas, helplines and facilities per area, medicine rule editor (versions, two-person publish), danger-sign list editor, message templates, consent text versions, consent log, audit log viewer, sample-data controls.

### G2 HIGH: Open decisions that block or change Phase 1 screens
| # | Decision | Screens it changes | Source |
|---|---|---|---|
| 1 | What Phase 1 must deliver and whether it goes public | everything | A5, B1, F1 |
| 2 | One terms item vs a separate AI tick; recording covered; registration without the tick | sign-up, consent log, call screen | A4, D1 |
| 3 | Family account model and adult-dependant privacy | sign-up, dependant add, switcher, vault | N1 |
| 4 | Guest join allowed, and its terms screen | in-call, invite flow | D1 |
| 5 | Patient identity level (phone only vs doctor check vs NID) | sign-up, doctor in-call checklist | N5, E2 |
| 6 | Child age, weight rule, adult-present check | dependant add, booking, in-call | N6, M3 |
| 7 | Danger-sign list, emergency-first order, area facilities | intake, interstitial, emergency page | C1, N4, M1, M2 |
| 8 | Dropped-call rules and phone fallback | in-call states, refund screens | C5, N3 |
| 9 | Recording: video or audio; patient access in the first days | prescription/consult detail, data rights | N2, E1b |
| 10 | Report reader "normal / not normal" (switch default) | vault, report detail | A1, M9 |
| 11 | Prescription signature method and required fields | signing, PDF, QR | adviser B5, M4 |
| 12 | Achieved-mode rule and video-minutes threshold | prescription builder feedback | C3, M5 |
| 13 | Service area gating | sign-up, directory | N10, F2 |
| 14 | Public doctor ratings | directory, profile | E3, L7 |
Defaults for design if no answer arrives in time: 2 = separate ticks, both logged; 3 = linked profiles with adult consent; 4 = guest with terms screen; 5 = phone code + doctor check; 7 = emergency first; 9 = no patient playback in Phase 1; 10 = OFF; 13 = open nationwide, Barguna pilot; 14 = hidden.

### G3 MEDIUM: Low-literacy, low-end Android, slow network, accessibility, caregiver needs as design rules
None of the documents turns these needs into rules a designer can test. Proposed rules for the Figma brief:
- Bangla first: body text at least 16 px in a Bengali font that renders conjuncts cleanly, line height at least 1.5; decide once between Bangla and Latin digits; plain words, no medical terms on patient screens.
- Every action is icon plus word (no icon-only buttons); one main action per screen; at most 5 fields per step; a progress bar in booking; voice-note input wherever typing is asked.
- Dose instructions as pictures: morning, noon, night, before or after food, plus the "1+0+1" form people already know; a "read aloud" button later.
- Tap targets at least 48 px; works with system large-font settings; contrast WCAG 2.2 AA; status never shown by colour alone.
- Mobile web first at 360 x 640; test on a 3 GB RAM Android 10 phone (R3 part 3); server-rendered pages, small JavaScript; photos compressed on the phone before upload; uploads resume after a drop; designed states for slow, offline and failed.
- Audio-first call screen: big mute and speaker buttons, a clear network bar, "switching to audio" and "reconnecting" states; on web, scheduled calls rely on an SMS join link (web pages cannot ring when closed).
- Caregiver: a permanent "acting for: <name, age>" bar; switching to another adult's profile asks for that profile's PIN.
- Elderly users: no short timeouts, OTP autofill, a large-text mode.
- Doctor console: bilingual, English drug names, keyboard-light (no reliance on shortcuts), readable on a tablet.
