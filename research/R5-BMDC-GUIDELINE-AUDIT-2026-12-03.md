# R5: BMDC Telemedicine Guidelines (July 2020), read directly, audited against our plan

Source: `H:\BMDC_Telemedicine_Guidelines_July2020.pdf` (given by Joy 3 Dec 2026; 41 pages, all read by me page by page as images). Read-only audit. This closes the R1 gap (bmdc.org.bd returned 403).
NOT verified: that this file is the current official version (s.8.1 and s.5.7.4 say BMDC may change the medicine lists "from time to time"; no amendment after 2020 was found by R1), and its legal force (it says it is published under the BM&DC Act 2010; penalties run through that Act, s.5.8.1.5). A lawyer and a senior doctor must confirm every reading below.

## A. What the guideline says (section numbers as printed in the body, not the table of contents)

| # | Section | Rule (short, my words unless quoted) |
|---|---|---|
| 1 | 1 | Registered Medical Doctor = MBBS / BDS registered with BMDC under Act 61 of 2010. |
| 2 | 3.4 | "The practice of telemedicine is limited within the territory of Bangladesh only." |
| 3 | 3.5 | "All doctors intending to provide consultation through telemedicine must complete an online course on telemedicine" (to be developed by BMDC; whether it exists: unknown). |
| 4 | 3.6.2 | Three delivery domains: live video, store and forward (asynchronous), remote monitoring. Text and chat are valid modes (3.6.3.1). |
| 5 | 3.6.3.3, 6.4 | Emergency: first aid, life-saving measure, counselling, referral; "In all cases of emergency, the patient must be advised for an in-person interaction ... at the earliest." |
| 6 | 5.2.1-5.2.2 | Not anonymous. Doctor verifies the patient (name, age, address, email, phone, ID). There must be a mechanism for the patient to verify the doctor's credentials and contact details. |
| 7 | 5.2.3 | For a prescription the doctor must explicitly ask the age. A minor may consult only with an adult whose identity is ascertained. |
| 8 | 5.2.4 | Doctor begins by stating name and qualifications. |
| 9 | 5.2.5, 5.8.2 | Doctor keeps: prescriptions, e-receipts, the log of the interaction (phone, chat/text, video logs), patient records, reports, images, "for the period as prescribed from time to time" (no period given). |
| 10 | 5.4, 5.4.1 | "Patient consent is necessary for any telemedicine consultation. The consent must be explicit." Any form (email, text, audio/video statement); doctor "must record this in his patient records". Annexure 1 = consent form (right to withdraw, right to inspect all information obtained and recorded). All 3 flow charts carry a "Consent: Explicit" step in every consult; 6.1.1.1(2) and 6.1.2.1(2): patient initiates "and thereafter explicit consent is to be given". |
| 11 | 5.5.1 | If information is inadequate (e.g. lab tests needed) "the consult may be considered paused and can be resumed at the rescheduled time". |
| 12 | 5.6.1-5.6.2 | First consult = first time with this doctor, or a different condition. Follow-up = SAME doctor within 6 weeks of the previous IN-PERSON consultation, same condition; not a follow-up if new symptoms or the doctor does not recall the context. |
| 13 | 5.7.2 vs 5.7.3 | Health education = health promotion and prevention messages (diet, activity, smoking, infections, immunisation, exercise, hygiene, mosquito control). Counselling = "specific advice given to patients" (food restrictions, do's and don'ts on a drug, use of a hearing aid, home physiotherapy, advice for new investigations). |
| 14 | 5.7.4 | Prescribing has the same accountability as in person. "Prescribing Medicines without an appropriate diagnosis/provisional diagnosis will amount to a professional misconduct." |
| 15 | 5.7.4 table | List O: any mode, any consult. List A: VIDEO; first consultation, or follow-up for continuation (refill). List B-1: any mode, FOLLOW-UP (add-on to medicines given at an in-person consult). List B-2: doctor/medical graduate present with the patient. Prohibited: "Any Narcotic and Psychotropic substance listed in the Narcotic Drugs and Psychotropic Substances Act". |
| 16 | 5.7.5 | Prescription per BMDC conduct regulations and the Drugs and Cosmetics Act. Photo/scan/digital copy of a signed prescription or e-Prescription by email or any messaging platform. If sent directly to a pharmacy the doctor "must ensure explicit consent of the patient that entitles him/her to get the medicines dispensed from any pharmacy of his/her choice". |
| 17 | 6.1.1.1(5) | "name of the drug must be written in capital letters. The directives may be in Bengali or English according to the choice of the patient." |
| 18 | 5.8.1.3 | Doctor is not responsible for a confidentiality breach caused by a technology breach => the platform carries it. |
| 19 | 5.8.1.4 | Misconduct examples: insisting on telemedicine when the patient wants in-person; misusing patient images/data; prescribing from the restricted list; "Soliciting patients for telemedicine through any advertisements or inducements". |
| 20 | 7.1-7.3 | Platform is "obligated to ensure" doctors are BMDC-registered; due diligence before listing; must show "name, qualification and registration number, contact details of every Registered Medical Doctor"; must report non-compliance to the BMDC Executive Committee. |
| 21 | 7.4 | "Technology platforms based on Artificial Intelligence/Machine Learning are not allowed to counsel the patients or prescribe any medicines to a patient. Only a Registered Medical Doctor is entitled to counsel or prescribe and has to directly communicate with the patient in this regard. While new technologies such as Artificial Intelligence, Internet of Things, advanced data science-based decision support systems etc. could assist and support a Registered Medical Doctor on patient evaluation, diagnosis or management, the final prescription or counselling has to be directly delivered by the Registered Medical Doctor." |
| 22 | 7.5 | Platform must have "a proper mechanism ... to address any queries or grievances". |
| 23 | 7.6 | "BM&DC may designate the technology platform as blacklisted, and no Registered Medical Doctor may then use that platform to provide telemedicine." |
| 24 | 6.2 | Health-worker model: nurse / mid-level practitioner with the patient connects to the doctor. |
| 25 | Annexure 2 | Lists are by GROUP: "Medicine related to the same group can be prescribed by the doctor considering the efficacy and safety". List O 1-80 (numbers 60-69 missing), List A 1-73, List B-1 1-34, List B-2 = all approved allopathic medicines except those prohibited by law. |

## B. Our plan against it

| Item | Verdict | Why / fix |
|---|---|---|
| Doctor co-pilot (brief, listening, drafts; doctor signs) | GREEN | 7.4 expressly lets AI "assist and support" the doctor. Final prescription and counselling must go out from the doctor. |
| AI-drafted patient instructions | GREEN if doctor sends | They are counselling (5.7.3): the doctor must review and deliver them in his/her own name. |
| Patient chatbot, general health education + which type of doctor | GREEN (likely) | 7.4 bars AI from counselling and prescribing, not from general health education (5.7.2 type). Keep answers general. |
| Patient chatbot giving advice specific to THIS patient (reads profile, "small guidelines", advice on their medicines) with an AI note at the end | RED | That is "specific advice" = counselling (5.7.3), barred to AI by 7.4. A disclaimer does not change who delivered it. Sanction = blacklist (7.6). Fix = D2 level 2: AI prepares, a registered doctor reviews and replies in his/her own name. Text is a valid mode and List O may be prescribed in any mode, so a text micro-consult is lawful and can even carry a List O prescription. |
| Chatbot naming medicines to take | RED | Prescribing by AI (7.4). Only inside the doctor-reviewed path. |
| Instant GP starts a blood-pressure / diabetes medicine for a new tele-only patient | AMBER-RED | Amlodipine, Atenolol, Losartan, Metformin, Insulin, Levothyroxine etc. are List B-1 = follow-up to an IN-PERSON consult with the same doctor within 6 weeks. Tele-only allows List O (any mode) + List A (video) + refill of earlier medicines (table footnote 2). Needs a doctor's and lawyer's reading; a hybrid (partner clinics) model widens what can be prescribed. |
| Prescription rule engine | AMBER | Must be DATA, not code: lists change (8.1), are by drug GROUP (Annexure 2 heading), and the annex is internally inconsistent: List O holds antipsychotics/antidepressants (haloperidol, chlorpromazine, risperidone...), List A holds tramadol, zolpidem, methylphenidate, phenobarbitone, B-1 holds clonazepam, diazepam, while the prohibited row bans narcotics and psychotropics. The Narcotics Control Act schedule must be laid over it. Needs a medical lead to own the table. Also force: diagnosis field required (5.7.4), drug name in CAPITALS, directions in Bangla or English by patient choice (6.1.1.1). |
| Consent to the consultation itself | MUST BUILD | Explicit, per consult, recorded in the patient record (5.4, all flow charts). Separate from locked decision D1 (AI listening). |
| Family profiles / child consults | MUST BUILD | Minor only with an identified adult present (5.2.3). |
| Doctor onboarding | MUST BUILD | BMDC number checked, shown with name, qualification, contact (7.2); telemedicine course certificate if the course exists (3.5); doctor states name + qualification at the start (5.2.4). |
| Post-call async workspace + free report follow-up | GREEN, supported | 5.5.1: the consult may be "paused" for lab tests and resumed. Matches the market gap (users hate paying again to show reports). |
| Medicine ordering from the e-prescription | AMBER | Explicit patient consent before sending to a pharmacy, and the patient stays free to use any pharmacy (5.7.5): prescription must be downloadable, never locked to our partner. |
| Bionic perks (discounts, free follow-ups for shop customers) + advertising | AMBER | 5.8.1.4 lists "Soliciting patients for telemedicine through any advertisements or inducements" as doctor misconduct. Every competitor advertises the platform, so practice is looser than the text; still: advertise the service, never individual doctors, and get a lawyer's reading on perks = inducement. |
| Patients abroad (expatriates) | AMBER | 3.4: practice limited to Bangladesh territory. Decide and state: service for patients inside Bangladesh. |
| Support / complaints | MUST BUILD | 7.5 grievance mechanism (also the top market complaint). |
| Records | MUST BUILD | Interaction log, prescriptions, receipts, reports kept and available to the doctor (5.2.5, 5.8.2); retention period not stated => set one with the lawyer. |
| Emergency handling | GREEN | Danger-signs band (warning first, connect to a doctor, advise in-person care) matches 3.6.3.3 / 6.4. |

## C. Defects in the document itself
- Table of contents numbering does not match the body (TOC 3 = Technology; body 3 = Telemedicine applications, 4 = Technology, ... 8 = Special responsibilities).
- 5.7.5 says a sample prescription format is in Annexure 2; Annexure 2 holds only the medicine lists. No sample format in this copy.
- Cross-reference "(4.1.1)" on p.21 points nowhere (should be 6.1.1).
- List O numbering jumps 59 to 70. "Letrozole" appears twice in List A (41, 57). Spellings: Muconazole, Mephenemic, Flucionide, Clofranil, Levatinib.
- 3.2: "will have privileged access only" is unclear.

## D. R1 secondary claims now confirmed from the primary text
Registered doctors only (7.1), explicit consent (5.4), identification (5.2), lists O / A / B and prohibited (5.7.4), 6-week follow-up window (5.6.2; R1 missed that it counts from an IN-PERSON consult), AI clause (7.4, verbatim above), advertising/inducement (5.8.1.4).
