"""Build the fillable question form for the Azmion health app (English), 3 Dec 2026.
Output: HEALTH-APP-QUESTIONS-2026-12-03.html (auto-keeps typing, Save my answers -> JSON).
Each item: (id, question, why it matters, recommendation, reference, kind)  kind: "a" answer, "g" agree/change.
Pattern reused from the dealer question pages (same JS, proven 2 Dec 2026).
"""
import html, json, pathlib

OUT = pathlib.Path(r"H:\WORK\AZMION\healthcare-app-2026-12-03")

Q = [
 ("A", "The company and the people", [
  ("A1", "Who will legally run the medical service: Azmion, Bor de Guna, or a new company?",
   "This decides who holds any licence, who signs with doctors, who owns the App Store and Play Store accounts, and how patient money may be collected.",
   "A separate company (or a clearly separate legal unit) for the health service, with Azmion as the software builder. It keeps medical liability away from the food business. The lawyer chooses the exact form.",
   "R1 regulation; R2 store rules (organisation account with D-U-N-S)", "a"),
  ("A2", "Is a hospital, clinic or group of doctors already agreed as a medical partner? If yes, who?",
   "Without doctors on duty there is no product. A partner with a real clinic also widens what may be prescribed (see F6).",
   "Sign one partner clinic or hospital before design is frozen.",
   "BMDC guideline 5.6.2, 5.7.4", "a"),
  ("A3", "Who will be the medical lead: one senior BMDC-registered doctor who owns the clinical rules (medicine lists, danger signs, what the chatbot may say)?",
   "Software people must not decide clinical rules. The BMDC medicine annex has contradictions that only a doctor can settle.",
   "Name one doctor before design starts. Part time is enough at the beginning.",
   "R5 audit, section B and C", "a"),
  ("A4", "Who approves this project, who will read the final document, and in which language?",
   "I write the document for its reader.",
   "English PDF with a one-page Bangla summary on top.", "", "a"),
  ("A5", "Is there a launch date in mind, and what is the reason for that date?",
   "A date fixed before the licence check and the phone trial becomes a promise we may not keep.",
   "Set the date after section F (rules) and J3 (phone trial) are answered. Until then use phases, not dates.", "", "a"),
  ("A6", "Budget: is there a band for (a) building and (b) monthly running cost?",
   "The largest monthly cost is not servers, it is doctors on shift. Then SMS, video minutes and AI.",
   "Give two bands, build and monthly. I will then size the first launch to fit.", "", "a"),
  ("A7", "Who builds it: the current in-house team, new hires, an outside team, or a mix?",
   "iOS, Android, doctor console, website, backend, video and AI is too much for one person beside the ERP work.",
   "A small in-house core: one lead, one mobile developer, one backend developer, one designer, one tester. Outside help only for clearly separate pieces.", "", "a"),
  ("A8", "App name: who chooses it and by when?",
   "The name must be free as a trademark, a web address, and in both app stores, and must not sound like a medical promise.",
   "Shortlist 3 names; I check web address and store availability; the lawyer checks the trademark.", "", "a"),
 ]),
 ("B", "First launch: what is in it", [
  ("B1", "What goes into the first launch?",
   "The notes describe six businesses in one app. Launching all at once delays everything.",
   "First launch = instant GP call + scheduled specialist call + health vault + e-prescription + payment + in-app support. Lab, pharmacy, nursing and insurance come in later phases.",
   "R3 market: complaints are about reliability, not missing features", "a"),
  ("B2", "Doctor's AI: must it be in the first launch?",
   "Live Bangla speech-to-text is the least proven part (no published accuracy for mixed Bangla and English).",
   "Launch with the pre-visit brief and after-call drafts for a few pilot doctors. Add live prompts only after the Bangla test (J3) passes.",
   "R2 technology section D", "a"),
  ("B3", "Instant GP call hours at launch: 24 hours, or fixed hours?",
   "The top complaint against existing apps: paid first, then no doctor came.",
   "Fixed hours first (for example 8 am to midnight) shown honestly in the app; go to 24 hours when the doctor team is ready.",
   "R3 market complaints 1", "a"),
  ("B4", "Which specialities at launch?",
   "Each speciality needs enough doctors to keep slots open.",
   "Five or six in high demand (medicine, child, women's health, skin, diabetes). The medical lead decides.", "", "a"),
  ("B5", "Service only for patients inside Bangladesh at launch?",
   "The BMDC guideline limits telemedicine practice to the territory of Bangladesh.",
   "Yes. Bangladeshis abroad only after the lawyer confirms.", "BMDC guideline 3.4", "g"),
  ("B6", "Languages of the app.", "",
   "Bangla first, with an English switch. Prescription directions in the patient's chosen language.", "BMDC guideline 6.1.1.1", "g"),
  ("B7", "Release order of iPhone, Android and web.",
   "About 92% of phones in Bangladesh are Android.",
   "Build both phone apps from one codebase. Release Android and web first if the iPhone review is slow; never wait for all three.", "R3 device reality", "g"),
 ]),
 ("C", "Doctors", [
  ("C1", "Where do the doctors come from?",
   "Instant calls need guaranteed doctors; a directory of freelancers cannot guarantee that.",
   "A small salaried duty GP team for instant calls, plus specialists who join on revenue share.", "", "a"),
  ("C2", "How are doctors paid?", "",
   "Duty GPs by shift. Specialists set their own fee and the platform keeps a service fee. The numbers are yours.", "", "a"),
  ("C3", "Doctor verification: BMDC number checked by our staff, NID, certificates, a short video interview, and a re-check every year. Agree?",
   "The platform is obligated to ensure every doctor is BMDC-registered and to show name, qualification, registration number and contact.",
   "", "BMDC guideline 7.1, 7.2", "g"),
  ("C4", "If the doctor does not join in time: what happens?",
   "This is the number one complaint in the market.",
   "Instant call: another doctor is tried after 3 minutes, automatic refund to the in-app wallet after 10. Scheduled call: the patient chooses refund or a new slot. No staff approval needed.",
   "R3 market gap list", "a"),
 ]),
 ("D", "Patient-side AI chatbot", [
  ("D1", "The split, after reading the BMDC guideline. AI alone: general health knowledge, which type of doctor fits, how to use the app, what a medicine is for in general. Anything specific to this patient's own condition: the AI prepares it and a duty doctor replies in his or her own name. Agree?",
   "Section 7.4: AI platforms are not allowed to counsel patients or prescribe; counselling must be delivered directly by a registered doctor. Counselling means specific advice to a patient (5.7.3). Section 7.6: BMDC may blacklist a platform, and then no doctor may use it. A note at the end of an AI answer does not change who gave the advice.",
   "Agree. It still gives 'no appointment for small things': the doctor answers by text within minutes, and text is a lawful mode in which common medicines (List O) may be prescribed.",
   "BMDC guideline 5.7.2, 5.7.3, 7.4, 7.6; R5 audit", "g"),
  ("D2", "Price of the doctor-reviewed chat.", "",
   "A small fee, or included in a package. The first one free.", "", "a"),
  ("D3", "The chatbot reads the patient's profile only to pick the right doctor and to prepare the doctor's draft. Agree?",
   "Advice personalised from the record is 'specific advice', which must come from a doctor.", "", "BMDC guideline 5.7.3", "g"),
  ("D4", "May the chatbot name medicines to take?",
   "Naming a medicine to take is prescribing.",
   "No. It may explain in general what a medicine on the patient's own prescription is for. It never says start, stop or change a dose.", "BMDC guideline 7.4", "g"),
  ("D5", "Danger signs (chest pain, breathing trouble, a child who cannot be woken, heavy bleeding and so on): warning shown first, with one button to reach a doctor now. The list is owned by the medical lead. Agree?",
   "In an emergency the guideline wants first aid advice and in-person care at the earliest.", "", "BMDC guideline 3.6.3.3, 6.4", "g"),
 ]),
 ("E", "Doctor's AI assistant", [
  ("E1", "What happens to the call audio after the note is written?",
   "Stored audio is the most sensitive data we would hold. The interaction log must be kept in any case.",
   "Delete the audio soon after the doctor signs the note. Keep the transcript linked to the note so the doctor can check any sentence. The lawyer sets the keeping period.",
   "R3 AI lessons; BMDC guideline 5.8.2", "a"),
  ("E2", "Is the authority content for patient speech and records to be processed by an AI company outside Bangladesh?",
   "A health directorate guideline says health data must stay in Bangladesh; its legal force is unclear. Good Bangla speech services today are foreign.",
   "Let the lawyer answer first. I design the AI part so the vendor can be swapped, and test with made-up consultations until then.",
   "R1 regulation fact 3", "a"),
  ("E3", "Approve a Bangla accuracy test before any promise about live AI: ten mock consultations (doctor and patient acted by staff) run through two speech services?", "",
   "Yes. It is cheap and decides Phase 2.", "R2 technology section D", "g"),
 ]),
 ("F", "Rules and licences", [
  ("F1", "Which lawyer and which accountant, and when can they sit with our question list?",
   "The research found 16 points only a lawyer can settle, and tax points for an accountant.",
   "One sitting each before the design is frozen. I prepare their question page.", "R1 'Things a lawyer must confirm'", "a"),
  ("F2", "Who will ask the health directorate (DGHS) in writing whether a telehealth platform licence is being issued, and how to apply?",
   "Their guideline says independent apps need a licence; no issued licence could be found.",
   "The lawyer, or a company officer with the lawyer's letter.", "R1 regulation fact 4", "a"),
  ("F3", "Plan to keep patient data on servers inside Bangladesh from day one?",
   "It costs more effort (fewer ready-made services locally), but moving a live health system later is far harder.",
   "Yes, plan for in-country hosting unless the lawyer clears otherwise.", "R1 fact 3; R4 hosting", "g"),
  ("F4", "Consent to the consultation itself: one clear 'I agree to consult by telemedicine' step at each booking, saved in the patient record. Agree?",
   "The guideline requires explicit consent for every telemedicine consultation, recorded by the doctor. This is a different consent from the AI decision that is already locked.",
   "", "BMDC guideline 5.4, 5.4.1, flow charts", "g"),
  ("F5", "A child may consult only with an identified adult present. Agree?", "", "", "BMDC guideline 5.2.3", "g"),
  ("F6", "Prescribing limits for a phone-only service. Common long-term medicines (blood pressure, diabetes, thyroid) sit in List B-1, which needs an earlier in-person visit with the same doctor within 6 weeks. Phone-only allows List O (any mode), List A (video) and refills. Which way?",
   "This shapes the whole product: phone-only, or phone plus partner clinics.",
   "Phone plus partner clinics: the first visit for long-term illness happens in person, follow-ups on the app. The medical lead and lawyer confirm my reading first.",
   "BMDC guideline 5.6.2, 5.7.4 table, Annexure 2", "a"),
  ("F7", "Marketing rule: we advertise the service, never individual doctors; the Bionic perks are checked by the lawyer against the 'inducements' wording. Agree?",
   "The guideline lists soliciting patients through advertisements or inducements as doctor misconduct.", "", "BMDC guideline 5.8.1.4", "g"),
 ]),
 ("G", "Money", [
  ("G1", "Money flow: (a) the company sells the service and pays doctors and partners as its suppliers, or (b) a licensed payment company pays each party directly?",
   "Holding patients' money and then paying others may itself need a Bangladesh Bank licence (draft regulation, Nov 2025).",
   "The lawyer picks. I lean to (a): simpler to build and to refund.", "R4 local infrastructure fact 1", "a"),
  ("G2", "Price position: low (instant GP around BDT 50 to 100), middle, or premium?",
   "Market today: instant GP from BDT 50, doctors BDT 200 to 800, specialists BDT 500 to 1,260, plans BDT 99 to 500 a month, premium far higher.",
   "Middle: priced above the cheapest and sold on 'the doctor really comes, or your money is back at once'. The numbers are yours.", "R3 price landscape", "a"),
  ("G3", "Packages at launch: prepaid for 3, 6 or 12 months, no automatic renewal. Agree?",
   "bKash asks for the PIN on every payment, so true auto-renewal cannot be promised.", "", "R4 fact 3", "g"),
  ("G4", "Refund rule.", "Slow refunds are the second biggest complaint.",
   "Instant refund to the in-app wallet, automatic. Back to bKash or card on request within a stated number of days.", "R3 complaints 2", "a"),
  ("G5", "Free follow-up to show test reports to the same doctor (within 7 days)?",
   "Users resent paying twice to show reports. The guideline itself treats this as the same consultation 'paused' and resumed.",
   "Yes.", "BMDC guideline 5.5.1; R3 complaints 4", "g"),
  ("G6", "Payment gateway at launch.", "",
   "One aggregator that brings bKash, Nagad, Rocket and cards together; a direct bKash connection later for lower fees.", "R4 payments", "a"),
 ]),
 ("H", "The Bionic / Bor de Guna link", [
  ("H1", "What unlocks perks for shop customers?", "",
   "Simple tiers by shop spending in the last 90 days. The shop sends the health app only the tier, matched by phone number, after the customer agrees.", "", "a"),
  ("H2", "One-way wall: perks flow from shop to health app; health data never goes to the shop, to marketing, or to advertising tools (no ad tracking code inside the health app). Agree?",
   "Health data is 'sensitive' under the Personal Data Protection Act 2026; Apple also bars health data from advertising use.", "", "R1 fact 2; Apple guideline 5.1.2(vi)", "g"),
  ("H3", "Which perks?", "Nothing may suggest that a food product treats an illness.",
   "Consultation discount, one free follow-up, priority slot, extra vault storage.", "Consumer Rights Protection Act 2009 s.44", "a"),
 ]),
 ("I", "Later phases: partners", [
  ("I1", "Medicines: partner with licensed pharmacies, or own pharmacy?",
   "Selling or showing medicines online needs a drug administration licence. The patient must stay free to use any pharmacy.",
   "Partner pharmacies. The prescription is always downloadable.", "R1 fact 7; BMDC guideline 5.7.5", "a"),
  ("I2", "Lab tests and home sample collection: partner labs, starting in which city?", "",
   "Licensed partner labs, one city first.", "", "a"),
  ("I3", "Hospital cash-back or insurance.", "It is insurance and must sit with a registered insurer.",
   "Later phase, with an insurer as partner.", "R1 fact 10", "g"),
  ("I4", "Home nursing and physiotherapy.", "", "Later phase.", "", "g"),
 ]),
 ("J", "Technology approvals", [
  ("J1", "Approve the main stack: phone apps in React Native (Expo), web in React, one backend on PostgreSQL, LiveKit for video, records shaped on the national FHIR guide?",
   "It is the only option where one team covers iPhone, Android, the doctor's web console and a search-friendly website.",
   "Approve, subject to the phone trial (J3).", "R2 technology; graded in chat 3 Dec", "g"),
  ("J2", "Backend language: TypeScript, or Laravel (PHP)?",
   "TypeScript shares one contract with the apps and web. Laravel is what the company already runs in production.",
   "TypeScript, by a small margin. Either is sound.", "", "a"),
  ("J3", "Approve a short trial before the stack is final: (1) ring a closed app on a Xiaomi or Realme phone and an iPhone, (2) a call on a slow connection, (3) the Bangla test in E3?", "",
   "Yes.", "R2 'nothing was tested on a device'", "g"),
  ("J4", "Who starts the company's D-U-N-S number and the Apple and Google organisation accounts?",
   "Both stores require an organisation account for medical apps. It can take weeks and depends on A1.",
   "Start the week A1 is answered.", "R2 store rules", "a"),
  ("J5", "Design first in Figma (patient flow, doctor console, design system) before any code?", "",
   "Yes. A new Figma file for this product.", "", "g"),
 ]),
 ("K", "Anything more to send", [
  ("K1", "More notes, recordings or messages from the authority about this app (put files in Downloads and write the names here).", "", "", "", "a"),
  ("K2", "Anything I have understood wrongly so far.", "", "", "", "a"),
 ]),
]

CSS = """
:root{--bg:#f6f7f9;--card:#fff;--ink:#1d2430;--muted:#5b6575;--line:#dde2ea;--acc:#0f766e;--acc2:#e3f3f1;--sug:#f3f8ee;--sugline:#cfe3bf;--why:#fff8e6;--whyline:#ecd9a0}
@media (prefers-color-scheme: dark){:root{--bg:#12151b;--card:#1b2029;--ink:#e6e9ef;--muted:#9aa4b2;--line:#2c3340;--acc:#4fd1c5;--acc2:#16302e;--sug:#1c2a1d;--sugline:#2f4a31;--why:#2a2414;--whyline:#5a4a1c}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 "Segoe UI",system-ui,sans-serif}
.wrap{max-width:900px;margin:0 auto;padding:16px}
h1{font-size:22px;margin:8px 0 4px}h2{font-size:18px;margin:28px 0 10px;padding-top:8px;border-top:2px solid var(--line)}
.intro{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:12px 14px;color:var(--muted)}
.q{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:12px 14px;margin:10px 0}
.qid{display:inline-block;background:var(--acc2);color:var(--acc);font-weight:700;border-radius:6px;padding:0 8px;margin-right:6px}
.qt{font-weight:600}
.why{background:var(--why);border:1px solid var(--whyline);border-radius:8px;padding:6px 10px;margin:8px 0 0;font-size:14px}
.sug{background:var(--sug);border:1px solid var(--sugline);border-radius:8px;padding:6px 10px;margin:8px 0;font-size:14px}
.ref{color:var(--muted);font-size:12.5px;margin-top:4px}
.opts{display:flex;flex-wrap:wrap;gap:14px;margin:8px 0 4px;font-size:14px}
textarea{width:100%;min-height:58px;border:1px solid var(--line);border-radius:8px;padding:8px;font:inherit;background:var(--bg);color:var(--ink)}
.bar{position:sticky;top:0;z-index:5;background:var(--bg);padding:8px 0;display:flex;gap:12px;align-items:center;flex-wrap:wrap;border-bottom:1px solid var(--line)}
button{background:var(--acc);color:#fff;border:0;border-radius:8px;padding:8px 14px;font:inherit;cursor:pointer}
#ok{color:var(--acc);font-weight:600}
"""

JS = """
const K=%(key)s;
function data(){const d={};document.querySelectorAll("[data-k]").forEach(x=>{if(x.value)d[x.dataset.k]=x.value});document.querySelectorAll("input[type=radio]:checked").forEach(r=>{d[r.name]=r.value});return d}
function load(){let d={};try{d=JSON.parse(localStorage.getItem(K)||"{}")}catch(x){}document.querySelectorAll("[data-k]").forEach(x=>{if(d[x.dataset.k]!==undefined)x.value=d[x.dataset.k]});document.querySelectorAll("input[type=radio]").forEach(r=>{if(d[r.name]===r.value)r.checked=true})}
function prog(){const ids=[...new Set([...document.querySelectorAll(".q")].map(q=>q.dataset.id))];const d=data();const n=ids.filter(i=>d[i+"_c"]||d[i+"_t"]).length;document.getElementById("prog").textContent=n+" of "+ids.length+" answered"}
function keep(){try{localStorage.setItem(K,JSON.stringify(data()))}catch(x){}prog()}
document.addEventListener("input",keep);document.addEventListener("change",keep);
document.getElementById("save").onclick=()=>{const b=new Blob([JSON.stringify(data(),null,2)],{type:"application/json"});const a=document.createElement("a");a.href=URL.createObjectURL(b);a.download=%(fname)s;document.body.appendChild(a);a.click();a.remove();document.getElementById("ok").textContent=%(okmsg)s};
load();prog();
"""

def esc(s):
    return html.escape(s, quote=True)

def item(qid, q, why, rec, ref, kind):
    h = [f'<div class="q" data-id="{qid}"><div><span class="qid">{qid}</span><span class="qt">{esc(q)}</span></div>']
    if why:
        h.append(f'<div class="why"><b>Why it matters:</b> {esc(why)}</div>')
    if rec:
        h.append(f'<div class="sug"><b>My recommendation:</b> {esc(rec)}</div>')
    if kind == "g":
        opts = ["Agree", "Change (write below)", "Later"]
    elif rec:
        opts = ["Use your recommendation", "My answer below", "Later"]
    else:
        opts = ["My answer below", "Later"]
    h.append('<div class="opts">' + "".join(
        f'<label><input type="radio" name="{qid}_c" value="{esc(o)}"> {esc(o)}</label>' for o in opts) + '</div>')
    h.append(f'<textarea data-k="{qid}_t" placeholder="Your answer or note"></textarea>')
    if ref:
        h.append(f'<div class="ref">Based on: {esc(ref)}</div>')
    h.append('</div>')
    return "".join(h)

n = sum(len(s[2]) for s in Q)
intro = ("Every open question for the health app, in one place. Each has a short <b>why it matters</b> and <b>my recommendation</b>, "
         "so one click on \"Use your recommendation\" or \"Agree\" is a full answer. \"Later\" is fine. "
         "Your typing is kept in this browser automatically. When done for now, press <b>Save my answers</b> and tell Claude "
         "<b>\"health answers saved\"</b>. Already decided and not asked again: the AI listens silently, with patient consent taken in the terms at registration; "
         "the patient chatbot does both levels (D1 asks only how the two levels are divided). "
         "Legal and tax points are leads from research and must be confirmed by a lawyer and an accountant.")
body = [f'<div class="wrap"><h1>Health app: questions for you ({n})</h1><div class="intro">{intro}</div>',
        '<div class="bar"><span id="prog"></span><button id="save">Save my answers</button><span id="ok"></span></div>']
for sid, stitle, items in Q:
    body.append(f'<h2>{esc(sid)}. {esc(stitle)}</h2>')
    for it in items:
        body.append(item(*it))
body.append('</div>')
js = JS % {"key": json.dumps("health-app-q-2026-12-03"),
           "fname": json.dumps("joy-health-app-answers-2026-12-03.json"),
           "okmsg": json.dumps("Saved to Downloads. Tell Claude: health answers saved")}
page = ('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        f'<title>Health app questions</title><style>{CSS}</style></head><body>{"".join(body)}<script>{js}</script></body></html>')
out = OUT / "HEALTH-APP-QUESTIONS-2026-12-03.html"
out.write_text(page, encoding="utf-8")
ids = [it[0] for s in Q for it in s[2]]
assert len(ids) == len(set(ids)), "duplicate question id"
assert "\u2014" not in page, "em dash found"
print("questions", n, "bytes", len(page.encode("utf-8")), "->", out)
