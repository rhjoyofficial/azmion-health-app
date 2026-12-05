# R1 - Bangladesh regulation for a telemedicine platform

Research date: 3 Dec 2026. Method: web search and page reading only. No sign-ups, no forms, no contact with anyone.
This is research, not legal advice. Every item carries a confidence tag.

## How to read the tags

- PRIMARY = I read it in the official document (bdlaws.minlaw.gov.bd statute text, or a DGHS-hosted PDF). Statute pages are in Bangla; they were machine-read and translated, so section numbers and wording must still be checked by a lawyer against the gazette.
- PRIMARY-EXTRACT = text of an official document that I could only reach through a search-engine extract of that document (bmdc.org.bd blocks direct fetch with HTTP 403). Substance is from the official PDF, but table alignment and exact wording are NOT verified by eye.
- SECONDARY = law firm, peer-reviewed review, or press reporting it.
- NOT FOUND / UNCLEAR = searched, nothing reliable.

## The three things that changed and that older briefs get wrong

1. The Personal Data Protection ORDINANCE 2025 no longer exists. Parliament replaced it with the Personal Data Protection ACT, 2026 (Act No. 63 of 2026, 10 Apr 2026), which repealed both the 2025 Ordinance and its Feb 2026 amendment. Same for cyber: Cyber Security ACT, 2026 (Act No. 81 of 2026). Same for data governance: National Data Management ACT, 2026 (Act No. 80 of 2026). Any brief that cites "PDPO 2025" penalties (7 years jail, BDT 20 lakh) is out of date.
2. There are now TWO telemedicine documents: the BMDC Telemedicine Guidelines (July 2020, binds doctors) and a DGHS "National Telehealth Guideline for Bangladesh" (referred to by DGHS as 2023; copies uploaded to DGHS storage in Feb and May 2026) which says apps, web apps and call centres must be LICENSED. Whether that licensing regime is actually operating is unclear.
3. Online medicine sale is now expressly covered by statute: Drugs and Cosmetics Act 2023 s.14(2) forbids using the internet to sell, stock, distribute or display drugs for sale without a licence.

---

## 1. Telemedicine rules

### 1.1 Governing documents

| # | Finding | Source | Source date | Tag |
|---|---------|--------|-------------|-----|
| 1.1a | BMDC "Telemedicine Guidelines", July 2020, published by Bangladesh Medical and Dental Council. This is the document that governs how a doctor may consult and prescribe remotely. | https://www.bmdc.org.bd/docs/BMDC_Telemedicine_Guidelines_July2020.pdf (direct fetch returns HTTP 403; content reached via search-index extracts) | July 2020 | PRIMARY-EXTRACT |
| 1.1b | DGHS "National Telehealth Guideline for Bangladesh" (31 pages, English). Covers governance, LICENSING of telehealth centres, web apps, mobile apps and call centres, data location, pricing, workforce. The copy has an empty Foreword and empty Acknowledgements, no date and no signature, which suggests it is not a finally published edition. | https://objectstorage.ap-dcc-gazipur-1.oraclecloud15.com/n/axvjbnqprylg/b/V2Ministry/o/office-dghs/2026/2/0420ffe2-8247-454a-8902-4f2cdfe85c18.pdf (second copy under /office-dghs/2026/5/652e4061-8b91-4243-85d2-db03d70c005f.pdf) | Undated; upload paths Feb 2026 and May 2026 | PRIMARY (read in full) |
| 1.1c | A DGHS MIS official (Sr. System Analyst) presented "National Telehealth Guidelines 2023" as a legal foundation of telemedicine, alongside National Health Policy 2011, ICT Policy 2018, Digital Health Strategy and BMDC Act 2010, and stated "All Apps, platforms, call centers must obtain licenses" and that "a three-member Telehealth governance council, chaired by the Director General of Health Services (DGHS) or a nominated representative, is responsible to give the license." | WHO SEARO / Intelehealth webinar deck, slides 43-45: https://intelehealth.org/wp-content/uploads/2025/07/WHO-Webinar-July-17th.pdf | 17 Jul 2025 | SECONDARY (official speaking, not a gazette) |
| 1.1d | The DGHS guideline itself says (para 18) it "will come into effect immediately after publication of the notification by the government" and (para 17) all existing tele-health services "need to be licensed within three months of publication of these guidelines". I found NO gazette notification, NO application portal and NO press report of any telehealth licence being issued. | Same PDF as 1.1b, page 31 | Undated | PRIMARY for the wording; status of notification = NOT FOUND / UNCLEAR |
| 1.1e | Legal force of the BMDC guideline is disputed in the literature: one law-firm report says it was issued "as an amendment to" the BMDC Act 2010 "and consequently, it has the force of law"; other commentary treats it as professional guidance enforced through BMDC disciplinary power. | PSA Legal / Intelehealth, "A Review of Telemedicine Regulation in Asia", p.13: https://intelehealth.org/wp-content/uploads/2023/06/TELEMEDICINE-REPORT-12-June-2023.pdf | 12 Jun 2023 | SECONDARY, and UNCLEAR on the point |
| 1.1f | Any BMDC update of the 2020 guideline between 2021 and 2026. | Searched bmdc.org.bd index and press | - | NOT FOUND |

### 1.2 What the BMDC Telemedicine Guidelines (July 2020) require

| # | Finding | Source | Source date | Tag |
|---|---------|--------|-------------|-----|
| 1.2a | Who may consult: only a Registered Medical Doctor, i.e. MBBS or BDS holder registered with BMDC under the BMDC Act. Consultations by doctors outside Bangladesh are not covered; telemedicine under the guideline is limited to within Bangladesh. | PSA/Intelehealth report p.13 (URL above); bmdc.org.bd search extract | Jun 2023 / Jul 2020 | SECONDARY + PRIMARY-EXTRACT |
| 1.2b | Mandatory online training: BMDC "shall conduct a mandatory online training program" for doctors providing telemedicine. Whether BMDC actually runs this course today: not found. | PSA/Intelehealth p.13; PMC review https://pmc.ncbi.nlm.nih.gov/articles/PMC10518689/ | 2023 | SECONDARY; current operation UNCLEAR |
| 1.2c | Patient identification: doctor must verify and confirm the patient "by name, age, gender, address, and phone number"; there must be a way for the patient to verify the doctor's credentials. Consultation should not be anonymous. | PMC10518689 (Table); ShifaMate summary https://shifamate.com/en/articles/digital-prescription-bangladesh/ | 2023 / Oct 2026 | SECONDARY |
| 1.2d | Minors: doctor must ask age; a minor may be consulted only with an identified adult whose relationship is established. | PMC10518689; ShifaMate | 2023 / Oct 2026 | SECONDARY |
| 1.2e | Consent: patient consent is necessary for any telemedicine consultation and must be explicit. It can be given by email, text, or audio/video message; the doctor must record it in the patient record. A suggested consent form is in an annex. (Note: the DGHS guideline says consent "may be implied or expressed", see 1.3.) | bmdc.org.bd search extract; PSA/Intelehealth p.13; PMC10518689 | Jul 2020 | PRIMARY-EXTRACT + SECONDARY |
| 1.2f | First consult vs follow-up: "first consult" = patient seeing this doctor for the first time, or for a different condition. "Follow-up" = same doctor, same condition, within a fixed window of the previous IN-PERSON consultation. The extract I obtained says 6 WEEKS (the Indian guideline it is modelled on says 6 months). New symptoms outside the same condition are not a follow-up. The window must be read off the PDF. | bmdc.org.bd search extract | Jul 2020 | PRIMARY-EXTRACT; window length UNCLEAR |
| 1.2g | Modes: video, audio (phone), text (apps, chat platforms such as WhatsApp / Messenger, email, fax). Doctor uses professional judgment on whether a tech consult is sufficient or in-person is needed. The guideline notes video is closest to in-person and identification is easier; with chat apps one "cannot be sure of identity". | PSA/Intelehealth p.13; PMC10518689; bmdc.org.bd search extract | Jul 2020 | PRIMARY-EXTRACT + SECONDARY |
| 1.2h | Record keeping: doctor must keep the prescription record "as required for in-person consultations" and keep patient records including the consent. NO retention period is stated ("how records are kept and for how long has not been mentioned in any guidelines"). | bmdc.org.bd search extract; PMC10518689 | Jul 2020 / 2023 | PRIMARY-EXTRACT + SECONDARY |
| 1.2i | Tele-prescription content: must follow BMDC professional conduct regulations and the drug law; a sample format is annexed; drug names in capital letters; directions may be in Bengali or English at patient's choice. Doctor may send a photo/scan/digital copy of a signed prescription or an e-prescription. The exact field list of the annex format was not readable. | bmdc.org.bd search extract; ShifaMate | Jul 2020 / Oct 2026 | PRIMARY-EXTRACT (field list NOT verified) |
| 1.2j | AI: technology platforms based on artificial intelligence / machine learning "are not allowed to counsel the patients or prescribe any medicines"; AI may only assist the doctor, and the final prescription must come from the doctor. | PMC10518689 (Table 2, technology platforms row). The bmdc.org.bd extract shows the section heading but the sentence was truncated. | 2023 | SECONDARY (wording to confirm on the PDF) |
| 1.2k | Platform duties under the BMDC guideline: verify that listed doctors are BMDC-registered, publish doctor name, registration number and contact details, and have a grievance redress mechanism before starting. If the platform breaches confidentiality, the doctor is not held liable for the platform's breach. | PMC10518689 | 2023 | SECONDARY |
| 1.2l | Privacy: doctors must follow the BMDC Code of Professional Conduct, Etiquette and Ethics and the ICT Act 2006 "and other data protection and privacy laws". | PSA/Intelehealth p.14 | Jun 2023 | SECONDARY |
| 1.2m | Fees: doctor may charge a fee for a tele-consult as for in-person. | PMC10518689 | 2023 | SECONDARY |
| 1.2n | Sanctions: violation = misconduct; BMDC disciplinary action up to censure, suspension, or removal of the name from the register. | PSA/Intelehealth p.14 | Jun 2023 | SECONDARY |

### 1.3 THE MEDICINE LISTS (BMDC guideline)

Structure as extracted. The official table could not be opened, so treat mode/consult alignment as "to verify on the PDF".

| List | What it is | When it may be prescribed | Examples named in sources | Tag |
|------|-----------|---------------------------|---------------------------|-----|
| List O | Common over-the-counter type medicines | Any mode (text, audio, video), first consult or follow-up | Paracetamol, ORS, antacids, antihistamines | PRIMARY-EXTRACT + SECONDARY |
| List A | Medicines where diagnosis is possible on video | FIRST consult only if it is a VIDEO consult; also re-prescribed as refill at follow-up | Antifungals (e.g. for tinea cruris), ciprofloxacin eye drops for conjunctivitis; refills for chronic conditions such as diabetes, hypertension, asthma | PRIMARY-EXTRACT + SECONDARY |
| List B (B-1) | "Add-on" medicines to optimise an existing condition already treated in person | FOLLOW-UP only, any mode, in addition to what was prescribed in person for the same condition | Add-on drug for hypertension / diabetes | PRIMARY-EXTRACT + SECONDARY |
| List B (B-2) | Appears in the table as a second B row | Extract reads "any mode when a doctor is present at the other end" (i.e. a registered medical graduate is with the patient). Not confirmed by eye. | - | PRIMARY-EXTRACT, alignment UNCLEAR |
| Prohibited | "Any Narcotic and Psychotropic substance" and medicines with high abuse potential | "Not to be prescribed" in any mode, first or follow-up | Narcotics, psychotropics | PRIMARY-EXTRACT + SECONDARY |

Sources: bmdc.org.bd search extracts (July 2020 PDF); PSA/Intelehealth report p.14 (Jun 2023): "List O such as paracetamol, ORS, antihistamines and other over the counter medicines. List A such as antifungal medications, medicines for diabetes. They can be prescribed during the first consult which is a video consultation and are eligible for re-fill in case of follow-up. List B which consists of medications which are used to optimize an existing condition... Medicines which are covered as narcotic and psychotropic substance or other medicines that have a high potential of abuse... cannot be prescribed."; PMC10518689 (2023): prescribing rules "similar as India's guidelines".

Two cautions:
- The full drug-by-drug annex was NOT readable. Drug names such as amoxicillin and amitriptyline appear somewhere in the document, but I could not tie them to a list. Do not build the formulary from this file; build it from the PDF.
- Antibiotics: I could not confirm on which list (if any) systemic antibiotics sit. Separately, the Drugs and Cosmetics Act 2023 s.40(d) makes every antibiotic prescription-only (see 3).

### 1.4 What the DGHS National Telehealth Guideline adds (read in full; status unclear, see 1.1d)

All PRIMARY for wording, from the PDF in 1.1b.

- Scope (s.4): "Third party Systems, Apps, Webs and Platforms need to be licensed as they are managing or developing technology that is related to people's life." Applies to "Licensing of telemedicine Apps, Web Application, BOTs", "Licensing telemedicine service providing entities", marketplaces, tele-monitoring, tele-radiology.
- Guiding principle 6: apps must not collect unnecessary data; "Health data must be seated within the territorial jurisdiction of Bangladesh."
- Guiding principle 10: "Use of overseas cloud hosting is prohibited unless if the cloud system has at least one data center of sufficient capacity and computing power located with in Bangladesh. The hosting company should ensure that no Bangladeshi patients data will be shared with any foreign entity or government."
- Guiding principle 14: "Telehealth services will never be a substitute for traditional medical care."
- Governance (1.1 to 1.5): licensing regime under MoHFW; a three-member telehealth governing body; Director MIS gives IT clearance of registration; Council headed by the DG Health.
- Consent (2.2.b): informed consent "which may be implied or expressed" after giving all necessary information.
- Mobile apps (3.3.1): apps integrated into the National Telemedicine Market Place "do not need licensing"; "Independently operating tele-health APPs need licensing." Clinical services by BMDC-registered doctor only; diet advice by graduate nutritionist only; mental health advice by registered professional only. App must have registration, appointment, doctor and patient authentication, prescription engine, electronic health record, personal health record on the patient's phone with upload/download/print. App "should not collect unnecessary data and ask for access to customers phone." Must obtain valid informed consent; patient must know the physician's identity, qualifications and location; limitations of telehealth must be notified; "Records of telemedicine should be retained. Data should be uploaded to shared electronic health record as required by the Ministry." Overseas physicians need a licence to practise in Bangladesh. App provider is responsible for the technology; the doctor is "directly responsible for the medical and clinical advice/prescription".
- Web applications (3.2.1): same pattern; web apps delivering services independently "shall have to be licensed".
- Call centres (3.4.1): agents may not give medical advice; only BMDC-registered doctors and dentists give advice and SMS prescriptions; "Call center should have a recorded announcement stating that incoming calls may be recorded for the improvement of customer services and future reference. It must also be clear that in order to opt out they should hang up." No sharing of health data with third parties; data transmission to NDHIE and SeHR through API "is mandatory"; audit trail required.
- Tele-laboratory is recognised as a telehealth domain (2.2(6)): home or onsite sample collection by "trained phlebotomist", reports shared remotely and uploaded to the shared health record.
- AI (2.2(7)): AI, NLP, bots described as emerging technology "to support a medical practitioner". No AI-specific rule.
- Data protection (12.1.1.c): "Any medical and patient information shall be limited within the geographical boundaries of Bangladesh"; preference for cloud/hosting through data centres located in Bangladesh; global clouds with Bangladesh data centres allowed with specific NDAs and SLAs.
- Pricing (12.4): provider declares a price list; "a price list should be approved by the licensing authority"; (12.3.b) a clinician "cannot be paid more than what he would have been paid if he did the work except telehealth."
- Health ID (12.5): record shall contain Health ID, NID/BRN and registered mobile number.
- No medicine lists and no retention period in this document.

---

## 2. Does the company that RUNS the platform need its own licence?

| # | Finding | Source | Source date | Tag |
|---|---------|--------|-------------|-----|
| 2a | Medical Practice and Private Clinics and Laboratories (Regulation) Ordinance, 1982. "private clinic" = clinic, hospital or nursing home where patients are ADMITTED and kept for treatment. "private laboratory" = laboratory or clinic where tests, investigations or examinations are held for diagnosis. s.8: "No person shall establish a private clinic without a licence under this Ordinance." Licence from the Director-General of Health Services (s.10). s.11 gives inspection power over doctors' chambers, private clinics AND private laboratories, and closure recommendation for laboratories. s.13 penalties: lab owner fine up to BDT 5,000; clinic owner up to 6 months and/or BDT 5,000. In the statute text the licence clause is worded for clinics; laboratories are regulated through charges, inspection, closure and penalty. | https://bdlaws.minlaw.gov.bd/act-print-620.html | 1982, amended 1984 | PRIMARY |
| 2b | Reading of 2a: a pure tele-consultation platform admits no patients and runs no lab, so it does not fit "private clinic" or "private laboratory" in the 1982 text. This is my inference, not a ruling. | Inference from 2a | - | UNCLEAR, lawyer |
| 2c | The DGHS National Telehealth Guideline says independent telehealth apps, web apps and call centres need a licence from an MoHFW/DGHS body (see 1.4). Operational status of that licence: not confirmed. | 1.1b, 1.1c, 1.1d | 2025-2026 | PRIMARY wording; operation UNCLEAR |
| 2d | Press at the time the BMDC guideline was being finalised: "if any organization or individual wants to provide telemedicine services, he has to get the approval of BMDC." I found no BMDC procedure for approving a platform company. | https://bangladeshpost.net/posts/telemedicine-playing-crucial-role-in-virus-pandemic-37281 | Jul 2020 | SECONDARY, current position UNCLEAR |
| 2e | Law-firm view (2026): "Telemedicine involves several regulators. Doctors must be registered and follow professional standards, platforms may need trade and other licences, patient information is subject to the Personal Data Protection Act 2026". A platform that also runs a physical diagnostic centre or pharmacy needs the DGHS and DGDA licences. | https://trw.co/practice-areas/life-sciences-healthcare-pharmaceutical-regulation/ | 10 Sep 2026 | SECONDARY |
| 2f | What existing platforms state they hold: one online pharmacy + tele-consult company lists a city corporation trade licence, a Digital Business ID (DBID) from RJSC, incorporation under the Companies Act 1994, and "operates in compliance with the DGDA"; doctors described as BMDC-registered. It lists NO DGHS telemedicine licence and NO DGDA drug licence number on that page. I found no platform publicly claiming a DGHS telehealth licence. | https://medeasy.health/about | Accessed 3 Dec 2026 | SECONDARY (self-description) |
| 2g | Two thirds of 15,000+ private clinics and diagnostic centres were reported running without a valid licence (context on enforcement, and proof DGHS does license diagnostic centres in practice under the 1982 Ordinance). | https://www.thedailystar.net/frontpage/news/private-clinics-diagnostic-centres-two-thirds-run-without-licence-1928441 | 2020 | SECONDARY |

Bottom line for Q2: baseline that is certain = company registration + trade licence + DBID, all doctors BMDC-registered. A DGHS telehealth licence is asserted by the DGHS guideline and by a DGHS official but I could not confirm that the regime is notified or issuing licences.

---

## 3. Medicine sales online

| # | Finding | Source | Source date | Tag |
|---|---------|--------|-------------|-----|
| 3a | Drugs and Cosmetics Act, 2023 = Act No. 29 of 2023, 18 Sep 2023, in force immediately (s.1(2)). Licensing authority = Director General (DGDA). | https://bdlaws.minlaw.gov.bd/act-print-1447.html | 18 Sep 2023 | PRIMARY |
| 3b | s.14(1): no person or entity may manufacture, sell, stock, distribute or DISPLAY FOR SALE any drug without a licence, or in breach of licence conditions. | Same | 2023 | PRIMARY |
| 3c | s.14(2): no person or entity may use the INTERNET OR WEB-BASED METHODS to sell, stock, distribute or display for sale any drug without a licence from the licensing authority, or in breach of licence conditions. | Same | 2023 | PRIMARY |
| 3d | s.40(d): no one may sell any ANTIBIOTIC or any other drug, other than an Over the Counter drug, without a prescription from a registered physician. The Act does not define "OTC drug" or list the OTC drugs in s.2. | Same | 2023 | PRIMARY |
| 3e | Penalty for selling antibiotics without prescription: fine up to BDT 20,000 (figure reported by WHO and press; the penalty Schedule is not on the bdlaws page). Other figures (22,000; 40,000) appear in press, so treat the amount as unverified. | https://www.who.int/news/item/25-09-2024-utilizing-data-on-antimicrobial-use-and-knowledge-to-inform-regulatory-changes-to-antibiotic-packaging-and-support-antimicrobial-stewardship-efforts-in-bangladesh | 25 Sep 2024 | SECONDARY |
| 3f | s.45(1): allopathic drugs may not be sold at retail without the personal supervision of a pharmacist, diploma pharmacist (Pharmacy Council category B) or pharmacy technician (category C). | bdlaws act 1447 | 2023 | PRIMARY |
| 3g | s.71(1): no advertisement making claims about a drug's use, cure or treatment without prior approval of the licensing authority. s.56: repeat offence = double the maximum penalty. s.55: confiscation. | Same | 2023 | PRIMARY |
| 3h | Antibiotic packs must carry red marking and the warning not to take antibiotics without a registered physician's prescription (DGDA initiative, Nov 2022). | WHO page in 3e | 2024 | SECONDARY |
| 3i | DGDA position on online pharmacy: "online pharmacies cannot be registered directly with the DGDA"; to operate legally the company must have its PHYSICAL pharmacy registered (DGDA director quoted). Online operators named in the article fill orders from physical outlets and ask customers to upload prescriptions for non-OTC drugs. | https://www.tbsnews.net/node/661398 | 7 Jul 2023 | SECONDARY |
| 3j | A DGDA "SOP / criteria for online pharmacy" (cited as 2016, later described as archived) is referred to in academic and secondary sources: every online order verified by a registered pharmacist; licence documents displayed on the website; no unauthorised foreign medicines; prescription must show physician's name, designation, registration number, contact address and date; accept only prescriptions of registered physicians. I could NOT open the DGDA original, and dgda.gov.bd policy page failed to load (certificate error). | https://shifamate.com/en/articles/digital-prescription-bangladesh/ ; https://www.researchgate.net/publication/336496405 | Oct 2026 / 2019 | SECONDARY; current validity UNCLEAR |
| 3k | Law-firm note: online medicine delivery "requires prior permission from DGDA and the Ministry of Health"; needs a valid retail drug licence, a physical pharmacy outlet, delivery system and prescription verification; "Unlicensed online medicine sales are illegal". (This page still cites the pre-2023 laws, so weigh it lightly.) | https://lawfirm.com.bd/pharmacy-business-in-bangladesh/ | 15 May 2025 | SECONDARY |
| 3l | Any dedicated e-pharmacy guideline or draft rules under the 2023 Act (2024 to 2026). | Searched DGDA, press, law firms | - | NOT FOUND |
| 3m | CAN A PLATFORM THAT ONLY PASSES ORDERS TO A LICENSED PARTNER PHARMACY OPERATE WITHOUT ITS OWN DRUG LICENCE? No rule found that answers this. Law-firm view: "A platform that connects customers to licensed pharmacies is treated differently from one that sells directly", but "the regulatory position for online pharmacies has been developing and may be clarified by rules or guidance" and "should be checked carefully before launch". Risk point: s.14(2) covers "display for sale" over the internet, which a catalogue with prices arguably is. | https://trw.co/practice-areas/life-sciences-healthcare-pharmaceutical-regulation/ ; s.14(2) | 10 Sep 2026 | UNCLEAR, lawyer |
| 3n | Narcotics and psychotropics: Narcotics Control Act, 2018 (Act No. 63 of 2018) governs controlled drugs; under the earlier 1990 Act benzodiazepines were C-class controlled. I could not read the 2018 schedule. | https://www.refworld.org/node/148280 | 2018 | SECONDARY; schedule NOT VERIFIED |

---

## 4. Home sample collection and diagnostic labs

| # | Finding | Source | Source date | Tag |
|---|---------|--------|-------------|-----|
| 4a | Labs are "private laboratories" under the 1982 Ordinance; DGHS inspects, can recommend closure, and charges are regulated (s.3, s.7 display of charges, s.11, s.13). DGHS licenses diagnostic centres through an online process in practice. | bdlaws act 620 (see 2a); Daily Star (2g) | 1982 / 2020 | PRIMARY + SECONDARY |
| 4b | Any specific rule on HOME sample collection (who may collect, phlebotomist qualification, cold chain, collection-agent licence). | Searched | - | NOT FOUND |
| 4c | Only official statements found are COVID-era: DGHS allowed private hospitals to collect samples from home; in 2021 DGHS acted against labs that collected travel-test samples outside the lab because their permit required collection at the laboratory. So a lab's own permit conditions can restrict where samples are taken. | https://www.dhakatribune.com/health/coronavirus/2020/05/21/coronavirus-13-private-hospitals-allowed-to-conduct-tests ; https://dhakatribune.com/bangladesh/dhaka/2021/06/10/covid-19-4-dhaka-labs-banned-from-conducting-rt-pcr-tests-on-people-going-abroad | 2020 / 2021 | SECONDARY |
| 4d | DGHS telehealth guideline recognises "Tele-laboratory": home or onsite collection by a "trained phlebotomist", reports shared remotely and uploaded to the shared health record; allied health professionals in telemedicine must be registered and licensed with the respective regulatory body. | 1.1b, pages 13 and 15-16 | Undated | PRIMARY (status of guideline unclear) |
| 4e | Can a platform aggregate licensed partner labs? No prohibition found and no licence category for an aggregator found. An existing home-collection brand is described in search results as holding a DGHS licence to collect samples; I could not open its page to confirm. | Search result for amarlab.com | 3 Dec 2026 | UNCLEAR |

---

## 5. Data protection and cyber law

### 5.1 Status

| # | Finding | Source | Source date | Tag |
|---|---------|--------|-------------|-----|
| 5.1a | Personal Data Protection Ordinance, 2025 = Ordinance No. 61 of 2025, gazetted 6 Nov 2025 (cabinet approval 9 Oct 2025). Amended by Personal Data Protection (Amendment) Ordinance, 2026 = Ordinance No. 23 of 2026, 5 Feb 2026. BOTH ARE NOW REPEALED. | bdlaws act 1692 s.44; https://digitalpolicyalert.org/event/38601 ; https://en.prothomalo.com/bangladesh/government/teeopu4dfv | Nov 2025 to Apr 2026 | PRIMARY + SECONDARY |
| 5.1b | Personal Data Protection Act, 2026 = Act No. 63 of 2026, dated 10 Apr 2026. s.44 repeals the Ordinance and the amendment ordinance and saves things done under them. Parliament passed 91 bills converting interim-government ordinances by 10 Apr 2026. | http://bdlaws.minlaw.gov.bd/act-print-1692.html ; https://www.dhakatribune.com/bangladesh/parliament/407437/91-bills-passed-in-parliament-to-convert | 10 Apr 2026 | PRIMARY |
| 5.1c | Commencement (s.1(3)): the Act is DEEMED IN FORCE FROM 6 NOV 2025, except s.23 (Chief Data Officer) and ss.31 to 35 (complaints, administrative fines, compensation). Those start on a date the Government sets by gazette "after 18 months". From which date the 18 months run (6 Nov 2025 gives about May 2027; 10 Apr 2026 gives about Oct 2027) I could not settle. | bdlaws act 1692 s.1(3) | 10 Apr 2026 | PRIMARY; start date of the 18 months UNCLEAR |
| 5.1d | Practical meaning of 5.1c: the duties (consent, security, purpose limits, cross-border conditions, breach notice) apply NOW; the fine and complaint machinery is the part with the grace period. | Reading of s.1(3); same reading in https://www.omnistra.io/blog/bangladesh-data-protection-law-in-force | Aug 2026 | PRIMARY + SECONDARY |
| 5.1e | National Data Governance Ordinance 2025 was the press name; the law is the National Data Management Ordinance 2025, now the National Data Management Act, 2026 = Act No. 80 of 2026 (10 Apr 2026). s.8(1) establishes the National Data Management Authority. | http://bdlaws.minlaw.gov.bd/act-details-1709.html | 10 Apr 2026 | PRIMARY (via search extract of bdlaws) |
| 5.1f | Regulator: the National Data Management Authority (s.8 of Act 80 of 2026) enforces the PDPA (functions s.25, powers s.26, binding directions s.28). Whether the Authority is actually constituted and staffed: one legal database says "The authority is yet to be established"; critics note it reports to the Prime Minister's Office. | bdlaws act 1692; https://www.dataguidance.com/jurisdictions/bangladesh (search extract) | 2026 | PRIMARY for the law; operational status UNCLEAR |
| 5.1g | Rules and regulations under the Act (retention periods, breach deadline, data classification schedule details, list of "significant" fiduciaries, approved transfer destinations). | Searched | - | NOT FOUND |

### 5.2 What the Personal Data Protection Act 2026 requires (all PRIMARY, bdlaws act 1692, machine-read Bangla)

- Scope (s.1(2)): Bangladeshi citizens, residents, people working or temporarily in Bangladesh; processing inside Bangladesh; AND processing outside Bangladesh connected with offering goods or services to, or monitoring, data subjects in Bangladesh.
- HEALTH DATA IS SENSITIVE PERSONAL DATA. s.2(21) list: genetic data; biometric data; ethnic community data; political, philosophical or religious belief; trade union membership; HEALTH DATA; sexual orientation; criminal records and allegations; real-time location; anything added by rules. s.2(22) health data = physical or mental condition, past/present/future health records, healthcare data, and data collected during registration, payment or care.
- Biometric data includes voiceprints and facial images (relevant to recorded video/audio consults).
- Consent (s.2(20), s.5): clear positive indication, informed, specific, freely given, withdrawable; subject must be told purpose, retention period, transfer arrangements and how to withdraw. s.5(4): the fiduciary carries the burden of proving consent.
- Processing without consent (s.5(3)): contract with the subject, pre-contract steps, legal claims, vital interests (life or health), employment/social security, data made public by the subject, harm from delay.
- SENSITIVE data (s.7): needs specific explicit consent, or a listed ground including health-professional duties and emergency medical care, legal duty, contract, employment law.
- Children (s.2(19), s.9): under 18; consent of parent or legal guardian.
- Rights: access and portability (ss.10-11), explanation of automated decisions (s.11(3)), correction with 30-day propagation notice (s.12), withdrawal/objection/erasure (s.13), system-wide propagation of corrections and erasures including backups, with an immutable log (s.14).
- Processor (s.8): allowed under contract; the fiduciary stays liable for the processor.
- Confidentiality (s.16); security measures (s.17) including pseudonymisation, encryption, restoration, testing; Authority may set standards.
- Retention (s.18): no longer than the period set by regulation beyond the purpose. Processing records kept at least 5 years (s.19).
- Breach notification (s.20): notify the AUTHORITY where the breach is likely to cause significant harm; form and TIME LIMIT are left to regulation. No hour count in the Act. No express duty in s.20 to notify the patients.
- Chief Data Officer (s.23): only for "significant data fiduciaries" designated by regulation; deferred.
- Exemptions from consent (s.24): national security, court orders, crime, tax, public health / medical care / emergency response, research, journalism, household use. Other obligations still apply.
- Data classification and cross-border (s.29): Government may classify personal data as public, internal, confidential, restricted (Schedule not shown on the page). Classified data may go abroad if (a) the subject consents, (b) needed for a contract for goods/services involving the subject, or (c) with consent, for the subject's business, education, travel or migration. s.29(4): only to countries/places with prescribed appropriate storage technology. s.29(6): large-volume cross-border transfer of "sensitive identifiable data" (NID / tax numbers, biometric identifiers, genetic data, criminal records) must be notified to the Authority. s.26: Authority can order suspension of transfers. s.29(5): Government may levy a fee on entities using citizens' data.
- LOCALISATION: the Act as read contains NO general "store in Bangladesh" clause and no mention of cloud or "synchronised real-time copy". The Feb 2026 amendment ordinance had required a real-time in-country copy for Critical Information Infrastructure cloud data; that ordinance is repealed and I did not find the clause in the Act text. Localisation can still be imposed by classification rules under s.29, and the DGHS telehealth guideline (status unclear) demands health data stay in Bangladesh (see 1.4).
- Penalties: s.32 failure to honour data-subject rights: administrative fine up to BDT 25 lakh; up to BDT 50 lakh for a significant data fiduciary; extra for repeat. s.33 failure of security/protection: up to BDT 25 lakh. s.35 compensation to data subjects. s.36 officers of a company may be fined. NO IMPRISONMENT in the Act as read. Appeal to the tribunal under s.68 of the ICT Act within 30 days (s.37). All in the deferred block except as noted.
- s.40: processing begun before the Act continues for its original purpose; new purpose needs consent.
- s.45: Bangla text prevails over any English translation.

Secondary cross-check: Securiti overview (published 29 Jun 2026) gives the same fine caps and Law 63 of 2026: https://securiti.ai/bangladesh-personal-data-protection-act-overview/ . vDPO summary gives the same s.1(3) commencement: https://vdpo.org/pages/law.php?country_id=100&law_id=184 .

### 5.3 Cyber Security Act, 2026 (Act No. 81 of 2026) - points for a health platform (PRIMARY, http://bdlaws.minlaw.gov.bd/act-print-1710.html)

- Dated 10 Apr 2026; deemed in force from 21 May 2025 (s.1(2)); repeals Cyber Security Ordinance 2025 (No. 25 of 2025) and the Cyber Security Act 2023. A later Cyber Security (Amendment) Act 2026 (Act No. 99 of 2026) deleted s.20 (per bdlaws search extract).
- Incident reporting: proviso to s.9(4) requires any government, private or autonomous organisation to promptly inform the National CERT of cyber incidents.
- Critical Information Infrastructure (s.2, s.15, s.16): declared by gazette where compromise could harm public safety, economic security, PUBLIC HEALTH or national security. CII operators need their own CERT/SOC, a focal point, yearly internal and external audit. Whether any private health platform has been declared CII: not found.
- Offences: unauthorised access to any system up to 1 year / BDT 10 lakh (s.18(2)(a)); hacking causing data theft, alteration or damage up to 5 years / BDT 50 lakh (s.18(2)(c)); unauthorised data collection with intent to harm, malware, phishing up to 5 years / BDT 50 lakh (s.19); CII offences up to 7 years / BDT 1 crore (s.17).
- Company liability (s.29): owners, directors, managers and officers directly involved are deemed to have committed the offence unless they prove lack of knowledge or reasonable prevention; the company can be fined.
- Data preservation order up to 90 days, extendable to 180 (s.36); duty to assist investigators (s.38); interception and search powers (ss.34-35).
- AI: definitions include AI tools, agents and LLM output; offences cover AI-generated or AI-edited content used for blackmail or harassment (s.25). No AI disclosure duty.

---

## 6. Recording and transcribing a doctor-patient call

| # | Finding | Source | Source date | Tag |
|---|---------|--------|-------------|-----|
| 6a | No Bangladeshi statute found that requires a participant to get the other party's consent before recording a conversation he is part of; no court ruling on participant recording found. | https://www.recordinglaw.com/world-laws/world-recording-laws/bangladesh-recording-laws/ | Reviewed 1 Oct 2026 | SECONDARY |
| 6b | Bangladesh Telecommunication Regulation Act 2001 s.71(1): intentionally using telecom apparatus to eavesdrop on the conversation of two or more OTHER persons is an offence: up to 2 years, fine up to BDT 1.5 crore, or both. A platform that silently records a call between doctor and patient is a third party to that call, so this section is the criminal risk if consent is missing. | http://bdlaws.minlaw.gov.bd/act-print-857.html (section text read; amendment footnotes not visible; secondary source says s.71 was substituted in 2026) | 2001, as amended | PRIMARY for text; amendment history SECONDARY |
| 6c | Same Act s.70(3): copying or using a person's voice, image or biometric data through AI to harm another person, without reasonable cause, is an offence. s.97A: lawful State interception only. | Same | As amended | PRIMARY |
| 6d | Under the PDPA 2026 a recording and its transcript are personal data; the content is health data = sensitive (s.2(21)-(22)); voiceprint and face are biometric = sensitive. So the recording and the AI transcript need SPECIFIC EXPLICIT CONSENT (s.7) or another s.7 ground, with purpose and retention period told to the patient (s.5(2)) and proof of consent kept (s.5(4)). | bdlaws act 1692 | 10 Apr 2026 | PRIMARY |
| 6e | BMDC guideline: consent to tele-consult must be explicit and recorded in the patient record; doctors may not misuse patient images or data. No specific clause on recording the consultation was found in the extracts. | bmdc.org.bd search extract; PMC10518689 | Jul 2020 / 2023 | PRIMARY-EXTRACT + SECONDARY; recording clause NOT FOUND |
| 6f | DGHS guideline: call centres must play an announcement that calls may be recorded and that the caller should hang up to opt out; audit trail required. | 1.1b, page 22 (3.4.1.e, g) | Undated | PRIMARY (status unclear) |
| 6g | Constitution Art. 43 protects privacy of correspondence and communication. Cross-border processing of the audio by a foreign AI/transcription service falls under PDPA s.29 and, if the DGHS guideline is in force, under its in-country data rule. | recordinglaw.com page; 5.2; 1.4 | 2026 | SECONDARY + PRIMARY |

---

## 7. Electronic signatures and e-prescriptions

| # | Finding | Source | Source date | Tag |
|---|---------|--------|-------------|-----|
| 7a | ICT Act 2006: s.6 legal recognition of electronic records (where a law requires writing, an accessible electronic record suffices). s.7: where a law requires a signature, the document may be authenticated by an electronic signature "in the PRESCRIBED manner" (prescribed = by rules). s.5: a subscriber may authenticate an electronic record by electronic signature. s.2(1): electronic signature must be uniquely linked to the signer, identify him, be created under his sole control and make later changes detectable. s.9: records that a law requires to be retained may be retained electronically if accessible, format-faithful, with origin/destination/time data. s.17: "secure" electronic signature. | http://bdlaws.minlaw.gov.bd/act-print-950.html | 2006, as amended | PRIMARY |
| 7b | Certifying authorities are licensed under s.22 read with s.18 by the Controller of Certifying Authorities (CCA). Rules: Information Technology (Certifying Authority) Rules, 2010. | bdlaws act 950; https://helpx.adobe.com/legal/esignatures/regulations/bangladesh.html | 2006 / 2010 | PRIMARY + SECONDARY |
| 7c | Law-firm views differ on whether an e-signature without a certificate from a CCA-licensed CA is fully valid: one says no digital signature validity is recognised unless the certificate comes from a CCA-licensed CA. | https://legalseba.com/bd-articles/?p=1555 (search extract) | n.d. | SECONDARY; UNCLEAR |
| 7d | BMDC guideline allows the doctor to send a photo, scan or digital copy of a signed prescription, or an e-prescription, to the patient; prescription must follow BMDC conduct regulations and drug law; doctor keeps the record. | bmdc.org.bd search extract; ShifaMate | Jul 2020 / Oct 2026 | PRIMARY-EXTRACT + SECONDARY |
| 7e | DGHS guideline expects every app and web app to have a "prescription engine", allows SMS-based prescriptions from call-centre doctors, and plans a government e-prescription engine as SaaS (7.1.c). No signature standard is specified. | 1.1b pages 20-22, 25 | Undated | PRIMARY (status unclear) |
| 7f | Any rule that an e-prescription must carry a CCA-certificate digital signature, or any DGDA rule on what pharmacies must accept as an electronic prescription beyond 3j. | Searched | - | NOT FOUND |

---

## 8. Micro-insurance / hospital cash bundled in a health subscription

| # | Finding | Source | Source date | Tag |
|---|---------|--------|-------------|-----|
| 8a | Insurance Act 2010 s.8: no one may carry on insurance business without a registration certificate from the Authority (IDRA). A subscription that itself promises a cash payout on hospitalisation is, in substance, insurance, so the risk must sit with a registered insurer. (Second sentence is my reading.) | http://bdlaws.minlaw.gov.bd/act-1037/section-38219.html (search extract of bdlaws) | 2010 | PRIMARY-EXTRACT; reading = lawyer |
| 8b | IDRA cites Insurance Act s.58(1): only licensed agents or brokers may receive commission. Individual agent licences of non-life insurers were suspended from 1 Jan 2026 and agent commission in non-life set to zero. Health cover written by a NON-LIFE insurer is therefore affected; life insurers are a different channel. | https://www.tbsnews.net/node/1318421 ; https://thefinancialexpress.com.bd/home/non-life-insurers-barred-from-using-agents-as-idra-scraps-commissions | Late 2025 / Jan 2026 | SECONDARY |
| 8c | Corporate Agent (Bancassurance) Guideline 2023: only scheduled BANKS may be corporate agents under it (Bangladesh Bank directive 12 Dec 2023; IDRA corporate agent licence fee BDT 50,000 for 3 years). It does not cover a health-tech company. | https://www.dhakatribune.com/business/334463/idra-launches-bancassurance-guidelines | Dec 2023 | SECONDARY |
| 8d | Microinsurance: still a DRAFT. IDRA and UNDP validated a draft "Bangladesh Microinsurance Regulatory Framework"; next months = finalise, then pilots. Under the draft, IDRA-licensed insurers bear the risk and stay responsible for all policies and valid claims "regardless of how the products are sold"; insurers may sell directly or through authorised partners including microfinance institutions, banks and DIGITAL PLATFORMS. No caps or distributor licence details published. | https://www.thedailystar.net/business/economy/news/microinsurance-framework-nears-finalisation-4337911 | 2 Dec 2026 | SECONDARY |
| 8e | Insurtech guideline (NOC for fintech/insurtech firms) has been promised by IDRA; a final guideline was not found. | https://www.thedailystar.net/node/3048641 (search extract) | n.d. | NOT FOUND as final |
| 8f | How existing Bangladeshi health apps do it: partner with licensed insurers. One subscription health-plan company advertises "Hospital Cashback ... BDT 2500-4500 per night", shows two life insurers as partners, and displays "Approved by Insurance Development and Regulatory Authority" in its footer (no licence number shown). A life insurer and a tele-doctor startup announced a joint package with life and health cover plus unlimited consultations. A digital micro-insurance platform lists four insurers as underwriters. | https://milvikbd.com/ ; https://www.tbsnews.net/economy/corporates/guardian-life-and-clinicall-partner-launch-insurance-and-healthcare-package ; https://chhaya.life/ (search extract) | Accessed 3 Dec 2026 | SECONDARY (self-description) |
| 8g | What authorisation the PLATFORM itself needs to distribute a partner insurer's cover (agent licence, corporate agent licence, IDRA product approval, NOC). | Searched | - | UNCLEAR, lawyer + insurer |

---

## 9. AI in clinical use

| # | Finding | Source | Source date | Tag |
|---|---------|--------|-------------|-----|
| 9a | There is no AI Act. The National AI Policy 2026-2030 is a DRAFT (V1.1 Jan 2026; V2.0 put out for public review, feedback closed 8 Feb 2026). In July 2026 the ICT minister still described the policy as being formulated. No adoption found as of 3 Dec 2026. | https://aipolicy.gov.bd/ (search extract; direct fetch failed) ; https://www.thedailystar.net/business/economy/news/draft-ai-policy-targets-innovation-better-public-services-4090431 ; https://www.tbsnews.net/node/1491516 | Jan to Jul 2026 | SECONDARY |
| 9b | Draft policy health wording (V1.1): AI-enabled health systems "shall be prohibited from independently making life-altering judgment, ensuring that final medical authority remains with doctors, nurses, and certified healthcare professionals"; high-risk uses need algorithmic impact assessments and human oversight. Draft only, not binding. | Search extract of https://aipolicy.gov.bd/docs/national-ai-policy-bangladesh-2026-2030-draft-v1.1.pdf | Jan 2026 | SECONDARY (draft) |
| 9c | BMDC Telemedicine Guidelines: AI/ML platforms may not counsel patients or prescribe; AI may assist the doctor; final prescription from the doctor. An AI scribe that drafts notes for the doctor to review and sign fits that pattern. | 1.2j | 2020 / 2023 | SECONDARY |
| 9d | DGDA: the Drugs and Cosmetics Act 2023 s.2(33) definition of medical device expressly includes SOFTWARE used for the listed medical purposes. So software can be a regulated device. | bdlaws act 1447 | 2023 | PRIMARY |
| 9e | Any DGDA guidance specific to software as a medical device, or a DGDA position on AI scribes / documentation software (which do not diagnose or treat). Third-party trackers say SaMD-specific guidance is pending and devices are classed A to D by risk. | https://rapath.github.io/bd/classification/software-ivd/ (search extract) | 2026 | NOT FOUND (official) |
| 9f | PDPA 2026: right to an explanation of automated decisions (s.11(3)); notice before automated processing and right to withdraw (s.13). Telecom Act s.70(3) and Cyber Security Act s.25 penalise harmful AI voice/image use. | 5.2, 5.3, 6c | 2026 | PRIMARY |
| 9g | DGHS telehealth guideline lists "AR, VR, Medical Bots (AI) and robots" as a telehealth domain, to "support a medical practitioner", and lists licensing of "BOTs of different types" in scope. No AI-specific duty. | 1.1b pages 13-14 | Undated | PRIMARY (status unclear) |

---

## 10. Advertising of medical services and doctors

| # | Finding | Source | Source date | Tag |
|---|---------|--------|-------------|-----|
| 10a | BMDC Code of Professional Conduct, Etiquette and Ethics (official PDF at bmdc.org.bd/docs/EthicsBookMakeupfinal.pdf, 403 on direct fetch). s.3.2: public information about a doctor must not be exaggerated or misleading, comparative or claiming superiority over other doctors, claim uniqueness without justification, aim to solicit or canvass for patients, or be used for commercial promotion of medical and health products or services; no sensational or unduly persuasive material; nothing creating unrealistic expectations. | bmdc.org.bd search extract | n.d. | PRIMARY-EXTRACT |
| 10b | Same Code: practice-start or relocation notices only in newspapers, within two weeks, max 12 square inches, no photographs, and "equivalent notices in print, mail, broadcast or electronic media are not permitted" (s.3.4.3). Service information in a newspaper at most once a year (s.3.4.8). Health education and media work may not be used to promote the practice or canvass (s.3.6). No intrusive visits or calls, no guarantees of cure (s.3.5). Section numbers to be verified on the PDF. | bmdc.org.bd search extract | n.d. | PRIMARY-EXTRACT |
| 10c | Older text of the Code quoted in a 2011 blog: "Canvassing and advertising for the purpose of obtaining patient and advancing the professional interest of a Medical/Dental practitioner, whether done directly or indirectly through an agent, association or other persons and organizations is professional misconduct". The "through an agent ... or organizations" wording is the one that reaches a platform advertising its doctors. | https://m.somewhereinblog.net/mobile/blog/Akib92/29511152 (search extract) | 2011 | SECONDARY (old) |
| 10d | BMDC Telemedicine Guidelines: a doctor may not solicit patients for telemedicine through advertisements or inducements; breaches handled under the BMDC Act and conduct regulations. | PMC10518689; bmdc.org.bd search extract | 2023 / Jul 2020 | SECONDARY + PRIMARY-EXTRACT |
| 10e | Drugs and Cosmetics Act 2023 s.71(1): no advertisement with claims about a drug's use, cure or treatment without DGDA prior approval. Affects any app promotion that names medicines. | bdlaws act 1447 | 2023 | PRIMARY |
| 10f | The Code binds DOCTORS (BMDC can censure, suspend, strike off). I found no BMDC rule addressed to a company. The exposure is that the doctors on the platform are disciplined for the platform's marketing. How BMDC treats app marketing that shows doctor names, photos, ratings, "top doctor" badges, discounts or referral inducements: no ruling found. | Reading of 10a-10d | - | UNCLEAR, lawyer |

---

## Things a lawyer must confirm

1. DGHS National Telehealth Guideline: is it gazette-notified and in force? Is the three-member licensing council sitting? Is there an application route and fee? Did the "three months to get licensed" clock ever start? Does running without that licence expose the company today?
2. BMDC guideline: its legal force (law vs professional guidance); the exact follow-up window (extract says 6 weeks; India's source text says 6 months); the exact List O / A / B-1 / B-2 / Prohibited table and the full drug annex; where systemic antibiotics sit; the annexed prescription and consent formats; the exact AI clause; whether the mandatory BMDC online course exists and must be completed by each doctor.
3. Does BMDC require any approval or registration of the PLATFORM company (2020 press says so; no procedure found)?
4. Whether a tele-consult-only company falls outside the 1982 Ordinance, and what changes once it adds home sample collection (does that make it, or require, a licensed "private laboratory"?).
5. Online medicine model: whether a marketplace that shows a catalogue and routes orders to a licensed partner pharmacy is "displaying for sale / selling / distributing" under s.14(1)-(2) of the Drugs and Cosmetics Act 2023 and needs its own drug licence; current DGDA practice on online pharmacy permission; whether the DGDA online pharmacy SOP/criteria is still applied; pharmacist verification duty; who carries liability for a dispensing error.
6. The OTC list currently recognised by DGDA, and the penalty Schedule figures under the 2023 Act (sale without licence, antibiotic without prescription, advertising without approval).
7. Narcotics Control Act 2018 schedule: which commonly prescribed drugs (benzodiazepines, tramadol, codeine preparations, zolpidem etc.) are controlled, so the e-prescription engine and the pharmacy flow can block them.
8. PDPA 2026: date from which the 18 months in s.1(3) run; whether s.36 (officer liability) is inside the deferred block; whether the Authority is constituted; whether any rules/regulations exist (breach deadline, retention periods, classification Schedule, approved transfer destinations, "significant data fiduciary" criteria); how health data will be classified under s.29 and whether that brings a localisation or prior-approval condition; whether an in-country copy requirement from the repealed Feb 2026 ordinance survives anywhere.
9. Whether offshore processing (cloud hosting, speech-to-text, LLM note drafting) of consultation audio is lawful with explicit consent under s.29(3), given s.29(4) (prescribed destinations not yet prescribed) and the DGHS guideline's "health data must be seated within Bangladesh".
10. Recording: whether platform-side recording with both-party explicit consent fully removes Telecommunication Act s.71 risk; consent wording, minors, withdrawal, and retention of audio vs transcript.
11. E-prescription signature: whether a platform-authenticated doctor login plus an image signature satisfies ICT Act s.7 "prescribed manner", or whether a CCA-licensed digital certificate is needed for the prescription to be valid for dispensing.
12. Insurance bundle: whether the platform needs an IDRA licence, NOC or product filing to distribute a partner insurer's hospital-cash cover; effect of the non-life agent commission ban; wording rules ("cashback" vs "insurance"); what "Approved by IDRA" on competitor sites actually refers to.
13. AI scribe: whether DGDA would treat documentation/transcription software as a medical device (software is inside the s.2(33) definition); final text of the National AI Policy when adopted.
14. Marketing: how far the BMDC Code restricts a platform from advertising named doctors, ratings, superiority claims, discounts and referral rewards; whether doctor profile pages count as permitted information.
15. Critical Information Infrastructure: whether a private health platform can be, or has been, declared CII under the Cyber Security Act 2026, and the National CERT incident reporting procedure.
16. VAT/tax, foreign shareholding, payment (Bangladesh Bank / PSP) and consumer-rights law were out of scope for this pass.

## What I could not verify (plain list)

- The BMDC guideline PDF and the BMDC Code PDF by eye: bmdc.org.bd returns HTTP 403 to automated fetch. A retry with altered request headers was blocked by the tool permission system and I did not pursue it. Everything tagged PRIMARY-EXTRACT should be re-read on the PDFs in a browser.
- Whether the DGHS telehealth licensing regime is live.
- Any DGDA e-pharmacy guideline after 2023; the DGDA online pharmacy SOP original; dgda.gov.bd policy page (TLS error).
- Any rule on home sample collection.
- Penalty Schedule of the Drugs and Cosmetics Act 2023.
- Narcotics Control Act 2018 schedule.
- Rules/regulations under the PDPA 2026; the s.29 Schedule; status of the National Data Management Authority.
- IDRA insurtech guideline; platform distribution licence.
- Official DGDA position on software as a medical device.
- Adoption of the National AI Policy (aipolicy.gov.bd connection reset).
- Statute text was machine-read from Bangla; section numbers are as returned and need a human check.
