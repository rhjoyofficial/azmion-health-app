"""Question sheet for the company's lawyer and accountant (Joy's ask in form answer F1, 3 Dec 2026).
Output: HEALTH-APP-ADVISER-QUESTIONS-2026-12-03.html (fillable, Save answers -> JSON, Print) + .pdf (print copy).
Sources: research\\R1 "Things a lawyer must confirm", R4 sections 1.3 and 6, R5 BMDC audit, Joy's answers.
Item: (id, when, question, what we found, what the software does with the answer)   when: NOW / LATER
"""
import html, json, pathlib, subprocess

OUT = pathlib.Path(r"H:\WORK\AZMION\healthcare-app-2026-12-03")
CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"

FACTS = [
 "A phone app (Android, iPhone) and a website. Patients in Bangladesh talk to BMDC-registered doctors by video or audio call, first by appointment, later also on demand.",
 "The doctor writes an electronic prescription in the app. Reports and prescriptions are kept in the patient's record, with family member profiles.",
 "Calls are recorded (audio and video). An AI listens to the call and prepares a draft note and a draft prescription for the doctor. Only the doctor signs and sends.",
 "Patient consent to recording and to the AI is taken once, as a clearly worded item in the terms accepted at registration. There is no notice inside each call.",
 "Recordings and transcripts are kept in the company's own storage for 5 years, then deleted automatically. A patient who wants a recording older than 7 days asks the company.",
 "A patient-side AI helper gives general health information, helps choose the kind of doctor, reads back the patient's own report values, explains in general what a prescribed medicine is for, and sets dose reminders. Advice about the patient's own treatment comes only from a doctor.",
 "During building and testing only made-up data is used, on a server abroad. For real patients the plan is a server inside Bangladesh.",
 "Payment by bKash, Nagad, Rocket and cards through one payment gateway. Fees are set by the company. Refunds go first to a balance inside the app.",
 "Later phases: medicine orders through partner pharmacies, home sample collection through partner labs, prepaid health packages, benefits for customers of the sister food brands, and possibly hospital cash cover with an insurer.",
 "First area of service: Barguna district, Barisal division.",
]

Q = [
 ("L", "For the lawyer", [
  ("A", "The company and its licences", [
   ("A1", "NOW", "Is the health directorate's National Telehealth Guideline in force (published in the gazette)? Is its licensing council working, and is there an application route and fee? Is a company exposed today if it runs a telemedicine app without that licence?",
    "The guideline says independent apps need a licence. No issued licence and no application form could be found.",
    "Decides whether real patients can be served before a licence is in hand."),
   ("A2", "NOW", "Does BMDC require the platform company itself to register or be approved?",
    "A 2020 press report says so. No procedure was found. The BMDC guideline (7.6) lets BMDC blacklist a platform.",
    "A registration step in the launch checklist."),
   ("A3", "NOW", "Which legal form should run the medical service: a new company, or a separate unit of an existing one? May a software company run it? Does a consultation-only service fall outside the Medical Practice and Private Clinics and Laboratories (Regulation) Ordinance 1982?",
    "Management wants medical liability kept apart from the food business. The app stores need an organisation account in the operator's legal name.",
    "The name on the app store accounts, the terms, the receipts and the doctor agreements."),
   ("A4", "LATER", "Would the drug administration treat the app, or the AI note software, as a medical device that must be registered?",
    "Software is inside the definition of medical device in the Drugs and Cosmetics Act 2023, s.2(33). No official position on note-taking software was found.",
    "Whether a registration is needed before the AI part is switched on."),
   ("A5", "LATER", "Can a private health platform be declared Critical Information Infrastructure under the Cyber Security Act 2026? What is the incident reporting procedure and time limit?",
    "Not found.",
    "The security incident procedure and who is told, in how many hours."),
  ]),
  ("B", "Doctors and prescribing (BMDC Telemedicine Guidelines, July 2020)", [
   ("B1", "NOW", "Is the July 2020 guideline the current version, and what is its legal force (law or professional guidance)? Have the medicine lists been amended since?",
    "The guideline says BMDC may change the lists from time to time. No later version was found.",
    "The prescription rules are stored as data so they can be updated without new code."),
   ("B2", "NOW", "Section 5.6.2 defines a follow-up as the same doctor within 6 weeks of an in-person consultation. May a doctor who has only met the patient by video start a List B-1 medicine (for example amlodipine, metformin, insulin, losartan, levothyroxine)?",
    "Our reading: no. By video the doctor may use List O and List A and may refill earlier medicines.",
    "Which medicines the prescription screen offers for each kind of consultation."),
   ("B3", "NOW", "The medicine annex lists some sleeping, anxiety and strong pain medicines inside the allowed lists, while the table prohibits every narcotic and psychotropic substance. Which rule wins? Please give the list of controlled medicines under the Narcotics Control Act 2018 that the software must block.",
    "Examples seen in the allowed lists: clonazepam, diazepam, zolpidem, tramadol, methylphenidate, phenobarbitone.",
    "A blocked list that no doctor can prescribe through the app."),
   ("B4", "NOW", "Section 3.5 says every doctor must complete a BMDC online course on telemedicine. Does the course exist, and is it mandatory today?",
    "Not found.",
    "A certificate field in doctor registration."),
   ("B5", "NOW", "Is an electronic prescription valid for a pharmacy to dispense when the doctor is logged in to the platform and a signature image is printed on it? Or is a digital certificate from a licensed certifying authority needed (ICT Act, s.7)?",
    "The guideline accepts a photo, scan or digital copy of a signed prescription, or an e-prescription. The signature method is not stated.",
    "How the doctor signs."),
   ("B6", "LATER", "Section 3.4 limits telemedicine to the territory of Bangladesh. May a doctor in Bangladesh consult a Bangladeshi patient who is abroad?",
    "Our reading: not without clearance.",
    "Whether the app accepts patients outside Bangladesh."),
   ("B7", "NOW", "How long must consultation records be kept? The guideline gives no period. The company plans 5 years and then automatic deletion. Is that enough, and is it allowed?",
    "Guideline 5.2.5 and 5.8.2 require records and logs to be kept 'for the period as prescribed from time to time'.",
    "The retention setting."),
  ]),
  ("C", "Artificial intelligence", [
   ("C1", "NOW", "Section 7.4 forbids an AI platform to counsel patients or prescribe. Section 5.7.2 allows health education; 5.7.3 defines counselling as specific advice to a patient. May an AI helper, with no doctor involved: (a) read back the patient's own report value and say whether it is inside the reference range printed on that report; (b) explain in general what a medicine on the patient's own prescription is for; (c) set dose reminders from the prescription; (d) suggest which kind of doctor to see?",
    "Section 7.6: BMDC may blacklist the platform, and then no doctor may use it.",
    "The exact list of what the AI helper may answer alone."),
   ("C2", "NOW", "When the AI prepares a draft and a duty doctor reads, corrects and sends it by text in his or her own name, is that counselling 'directly delivered by the Registered Medical Doctor'?",
    "Text and chat are valid modes (3.6.3.1). List O medicines may be prescribed in any mode.",
    "The doctor-reviewed chat service."),
   ("C3", "LATER", "Is there any approval, registration or rule for AI used to assist doctors (a national AI policy or other)?",
    "A National AI Policy was in draft. Its final text was not found.",
    "Launch checklist for the AI part."),
  ]),
  ("D", "Patient data and recording", [
   ("D1", "NOW", "With the consent model described on the first page (one clearly worded item in the registration terms, no notice in each call): is this enough under the Personal Data Protection Act 2026 for sensitive health data, and under the Telecommunication Act, s.71? What wording must the terms carry? What about a family member who joins the call and never registered, children, and a patient who later withdraws consent?",
    "The Act asks for specific, explicit consent with the purpose and the keeping period stated, and puts the burden of proof on the company. Fines reported: BDT 25 to 50 lakh.",
    "The wording of the terms and the consent record kept for each patient."),
   ("D2", "NOW", "BMDC 5.4 requires explicit patient consent for every telemedicine consultation, recorded by the doctor. Is a button pressed at booking, saved with date and time in the record, an acceptable form?",
    "The guideline accepts email, text, or an audio or video statement.",
    "The consent step in booking."),
   ("D3", "NOW", "Personal Data Protection Act 2026: from which dates do its duties apply? Is the Authority formed? Do rules exist yet on breach reporting, retention, data classes, and transfer abroad? Does officer liability apply now?",
    "Act No. 63 of 2026, dated 10 April 2026. The text was machine-read from Bangla and needs a human check.",
    "The privacy policy, breach procedure and timetable."),
   ("D4", "NOW", "Must patient health data be stored inside Bangladesh? May services abroad be used for real patient data with consent: text messages, phone notifications, video relay, speech to text?",
    "The telehealth guideline says health data must stay in Bangladesh. The Act's rule on transfer abroad is not yet detailed.",
    "Where the servers are and which outside services may be used."),
   ("D5", "LATER", "When a patient asks to see, correct or delete records or recordings, what must the company do and within how many days? May recordings be kept if the patient asks for deletion?",
    "Not found in detail.",
    "The request process in the admin panel."),
  ]),
  ("E", "Later services: medicines, lab tests, insurance", [
   ("E1", "LATER", "If the app shows medicines and sends the order to a licensed partner pharmacy, does the platform need its own drug licence (Drugs and Cosmetics Act 2023, s.14)? What is the drug administration's current practice for online pharmacies? Who is liable for a dispensing mistake?",
    "Selling or displaying medicines on the internet needs a licence under s.14(2). The company plans to obtain the licence. BMDC 5.7.5: the patient must stay free to use any pharmacy.",
    "The design of the medicine order feature."),
   ("E2", "LATER", "Does arranging home sample collection through a partner laboratory make the platform a 'private laboratory', or require any licence of its own?",
    "No rule on home sample collection was found.",
    "The design of the lab test feature."),
   ("E3", "LATER", "To offer a partner insurer's hospital cash cover inside a health package, does the platform need a licence or permission from the insurance regulator? Which words may be used ('cashback' or 'insurance')?",
    "Hospital cash is insurance and must sit with a registered insurer.",
    "Whether and how packages can include cover."),
  ]),
  ("F", "Marketing and customer benefits", [
   ("F1", "NOW", "BMDC 5.8.1.4 lists 'soliciting patients for telemedicine through any advertisements or inducements' as doctor misconduct. May the platform: advertise the service; show doctor profiles and patient ratings; give discounts, a free follow-up or a priority slot to customers of the sister food brands?",
    "Other platforms advertise openly. The text is stricter than the practice.",
    "What the website and the benefit programme may show."),
   ("F2", "LATER", "The food shop would tell the health app only a customer's benefit level, matched by phone number, after the customer agrees. Health data never goes to the shop. Is this sharing acceptable under the data protection Act? Any wording rule so that no food product appears to treat an illness (Consumer Rights Protection Act 2009, s.44)?",
    "",
    "The link between the shop and the health app."),
  ]),
  ("G", "Payments", [
   ("G1", "NOW", "If the company collects patients' money and later pays doctors, does it need a Bangladesh Bank licence (Payment and Settlement Systems Act 2024, s.4(2); draft Payment System Operator Regulation of 4 Nov 2025, is it final)? Is the company outside the licence when it is the seller of the consultation and doctors are its suppliers? Or should a licensed payment company pay each party directly?",
    "The draft regulation reads as if holding money for others needs a licence (minimum capital BDT 1 crore), and a licence holder may do no other business.",
    "The software supports both ways. Your answer selects one."),
   ("G2", "NOW", "Refunds and prepaid amounts would sit as a balance inside the app, usable for the next consultation, and returned to bKash or card on request. Is that balance a stored-value wallet that needs a Bangladesh Bank licence?",
    "Not researched.",
    "Whether refunds go to an in-app balance or always straight back to the payment source."),
   ("G3", "NOW", "Is there a legal time limit to return money after a cancelled service?",
    "A press report on the Merchant Acquiring and Escrow Service Policy 2023 says refunds within 3 days.",
    "The refund timer."),
  ]),
 ]),
 ("T", "For the accountant", [
  ("T", "Tax and accounts", [
   ("T1", "NOW", "Is a doctor's consultation fee paid through the platform exempt from VAT? If the company is the seller of the whole consultation, does the exemption cover the full price or only the doctor's share?",
    "Press report of a revenue board order: medical and health services are exempt (First Schedule, VAT and Supplementary Duty Act 2012). Not read at source.",
    "Whether the receipt shows one line or two (medical service, platform fee)."),
   ("T2", "NOW", "What VAT rate applies to the platform's own service fee, and to prepaid health packages?",
    "Standard rate 15%. A press report says VAT on online platforms' commission went from 5% to 15%.",
    "The VAT setting for each kind of charge."),
   ("T3", "NOW", "When the company pays doctors: what income tax and VAT must be deducted at source, and which documents are needed from each doctor?",
    "Not researched.",
    "Doctor payout statements and the documents collected at doctor registration."),
   ("T4", "NOW", "Does the operating company need VAT registration before the first paid consultation? Which thresholds apply?",
    "Reported: registration above BDT 50 lakh yearly turnover; 4% turnover tax between BDT 30 and 50 lakh; some businesses must register regardless.",
    "Receipt numbering and tax fields."),
   ("T5", "NOW", "What must a receipt for a digital health service show? Is an official VAT form needed for each sale?",
    "",
    "The receipt layout."),
   ("T6", "LATER", "VAT on lab tests and medicines sold through partners.",
    "Reported: trade VAT on medicine 2.4%. Nothing found for lab tests.",
    "Tax settings for the later services."),
   ("T7", "NOW", "For prepaid packages and in-app balances: is the income, and any VAT, counted when the patient pays or when the consultation happens? How are refunds shown?",
    "",
    "How the ledger records prepaid money."),
   ("T8", "NOW", "New company or a unit of an existing company: what is the difference for tax and for the accounts?",
    "",
    "The chart of accounts for the health service."),
  ]),
 ]),
]

CSS = """
:root{--ink:#1d2430;--muted:#5b6575;--line:#d5dde3;--acc:#0f766e;--acc2:#e3f3f1;--found:#f6f7f9;--now:#b45309;--nowbg:#fff7e6;--later:#52606d;--laterbg:#eef2f4}
*{box-sizing:border-box}body{margin:0;background:#fff;color:var(--ink);font:14.5px/1.45 "Segoe UI",Arial,sans-serif}
.wrap{max-width:920px;margin:0 auto;padding:16px}
h1{font-size:22px;margin:6px 0 4px;color:var(--acc)}h2{font-size:18px;margin:26px 0 6px;color:var(--acc);border-top:2px solid var(--line);padding-top:10px}
h3{font-size:15.5px;margin:18px 0 6px}
.sub{color:var(--muted)}
.facts{border:1px solid var(--line);border-radius:8px;padding:8px 14px;margin:10px 0}
.facts ol{margin:4px 0;padding-left:20px}.facts li{margin:3px 0}
.who{display:flex;gap:12px;flex-wrap:wrap;margin:10px 0}.who label{flex:1;min-width:200px;font-size:13px;color:var(--muted)}
.who input{width:100%;border:1px solid var(--line);border-radius:6px;padding:6px;font:inherit}
.q{border:1px solid var(--line);border-radius:8px;padding:9px 12px;margin:8px 0;break-inside:avoid}
.qid{display:inline-block;background:var(--acc2);color:var(--acc);font-weight:700;border-radius:5px;padding:0 7px;margin-right:6px}
.tag{display:inline-block;font-size:11.5px;font-weight:700;border-radius:5px;padding:0 6px;margin-right:6px}
.tag.NOW{background:var(--nowbg);color:var(--now)}.tag.LATER{background:var(--laterbg);color:var(--later)}
.qt{font-weight:600}
.found,.use{font-size:13px;margin-top:5px}.found{background:var(--found);border-radius:6px;padding:4px 8px}.use{color:var(--muted)}
textarea{width:100%;min-height:64px;border:1px solid var(--line);border-radius:6px;padding:7px;font:inherit;margin-top:6px}
.bar{position:sticky;top:0;background:#fff;padding:8px 0;display:flex;gap:12px;align-items:center;flex-wrap:wrap;border-bottom:1px solid var(--line);z-index:5}
button{background:var(--acc);color:#fff;border:0;border-radius:7px;padding:7px 13px;font:inherit;cursor:pointer}
button.ghost{background:#fff;color:var(--acc);border:1px solid var(--acc)}
#ok{color:var(--acc);font-weight:600}
@page{size:A4;margin:12mm}
@media print{.bar{display:none}body{font-size:10.5pt}.wrap{max-width:none;padding:0}textarea{min-height:70px}h2{break-before:page}h3{break-after:avoid}}
"""

JS = """
const K=%(key)s;
function data(){const d={};document.querySelectorAll("[data-k]").forEach(x=>{if(x.value)d[x.dataset.k]=x.value});return d}
function load(){let d={};try{d=JSON.parse(localStorage.getItem(K)||"{}")}catch(x){}document.querySelectorAll("[data-k]").forEach(x=>{if(d[x.dataset.k]!==undefined)x.value=d[x.dataset.k]})}
function prog(){const a=[...document.querySelectorAll("textarea[data-k]")];document.getElementById("prog").textContent=a.filter(x=>x.value.trim()).length+" of "+a.length+" answered"}
function keep(){try{localStorage.setItem(K,JSON.stringify(data()))}catch(x){}prog()}
document.addEventListener("input",keep);
document.getElementById("save").onclick=()=>{const b=new Blob([JSON.stringify(data(),null,2)],{type:"application/json"});const a=document.createElement("a");a.href=URL.createObjectURL(b);a.download=%(fname)s;document.body.appendChild(a);a.click();a.remove();document.getElementById("ok").textContent="Saved. Please send this file back to the company."};
document.getElementById("print").onclick=()=>window.print();
load();prog();
"""


def e(s):
    return html.escape(s, quote=False)


def item(qid, when, q, found, use):
    label = "Needed before real patients" if when == "NOW" else "Needed before that later service"
    h = [f'<div class="q"><div><span class="qid">{qid}</span><span class="tag {when}">{label}</span></div>',
         f'<div class="qt">{e(q)}</div>']
    if found:
        h.append(f'<div class="found"><b>What our research found (not confirmed):</b> {e(found)}</div>')
    h.append(f'<div class="use"><b>What the software does with your answer:</b> {e(use)}</div>')
    h.append(f'<textarea data-k="{qid}" placeholder="Answer"></textarea></div>')
    return "".join(h)


count = {"L": 0, "T": 0, "NOW": 0, "LATER": 0}
ids = []
body = ['<div class="wrap"><h1>Health app: questions for the lawyer and the accountant</h1>',
        '<div class="sub">Prepared 3 December 2026. The product is at the planning stage; nothing is live. The notes under each question are leads from desk research, '
        'not legal or tax advice, and several come from press reports or machine-read Bangla law texts. Please correct anything that is wrong. Amounts in BDT.</div>',
        '<div class="bar"><span id="prog"></span><button id="save">Save answers</button><button id="print" class="ghost">Print</button><span id="ok"></span></div>',
        '<div class="who"><label>Answered by (name, firm)<input data-k="_name"></label><label>Date<input data-k="_date"></label></div>',
        '<div class="facts"><b>How the product will work (the facts behind the questions)</b><ol>' + "".join(f"<li>{e(f)}</li>" for f in FACTS) + '</ol></div>']
first = True
for pid, ptitle, groups in Q:
    n = sum(len(g[2]) for g in groups)
    body.append(f'<h2 class="{"first" if first else ""}">{e(ptitle)} ({n} questions)</h2>')
    first = False
    for gid, gtitle, items in groups:
        if pid == "L":
            body.append(f'<h3>{gid}. {e(gtitle)}</h3>')
        for it in items:
            body.append(item(*it))
            ids.append(it[0])
            count[pid] += 1
            count[it[1]] += 1
body.append('</div>')
js = JS % {"key": json.dumps("health-app-adviser-q-2026-12-03"), "fname": json.dumps("health-app-adviser-answers-2026-12-03.json")}
page = ('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        f'<title>Health app: adviser questions</title><style>{CSS}</style></head><body>{"".join(body)}<script>{js}</script></body></html>')
assert len(ids) == len(set(ids)), "duplicate id"
assert "\u2014" not in page, "em dash found"
out = OUT / "HEALTH-APP-ADVISER-QUESTIONS-2026-12-03.html"
out.write_text(page, encoding="utf-8")
pdf = OUT / "HEALTH-APP-ADVISER-QUESTIONS-2026-12-03.pdf"
subprocess.run([CHROME, "--headless", "--disable-gpu", "--no-pdf-header-footer", f"--print-to-pdf={pdf}", out.as_uri()], check=True, capture_output=True)
print(count, "bytes", len(page.encode("utf-8")), "->", out.name, pdf.name, pdf.stat().st_size)
