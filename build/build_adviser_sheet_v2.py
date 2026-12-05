"""Adviser question sheet v2 (4 Dec 2026), after the full audit.
Reads the v1 builder for its questions, then applies the audit changes: splits, retags, new questions, corrected notes.
Output: HEALTH-APP-ADVISER-QUESTIONS-v2-2026-12-04.html (fillable) + .pdf. v1 files are not touched.
Sources of the changes: audit-2026-12-04/A0, A1 (legal + store fact-check), A3 (independent audit).
"""
import html, json, pathlib, subprocess

HERE = pathlib.Path(__file__).resolve().parent
OUT = HERE.parent
CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"

# take FACTS, Q, CSS, JS from v1 without running its output part
v1 = (HERE / "build_adviser_sheet.py").read_text(encoding="utf-8").split("\ncount = {")[0]
ns = {}
exec(compile(v1, "v1", "exec"), ns)
FACTS, Q, CSS, JS = ns["FACTS"], ns["Q"], ns["CSS"], ns["JS"]

STATUS = {}   # id -> NEW / CHANGED


def find(qid):
    for pid, pt, groups in Q:
        for g in groups:
            for i, it in enumerate(g[2]):
                if it[0] == qid:
                    return g[2], i
    raise KeyError(qid)


def upd(qid, when=None, q=None, found=None, use=None):
    items, i = find(qid)
    a = list(items[i])
    if when: a[1] = when
    if q: a[2] = q
    if found is not None: a[3] = found
    if use: a[4] = use
    items[i] = tuple(a)
    STATUS[qid] = "CHANGED"


def rep(qid, new):
    items, i = find(qid)
    items[i:i + 1] = new
    for n in new:
        STATUS[n[0]] = "CHANGED"


def add(gid, new):
    for pid, pt, groups in Q:
        for g in groups:
            if g[0] == gid and (pid == "L" or gid == "T"):
                g[2].extend(new)
                for n in new:
                    STATUS[n[0]] = "NEW"
                return
    raise KeyError(gid)


# ---------- corrected notes and retags
upd("A1", q="Is the health directorate's National Telehealth Guideline in force? It is now listed on the directorate's website under Publications, dated 8 April 2026. Paragraph 18 makes it effective after a government notification; paragraph 17 gives existing services three months to get licensed. Has that notification been issued? If not, did the 8 April 2026 posting start the three-month clock? Is the licensing council working, and is there an application route and fee? Is a company exposed today if it runs a telemedicine app without that licence?",
    found="The guideline says independent apps need a licence. No notification, no issued licence and no application form could be found (checked 4 December 2026).")
upd("A4", when="STORE", q="The drug administration's Guideline on the Regulation of Artificial Intelligence and Medical Robotics in Healthcare (version 1.0, January 2026, approved 15 February 2026) covers software as a medical device, including phone and web apps and clinical decision support. Does it bind a private platform, and under which power? Is (a) the AI that drafts the doctor's note and prescription, (b) the helper that reads report values against the printed range, or (c) the prescription rule check an 'AI medical device'? Which risk class? Is market authorisation needed before go-live, or can the sandbox or conditional approval in section 12.3 be used for a pilot?",
    found="Software is inside the definition of medical device in the Drugs and Cosmetics Act 2023, s.2(33). The guideline asks for risk class A to D and authorisation before use, local validation if the model was not trained on Bangladeshi data (7.1.4), and that patients are told when AI is involved (11.1). Google Play asks every health app to declare whether it is a regulated medical device.",
    use="The store declaration, and whether a registration is needed before the AI part is switched on.")
rep("A5", [
    ("A5a", "NOW", "The Cyber Security Act 2026, s.9, asks every organisation to report a cyber incident to the National CERT 'without delay'. What is the procedure, who must report, and is there an hour limit in practice?",
     "The Act sets no hour limit. No procedure document was found.",
     "The security incident procedure and who is told."),
    ("A5b", "LATER", "Can a private health platform be declared Critical Information Infrastructure under the Cyber Security Act 2026, and what would that add?",
     "Not found.",
     "Extra duties if the platform is declared critical."),
])
rep("B3", [
    ("B3", "NOW", "Please give the list of medicines controlled under the Narcotics Control Act 2018 that the software must block for every doctor. (The question of which other sleeping, anxiety and strong pain medicines to block beyond the law goes to the medical lead.)",
     "Examples seen inside the BMDC allowed lists: clonazepam, diazepam, zolpidem, tramadol, methylphenidate, phenobarbitone. The schedule of the 2018 Act was not verified.",
     "A blocked list that no doctor can prescribe through the app."),
])
upd("B6", when="STORE")
rep("D1", [
    ("D1a", "NOW", "With the consent model described on the first page (a clearly worded item accepted at registration, no notice in each call): is this enough consent for recording and AI listening under the Personal Data Protection Act 2026 for sensitive health data, and under the Telecommunication Act, s.71? What exact wording must it carry? Must it be a separate tick from the general terms? May a person be refused registration for not ticking it?",
     "The Act asks for specific consent with the purpose and the keeping period stated (s.7), and puts the burden of proof on the company. Fines: BDT 25 lakh, BDT 50 lakh for significant fiduciaries. Apple (2.5.14) and Google Play ask for consent inside the app and a visible sign while recording; that is a store condition, not a question for you.",
     "The wording of the terms and the consent record kept for each patient."),
    ("D1b", "NOW", "A family member who joins a call and has never registered: what is needed from that person before joining?",
     "",
     "A short terms screen for anyone who joins by invitation, or no guests at all."),
    ("D1c", "NOW", "Children and adult dependants (for example an elderly parent) whose profile is created by another person: whose consent is needed, and how must it be proven? Under the Act a child is under 18. May a 16 or 17 year old consult without a guardian? What happens to a parent's access when the child turns 18?",
     "The Act leaves the guardian-consent procedure to regulations that were not found.",
     "Family profiles, the guardian record, and the adult dependant's own permission."),
    ("D1d", "NOW", "When a patient withdraws consent to recording or to the AI: what must stop, and what may be kept?",
     "",
     "A per-patient 'recording off' and 'AI off' state."),
])
upd("D3", found="Act No. 63 of 2026, dated 10 April 2026, in force from 6 November 2025 except s.23 and ss.31 to 35. The delay counts 18 months from the Act's own issue, so the fines and the Chief Data Officer duty seem to start about 10 October 2027. Section 36 (directors and officers) is not in the delayed list. No regulations and no gazette forming the Authority were found (4 December 2026). Machine-read from Bangla: please check against the gazette.")
upd("D5", when="NOW", q="When a patient asks to see, correct or delete records or recordings, what must the company do and within how many days? When a patient deletes the account (the app stores require this inside the app), which records must still be kept (BMDC 5.2.5 and 5.8.2; the Act, ss.18 and 19), for how long, and what must be deleted, backups included?",
    found="The rights are in ss.10 to 14 of the Act; response times are left to regulations. Deletion must reach backups, with a log.")
upd("E1", found="Selling or displaying medicines on the internet needs a licence under s.14(2). The drug administration now issues an Online Pharmacy Licence with its own criteria (document dated 26 November 2025): 2-year licence, Grade A pharmacist, licensed premises of at least 300 sq ft, Bangladesh domain, no data sold or sent abroad, prescriptions kept 2 years, no controlled drugs, prior approval to move from website to app. BMDC 5.7.5: the patient must stay free to use any pharmacy.",
    q="If the app shows medicines and sends the order to a licensed partner pharmacy, must the platform itself hold the Online Pharmacy Licence, or may it link to a licensed partner? Do the Bangladesh-domain and no-data-abroad conditions then reach the platform? Who is liable for a dispensing mistake?")
rep("F1", [
    ("F1a", "NOW", "BMDC 5.8.1.4 lists 'soliciting patients for telemedicine through any advertisements or inducements' as doctor misconduct. May the platform advertise the service itself, without naming doctors?",
     "Other platforms advertise openly. The text is stricter than the practice.",
     "What the website and the adverts may say."),
    ("F1b", "NOW", "May doctor profiles show patient ratings, and may doctors be sorted or filtered by rating?",
     "The BMDC Code bars comparative or superiority claims.",
     "Ratings stay hidden unless you say they are allowed."),
    ("F1c", "NOW", "May customers of the sister food brands get discounts, a free repeat consultation or a priority slot?",
     "",
     "The benefit programme."),
])

# ---------- new questions
add("A", [
    ("A6", "NOW", "Telecommunication (Amendment) Act 2026 (Act No. 51 of 2026): the Act now covers communication 'online or through applications' and OTT services. Does audio and video calling inside our own app make the company a telecommunication or OTT service provider that needs a licence or registration from the telecom regulator? Does it change anything that the calls run on our own media server inside Bangladesh?",
     "Section 35(1) requires a licence to provide telecom services. Whether in-app calling falls inside is unsettled.",
     "A possible licence step in the launch checklist."),
    ("A7", "NOW", "The telehealth guideline says a provider's price list should be approved by the licensing authority (12.4), and that a clinician may not be paid more for telehealth than for the same work in person (12.3.b). Do these apply to us now? Must fees be filed anywhere before we charge them?",
     "",
     "Fees stay as settings; a filing step if needed."),
    ("A8", "NOW", "The same guideline (3.3.1, 12.5) asks for a Health ID, NID or birth registration number in the record, upload to the shared health record as the Ministry requires, and says apps joined to the National Telemedicine Market Place need no separate licence. Is the upload mandatory for us? Is joining the Market Place a lawful alternative to our own licence?",
     "The directorate's FHIR guide for Bangladesh is at trial version 0.5.0 (15 October 2026).",
     "Identity fields at sign-up, and the link to the national record."),
    ("A9", "NOW", "When harm follows a consultation, who is liable and in what share: the doctor, the operating company, a partner clinic, the software builder? Is the company the 'service provider' under the Consumer Rights Protection Act 2009, ss.45 and 53, for a doctor's negligence or a consultation that failed? Must doctors, or the company, carry professional indemnity insurance? What must the doctor agreement and the patient terms say?",
     "The 2009 Act names health services as a 'service' (s.2(22)).",
     "The doctor agreement, the patient terms, and an insurance field in doctor registration."),
    ("A10", "NOW", "Must the doctor or the platform notify the government of certain diseases (the communicable disease law of 2018; please confirm its name and section)? If yes, what must the software record and send?",
     "Not researched.",
     "A notification record on the consultation."),
    ("A11", "STORE", "Please run a trademark check on the three app names that management shortlists.",
     "The working name is generic and crowded.",
     "The name on the stores, the website and the receipts."),
    ("A12", "LATER", "National Data Management Act 2026, s.30(6): is a duty to connect our database to the national data exchange expected for health platforms, and when?",
     "The time is left to regulations.",
     "A reserved interface."),
])
add("B", [
    ("B8", "NOW", "May we use a Bangladesh medicine list inside the prescription screen: the drug administration's registry through the health directorate's terminology server, or a licensed commercial list? What licence do we need?",
     "The best-known public medicine site forbids commercial use in its terms.",
     "The medicine database behind the prescription screen."),
    ("B9", "NOW", "BMDC notice of 20 January 2025 asks doctors to show the BMDC registration number on prescriptions. The online pharmacy criteria ask for the doctor's name, designation, registration number, contact address and date. Is anything else legally required on an electronic prescription?",
     "The BMDC telemedicine annex gives no sample format.",
     "The prescription template."),
    ("B10", "LATER", "May a BMDC-registered doctor who is physically abroad consult patients in Bangladesh through the platform?",
     "",
     "Whether doctors abroad can be listed."),
    ("B11", "LATER", "Mental Health Act 2018, s.8: does tele-psychiatry or tele-counselling need a licence, and who may give counselling?",
     "",
     "Whether mental health can be a speciality on the platform."),
    ("B12", "LATER", "If a health worker or partner-clinic staff member sits with the patient and connects to the doctor (BMDC 6.2): what qualification must that person have, and does the clinic need any licence for it?",
     "",
     "An assisted-consultation mode for rural areas."),
])
add("C", [
    ("C4", "LATER", "Section 8.5.4 of the drug administration's AI guideline keeps identifiable patient data on primary servers inside Bangladesh, with no transfer abroad unless the administration authorises it. May consultation audio, transcripts or uploaded reports go to a speech or language AI service abroad at all, even with the patient's consent? How is that authorisation obtained?",
     "Management has already decided that patient speech and records will not be processed by an AI company abroad. The question is whether the law leaves any other option.",
     "Whether an AI model inside Bangladesh is the only route."),
    ("C5", "LATER", "If a doctor signs an AI draft that contains an error, is the company exposed in addition to the doctor? Does any wording in the terms or the doctor agreement change that?",
     "BMDC 7.4: the doctor is responsible for what he or she sends.",
     "The doctor's confirmation step before signing."),
    ("C6", "LATER", "May recordings, transcripts and the doctors' corrections be used to improve the AI? What consent is needed, and is use of data with names removed allowed without it?",
     "This use is not in the consent model today.",
     "A separate, optional tick and a data-use flag on each record."),
    ("C7", "NOW", "The telehealth guideline (3.3.1) reserves diet advice to graduate nutritionists and mental health advice to registered professionals. Does this limit what a doctor's care plan or the AI helper may say about food and lifestyle, given that the sister brands sell food?",
     "",
     "What the care plan and the helper may contain."),
])
add("D", [
    ("D6", "NOW", "Doctors are also recorded, and voice and face are biometric data under the Act. What consent or contract clause is needed from each doctor?",
     "",
     "A clause in the doctor agreement and a tick at doctor registration."),
    ("D7", "NOW", "If police, a court or an investigator asks for a record or a recording, or orders it preserved (Cyber Security Act 2026, s.36), what must we do? Does a preservation order override our automatic deletion?",
     "",
     "A legal-hold flag that pauses deletion, and a logged request process."),
])
add("F", [
    ("F3", "NOW", "BMDC notice of 13 September 2026 says doctors who promote their practice on television, newspapers, Facebook, YouTube or TikTok breach the Code of Conduct, and a doctor is held responsible for publicity that others do for him or her. What may the platform publish about named doctors (profiles, photos, adverts, discounts) without exposing them to discipline?",
     "The notice also warns employing hospitals, clinics and laboratories.",
     "Doctor profile pages and every advert that shows a doctor."),
    ("F4", "NOW", "May the platform give invite rewards, promo codes, a free first consultation or corporate plans without breaching BMDC 5.8.1.4 ('inducements')?",
     "",
     "These switches stay off unless you say they are allowed."),
    ("F5", "LATER", "May the app suggest a paid package because of a diagnosis in the patient's record? Is that marketing use of health data under the Act, and an inducement under BMDC?",
     "Apple's rules bar the use of health data for marketing.",
     "Diagnosis-based offers stay off unless allowed."),
])
add("G", [
    ("G4", "NOW", "Do the Digital Commerce Operation Guidelines 2021 apply to a health-service platform: the Digital Business ID, and a full refund within 10 days through the original payment channel after a failed or late service paid in advance?",
     "Read from secondary sources only. This would conflict with refunds going first to an in-app balance (G2).",
     "The refund route and the registration checklist."),
])
add("T", [
    ("T9", "NOW", "Paying foreign services (video, AI, cloud, app store fees, design tools): what VAT (reverse charge) and tax deduction at source apply, and which documents do we keep?",
     "Secondary sources: reverse-charge VAT 15% and bank deduction at remittance.",
     "Vendor records and the cost ledger."),
    ("T10", "NOW", "Free items (a first doctor chat, a free report review, benefits for shop customers): how are they shown for VAT and in the accounts?",
     "",
     "How a zero-value consultation is recorded."),
    ("T11", "NOW", "Benefits for shop customers: which company bears the cost, the shop or the health unit, and how is it charged between them? How is the software built by the software company charged to the health unit?",
     "",
     "Inter-company entries."),
    ("T12", "LATER", "In-app balances that are never used or refunded: when and how are they recognised?",
     "",
     "The balance ledger."),
    ("T13", "NOW", "Gateway charges on refunded payments: who bears them, and how are they recorded?",
     "",
     "The refund entry."),
    ("T14", "NOW", "Duty doctors paid by shift: employees or contractors? What changes for tax deduction and documents?",
     "",
     "Doctor payout statements."),
    ("T15", "LATER", "A press report says registered startups are VAT-exempt to 2035 (Budget 2026-27). Is the health unit eligible, and what must it do?",
     "Not read at source.",
     "Tax settings."),
])

# facts page: one corrected line, one added
FACTS = list(FACTS)
FACTS.append("Checked on 4 December 2026: the working name is not final; the AI part and the patient helper are switched off until the answers marked for them arrive.")

LABEL = {"NOW": "Needed before real patients", "STORE": "Needed before the apps go to the stores", "LATER": "Needed before that later service"}
CSS += """
.tag.STORE{background:#e8f0fb;color:#1d5fa8}
.st{display:inline-block;font-size:11.5px;font-weight:700;border-radius:5px;padding:0 6px;color:#fff}
.st.NEW{background:#0f766e}.st.CHANGED{background:#5b47d6}
.chg{border:1px solid var(--line);border-radius:8px;padding:8px 14px;margin:10px 0;background:#f6f7f9}
.chg ul{margin:4px 0;padding-left:20px}.chg li{margin:3px 0}
"""


def e(s):
    return html.escape(s, quote=False)


def item(qid, when, q, found, use):
    st = STATUS.get(qid)
    h = [f'<div class="q"><div><span class="qid">{qid}</span><span class="tag {when}">{LABEL[when]}</span>'
         + (f'<span class="st {st}">{"New" if st == "NEW" else "Changed"}</span>' if st else "") + '</div>',
         f'<div class="qt">{e(q)}</div>']
    if found:
        h.append(f'<div class="found"><b>What our research found (not confirmed):</b> {e(found)}</div>')
    h.append(f'<div class="use"><b>What the software does with your answer:</b> {e(use)}</div>')
    h.append(f'<textarea data-k="{qid}" placeholder="Answer"></textarea></div>')
    return "".join(h)


count = {"L": 0, "T": 0, "NOW": 0, "STORE": 0, "LATER": 0, "NEW": 0, "CHANGED": 0}
ids = []
parts = []
first = True
for pid, ptitle, groups in Q:
    n = sum(len(g[2]) for g in groups)
    parts.append(f'<h2 class="{"first" if first else ""}">{e(ptitle)} ({n} questions)</h2>')
    first = False
    for gid, gtitle, items in groups:
        if pid == "L":
            parts.append(f'<h3>{gid}. {e(gtitle)}</h3>')
        for it in items:
            parts.append(item(*it))
            ids.append(it[0])
            count[pid] += 1
            count[it[1]] += 1
            if it[0] in STATUS:
                count[STATUS[it[0]]] += 1
CHANGES = [
    f"{count['NEW']} new questions (green 'New') and {count['CHANGED']} reworded, split or re-timed ones (violet 'Changed'). Unmarked questions are as in the 3 December sheet.",
    "New rules found on 4 December: the drug administration's AI guideline (January 2026), the Telecommunication (Amendment) Act 2026, the Online Pharmacy Licence criteria, two BMDC notices (20 January 2025, 13 September 2026), and the formal listing of the telehealth guideline (8 April 2026).",
    "Long questions were split so each asks one thing: D1 into D1a to D1d, F1 into F1a to F1c, A5 into A5a and A5b.",
    "Clinical questions (which extra medicines to block, what the AI helper may safely say about a report value) now go to the medical lead on a separate sheet; the legal half stays here.",
]
head = ['<div class="wrap"><h1>Health app: questions for the lawyer and the accountant (version 2)</h1>',
        '<div class="sub">Prepared 4 December 2026; replaces the 3 December sheet. The product is at the planning stage; nothing is live. The notes under each question are leads from desk research, '
        'not legal or tax advice, and several come from press reports or machine-read Bangla law texts. Please correct anything that is wrong. Amounts in BDT.</div>',
        '<div class="bar"><span id="prog"></span><button id="save">Save answers</button><button id="print" class="ghost">Print</button><span id="ok"></span></div>',
        '<div class="who"><label>Answered by (name, firm)<input data-k="_name"></label><label>Date<input data-k="_date"></label></div>',
        '<div class="chg"><b>What changed in version 2</b><ul>' + "".join(f"<li>{e(c)}</li>" for c in CHANGES) + '</ul></div>',
        '<div class="facts"><b>How the product will work (the facts behind the questions)</b><ol>' + "".join(f"<li>{e(f)}</li>" for f in FACTS) + '</ol></div>']
body = head + parts + ['</div>']
js = JS % {"key": json.dumps("health-app-adviser-q-v2-2026-12-04"), "fname": json.dumps("health-app-adviser-answers-v2-2026-12-04.json")}
page = ('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        f'<title>Health app: adviser questions v2</title><style>{CSS}</style></head><body>{"".join(body)}<script>{js}</script></body></html>')
assert len(ids) == len(set(ids)), "duplicate id"
assert "\u2014" not in page, "em dash found"
out = OUT / "HEALTH-APP-ADVISER-QUESTIONS-v2-2026-12-04.html"
out.write_text(page, encoding="utf-8")
pdf = OUT / "HEALTH-APP-ADVISER-QUESTIONS-v2-2026-12-04.pdf"
subprocess.run([CHROME, "--headless", "--disable-gpu", "--no-pdf-header-footer", f"--print-to-pdf={pdf}", out.as_uri()], check=True, capture_output=True)
(HERE / "_check" / "adviser_v2_counts.json").write_text(json.dumps(count), encoding="utf-8")
print(count, "ids", len(ids), "->", out.name, pdf.name, pdf.stat().st_size)
