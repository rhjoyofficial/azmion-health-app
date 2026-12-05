# A1 - Legal and app-store fact-check of R1 (4 Dec 2026)

Re-checked R1, R5 and the adviser sheet against primary sources on 4 Dec 2026. This is research, not legal advice. Bangla statutes and two scanned Bangla notices were machine-read; section numbers still need a lawyer's check against the gazette. "Read by eye" means I looked at the scanned page images myself.

## Changes that matter (most severe first)

1. **NEW, missed by R1: DGDA "Guideline on the Regulation of Artificial Intelligence and Medical Robotics in Healthcare, Bangladesh", Version 1.0, January 2026.** The Health Services Division approved it by memo 45.00.0000.182.06.002.21.(Part-2).58 of 15 Feb 2026, and DGDA posted it on 22 Apr 2026. Its scope covers software as a medical device, including standalone mobile and web apps, and clinical decision support. It requires:
   - risk class A-D and market authorisation before use;
   - extra local validation if the model was not trained on Bangladeshi data (7.1.4);
   - **identifiable patient data on primary servers physically in Bangladesh, with no transfer abroad unless DGDA explicitly authorises it (8.5.4);**
   - MFA, OTP or biometric login for clinicians on tele-consultation systems (8.5.5) and audit logs per user (10.2.3);
   - adverse-event reporting to DGDA (9.2) and patients told when AI is involved (11.1).

   If the AI scribe or the patient helper counts as a medical device, sending call audio to a foreign speech-to-text or LLM service needs DGDA authorisation, even with the patient's consent.
2. **Store rule clashes with the locked consent model.** Apple 2.5.14 (current text, guidelines updated 16 Oct 2026) requires "explicit user consent" and "a clear visual and/or audible indication when recording". Google Play's User Data policy says a prominent disclosure must be inside the app and "Cannot only be placed in a privacy policy or terms of service". Consent buried in the registration terms with no sign during the call is likely to be rejected by both stores. Apple 5.1.2(i), in force since 13 Nov 2025, also needs explicit permission before personal data goes to a third-party AI.
3. **CHANGED: DGDA now issues an Online Pharmacy Licence.** It has its own criteria document (file dated 26 Nov 2025). R1's line "online pharmacies cannot be registered directly" is out of date. The criteria require:
   - a 2-year licence, a Grade A pharmacist and a retail-licensed premises of at least 300 sq ft;
   - a website on a Bangladesh domain, and DGDA access to the database;
   - data that may not be sold or transferred abroad;
   - prescriptions kept for at least 2 years, and complaints closed within 7 days;
   - no controlled drugs, and no advertising without DGDA approval.
4. **NEW law, missed by R1: Bangladesh Telecommunication (Amendment) Act 2026 (Act No. 51 of 2026).**
   - "Telecommunication service" now includes sending or receiving communication "online or through applications" over the internet (s.2(15)(ঙ)).
   - The Act now applies to OTT services and their providers (s.3(1)(ঘ)).
   - s.35(1)(খ) requires a licence to provide telecom services: up to 10 years and/or BDT 300 crore.

   Whether in-app video calling needs a BTRC licence or registration is unsettled. It needs a lawyer's answer.
5. **CHANGED status: the DGHS National Telehealth Guideline is now formally listed on dghs.gov.bd under Publications, dated 08-04-2026.** R1 only had the storage copies. The text is unchanged: para 18 makes it effective "after publication of the notification by the government", and para 17 gives existing services three months to get licensed. I found no notification and no application route. If 8 Apr 2026 counts as publication, the three-month window ended around 8 Jul 2026.
6. **NEW: BMDC notice of 13 Sep 2026.** Doctors promoting their practice on TV, newspapers, Facebook, YouTube or TikTok breach Chapter 3 of the Code of Conduct. If someone else does such publicity for a doctor and the doctor does not stop it, the doctor is held responsible. The notice also warns employing hospitals, clinics and labs. This directly affects ads showing named doctors on the platform (adviser question F1).
7. **NEW: BMDC notice of 20 Jan 2025.** Doctors should show their BMDC registration number on visiting cards, prescription pads, report cards and signboards. DGDA's online pharmacy criteria 6(b) also require the prescription to show the doctor's name, designation, registration number, contact address and date. These belong on every e-prescription template.
8. **PDPA 2026 confirmed. The commencement question R1 left open is narrowed.**
   - The deferral wording counts 18 months from the Act's own issue ("আইনটি জারির পরবর্তী ১৮ মাস"). The Act is dated 10 Apr 2026, so the earliest start for the fines and the Chief Data Officer duty is about 10 Oct 2027.
   - s.36 (fines on directors and officers) is NOT in the deferred list.
   - No regulations have been found, and no gazette forming the National Data Management Authority (Act 80 of 2026, s.9) has been found.
9. **Google Play facts R1 lacked.**
   - Health apps MUST be published from an organisation account, which needs a D-U-N-S number.
   - Doctor-consultation payments "should not use Google Play's billing system" because they are regulated clinical services.
   - A conversational AI chatbot that is a central feature needs in-app user reporting or flagging.
10. **Cyber Security Act 2026 s.9: every private organisation must report a cyber incident to National CERT "without delay" (অনতিবিলম্বে). No hour limit is set.** This answers part of adviser question A5 now.

## Claim table

| # | Claim as written (R1 / sheet) | Verdict | Source (version / date) | Impact |
|---|---|---|---|---|
| 1a | PDPA = Act No. 63 of 2026, 10 Apr 2026; repeals Ordinance 61/2025 and 23/2026 | CONFIRMED | bdlaws.minlaw.gov.bd/act-print-1692.html (header 10 Apr 2026; s.44) | Cite the Act, not the Ordinance |
| 1b | In force from 6 Nov 2025 except s.23 and ss.31-35; 18-month start "unclear" | CONFIRMED, NARROWED | Same, s.1(3): 18 months from the Act's "জারি" | Fines and complaints from about Oct 2027 at the earliest; the duties apply now |
| 1c | Health data is sensitive (s.2(21)-(22)); voiceprint and face are biometric | CONFIRMED | Same, s.2(14), (21), (22) | Recordings are sensitive data |
| 1d | Sensitive data needs specific consent or a s.7 ground (incl. medical duties, contract) | CONFIRMED (Act says "specific consent") | Same, s.7 | Bundled registration consent is a risk |
| 1e | Children under 18; parent or guardian consent | CONFIRMED; procedure left to regulation | Same, s.2(19), s.9 | Family profiles need a guardian consent record |
| 1f | Rights: access, portability, correction (30 days), erasure, propagation to backups with an immutable log | CONFIRMED; response times left to regulation | Same, ss.10-14 | Admin request workflow plus erasure log |
| 1g | Breach notice to the Authority; time limit by regulation; no duty to tell patients | CONFIRMED | Same, s.20 | Draft the procedure now; fill in the hours later |
| 1h | No general localisation; transfer abroad allowed with consent or contract (s.29(3)); destinations prescribed (s.29(4)) | CONFIRMED (for the PDPA only) | Same, s.29 | Overridden in practice by the DGDA AI guideline 8.5.4 and the DGHS guideline |
| 1i | Fines: BDT 25 lakh (50 lakh for significant fiduciaries); no imprisonment | CONFIRMED; s.36 not deferred | Same, ss.32-36 | As R1 |
| 1j | Authority formed? Regulations? | NOT FOUND | No gazette or press found (searched 4 Dec 2026); NDM Act s.9 needs a gazette notification | Keep the adviser D3 question |
| 1k | National Data Management Act = Act 80 of 2026 | CONFIRMED. Adds s.30(6): institutions to connect databases to NRDEX "within a reasonable time" set by regulation; s.27 binding directions; s.42(2) fine up to BDT 25 lakh | act-print-1709 (10 Apr 2026; deemed 6 Nov 2025) | Possible future duty to connect |
| 1l | Cyber Security Act = Act 81 of 2026, deemed 21 May 2025; s.20 omitted by Act 99 of 2026 | CONFIRMED | act-print-1710 | Incident reporting duty applies now (bullet 10) |
| 2a | DGHS telehealth guideline: apps need a licence; health data "seated" in Bangladesh; overseas cloud prohibited unless the cloud has a Bangladesh data centre | CONFIRMED wording; status CHANGED (now formally published) | dghs.gov.bd publication page dated 08-04-2026; PDF .../office-dghs/2026/5/652e4061...pdf, para 17-18, principles 6 and 10, 12.1.1(c) | Design for an in-country primary store |
| 2b | Licensing regime operating? | NOT FOUND | No notification, portal or issued licence found | Keep adviser question A1 and add the clock question |
| 3 | No BMDC telemedicine update after July 2020 | CONFIRMED | bmdc.org.bd Downloads still lists "BM&DC Telemedicine Guidelines, July 2020" (checked 4 Dec 2026); BMDC Act 2010 shows no amendment (act-print-1065) | R5 stands. Add the two new notices (bullets 6-7) |
| 4a | D&C Act 2023 s.2(33): medical device includes software | CONFIRMED ("সফটওয়্যার"). Also s.2(5)(খ): "drug" includes medical devices, so s.22 registration and marketing authorisation before sale apply by inference | act-print-1447 (Act 29 of 2023, 18 Sep 2023) | The AI may need registration |
| 4b | s.14(2): internet sale or display of drugs needs a licence | CONFIRMED | Same | Medicine catalogue in the app needs a licence |
| 4c | s.40(d) antibiotics need a prescription; s.45 pharmacist; s.71 ads need prior approval | CONFIRMED | Same; DGDA notice dated 15 Jun 2026 (posted 17 Jun 2026) enforces s.71 on social media | No drug claims in marketing |
| 4d | DGDA: online pharmacy cannot register directly (TBS 2023); no e-pharmacy rule 2024-26 | CHANGED | dgda.gov.bd/pages/files/695b977935ce18e1c05ae8c7 (criteria PDF created 26 Nov 2025) | Bullet 3; a partner or subsidiary needs this licence |
| 4e | No official DGDA position on software as a medical device | CHANGED | DGDA AI and Robotics guideline v1.0, Jan 2026 (.../office-dgda/2026/3/33cd4d6a...pdf; read by eye, ss.4-12) | Bullet 1 |
| 5a | ICT Act 2006 ss.5-7, 9: e-signature "in the prescribed manner" | CONFIRMED; no amendment after 2018 shown | act-print-950 | Signature method still for the lawyer (B5) |
| 5b | No e-prescription signature rule found | CONFIRMED NOT FOUND | - | But see bullet 7: registration number required on the prescription |
| 6a | Children Act 2013 | CONFIRMED child = under 18 (s.4). No medical-consent or recording rule; s.81 limits publishing a child's identity only in case contexts | act-print-1119 | PDPA s.9 is the operative rule |
| 6b | Mental Health Act 2018 (not in R1) | NEW | act-print-1273 (Act 60 of 2018): "treatment" includes advice under a psychiatrist (s.2(6)); private "mental hospital" incl. clinics and treatment centres needs a licence (s.8); patient records may not be made public without consent (s.9); guardian consent for minors (s.11) | Ask before offering psychiatry or counselling |
| 7a | Insurance Act s.8: registration needed for insurance business | CONFIRMED | act-print-1037 (Act 13 of 2010) | Cover must sit with an insurer |
| 7b | Commission only to agents or brokers (s.58(1)) | CONFIRMED; fine up to BDT 1 lakh (s.59(6)) | Same | No commission without agent or broker status |
| 7c | Microinsurance framework draft; no insurtech guideline | No final found (not re-checked at IDRA) | Search 4 Dec 2026 | Unchanged |
| 8a | Apple 1.4.1 medical apps | CONFIRMED: "remind users to check with a doctor"; send the regulatory clearance link if any | developer.apple.com/app-store/review/guidelines (Last Updated 16 Oct 2026) | Disclaimer text plus DGDA status |
| 8b | Apple 2.5.14 recording | CONFIRMED: consent plus a visual or audible indicator | Same | Bullet 2 |
| 8c | Apple 5.1.1(ix) legal entity | CONFIRMED: "should be submitted by a legal entity that provides the services" | Same | The company that provides care must own the account |
| 8d | Apple 5.1.2(i) third-party AI | CONFIRMED; added 13 Nov 2025 | Same; TechCrunch 13 Nov 2025 | Separate in-app AI consent screen |
| 8e | Apple 5.1.3 health | CONFIRMED; (ii) "may not store personal health information in iCloud" | Same | No iCloud backup of records |
| 8f | Apple 3.1.3(d): paid consultations exempt from in-app purchase | CONFIRMED: "medical consultations" named; one-to-few and one-to-many must use in-app purchase | Same | bKash or card is fine for 1:1. Group sessions and the in-app balance need care |
| 8g | Apple 5.1.1(v) account deletion in the app | CONFIRMED | Same | Build it |
| 9a | Play health apps need an organisation account | CONFIRMED ("You must choose an organization account") plus D-U-N-S | support.google.com/googleplay/android-developer/answer/13634885 (accessed 4 Dec 2026, undated) | Get the D-U-N-S number early |
| 9b | Health apps declaration and medical-device proof | CONFIRMED; non-device apps put "not a medical device..." in the description | answer/16679511 | Choice depends on the DGDA status |
| 9c | AI-generated content policy | CONFIRMED: a central chatbot needs in-app flagging | answer/13985936 | Report button in the helper |
| 9d | Prominent disclosure for the microphone and camera | CONFIRMED: in-app, affirmative, not only in the terms; applies to third-party AI | answer/10144311 | Bullet 2; Data safety form; deletion link |
| 9e | Play Billing for consultations | CONFIRMED NOT required: clinical services "should not use Google Play's billing system" | answer/10281818 | Use the BD payment gateway |
| G1 | PSO Regulation (draft 4 Nov 2025) final? | CANNOT VERIFY | No final found; bb.org.bd draft PDF | Keep adviser question G1 |
| R1-6b | Telecom Act s.71: eavesdropping on "two or more other persons", 2 years / BDT 1.5 crore | CONFIRMED wording. Substituting footnote not visible; most 2026 footnotes cite Act 51 of 2026 | act-print-857 | As R1 |

## Missed rules (not in R1 or the adviser sheet)

1. **DGDA AI and Robotics guideline v1.0 (Jan 2026).**
   - Pre-market file: intended use, technical documents, training-data description, cybersecurity assessment.
   - Standards: ISO 13485, ISO 14971 and IEC 62304, on request (8.6.2).
   - Post-market: change control for model updates, with prior DGDA authorisation for significant changes (9.3.3).
   - DGDA may run a sandbox or grant conditional approval (12.3). Use this as the route for a pilot.
   - Patient consent may not be needed where the AI only assists and the clinician takes full responsibility (11.2.3). Patients must still be told the AI is involved (11.1.2).
2. **Telecom (Amendment) Act 2026.** App-based communication and OTT now fall inside the Act. The s.35 licence question is open. s.97ক obliges telecom service providers to help with lawful interception.
3. **DGDA Online Pharmacy Licence criteria.** See bullet 3. They also cover:
   - Only the patient or the patient's legal guardian may order against a prescription.
   - Contracts are required with any third-party platforms.
   - Prior DGDA approval is needed to change the hosting domain or to move from website to app (10).
4. **BMDC notices of 20 Jan 2025 and 13 Sep 2026.** Registration number on the prescription; a doctor is liable for promotion others do for him or her.
5. **Consumer Rights Protection Act 2009.** "Service" expressly includes health services (s.2(22)). The Act punishes:
   - false advertising (s.44: 1 year / BDT 2 lakh);
   - not providing a promised service (s.45: 1 year / BDT 50,000);
   - a service provider's negligence that harms money, health or life (s.53: 3 years / BDT 2 lakh).

   Source: act-print-1014. The company, not only the doctor, may be the "service provider".
6. **Digital Commerce Operation Guidelines 2021 (secondary sources only).**
   - A Digital Business ID (DBID) is required.
   - After a failed or late service paid in advance: full refund within 10 days through the original payment channel.

   This conflicts with "refunds first to an in-app balance" (adviser G2/G3).
7. **Tax on foreign vendors (secondary sources only).** Payments for foreign cloud, speech-to-text and LLM services: reverse-charge VAT at 15% and bank deduction at remittance; non-resident withholding tax; Bangladesh Bank rules for card or remittance payments abroad. A secondary report also says registered startups are VAT-exempt to 2035 (Budget 2026-27). Ask the accountant.
8. **DGHS licensing of physical facilities moved to 2-year licences from FY2026-27.** It needs Department of Environment location clearance and a separate narcotics licence (bdnews24, 11 Aug 2026). This matters only if the platform adds a physical clinic or lab.
9. **National e-health platform pilot ordered (Bonik Barta, 22 Aug 2026).** The DGHS guideline already makes an API link to the national records exchange (NDHIE/SeHR) mandatory. Plan the interface so it can be added.

## Questions the lawyer sheet should add

1. Does the DGDA AI and Robotics guideline (v1.0, Jan 2026, approved 15 Feb 2026) bind private platforms, and under which power? Is (a) the AI scribe that drafts notes and prescriptions, or (b) the helper that reads report values against reference ranges, an "AI medical device"? Which class? Is market authorisation needed before go-live, or can a DGDA sandbox be used?
2. Under 8.5.4, may consultation audio or transcripts go to a speech-to-text or LLM provider abroad at all? How is "explicit DGDA authorisation" obtained? Is an in-country model the only safe option?
3. Telecom (Amendment) Act 2026: does in-app audio and video calling make the company a "telecommunication service" or OTT provider needing a BTRC licence or registration? Is a licensed carrier or CPaaS relay enough?
4. DGHS guideline: has the government notification under para 18 been issued? If not, does the 8 Apr 2026 posting start the three-month licensing clock in para 17?
5. Online Pharmacy Licence: must the platform itself hold it to show medicines, or may it link to a licensed partner? Do the Bangladesh-domain and no-data-abroad conditions reach the platform?
6. BMDC notice of 13 Sep 2026: what may the platform publish about named doctors (profiles, ratings, ads, discounts) without exposing them to discipline?
7. Consumer Rights Protection Act s.53 and s.45: is the platform company liable as the "service provider" for a doctor's negligence or a failed consultation? How should the terms and doctor contracts divide that risk?
8. Do the Digital Commerce Operation Guidelines (refund within 10 days through the original channel, DBID) apply to a health-service platform?
9. Mental Health Act 2018 s.8: does tele-psychiatry or tele-counselling need a licence, and who may give counselling?
10. National Data Management Act s.30(6): is a duty to connect to the national data exchange (NRDEX) expected for health platforms?
11. Accountant: reverse-charge VAT and withholding tax on foreign cloud and AI bills; eligibility for the reported startup VAT exemption to 2035.

**Product note, not a legal question:** the two store rules in bullet 2 are certain today. The recording indicator and the in-app AI consent screen are needed whatever the lawyer says.
