"""Question sheet for the medical lead (4 Dec 2026). The audit found that the plan gives the medical lead 13 jobs
but no document asks him anything, and that clinical questions had been sent to the lawyer.
Output: HEALTH-APP-MEDICAL-LEAD-QUESTIONS-2026-12-04.html (fillable) + .pdf. Styling and save logic reused from the adviser sheet.
Item: (id, when, question, why we ask, what the software does)   when: DESIGN / NOW / AI
"""
import html, json, pathlib, subprocess

HERE = pathlib.Path(__file__).resolve().parent
OUT = HERE.parent
CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
v1 = (HERE / "build_adviser_sheet.py").read_text(encoding="utf-8").split("\ncount = {")[0]
ns = {}
exec(compile(v1, "v1", "exec"), ns)
CSS, JS = ns["CSS"], ns["JS"]

FACTS = [
 "Patients in Bangladesh consult BMDC-registered doctors by video or audio call from a phone app or a website. The first service area is Barguna.",
 "Before the call the patient states the problem (typed or as a voice note) and can upload reports and old prescriptions.",
 "The doctor writes an electronic prescription in the system. A rule check follows the BMDC Telemedicine Guidelines (July 2020): Lists O, A, B and the prohibited list.",
 "Later, an AI listens to the call silently and prepares a draft note and a draft prescription. Only the doctor signs and sends. The AI never talks to the patient during a call.",
 "A patient-side AI helper gives general health information and helps choose the kind of doctor. Anything about the patient's own condition goes to a doctor.",
 "Every number you give here (ages, minutes, days, lists) becomes a setting that you can change later without new software.",
]

Q = [
 ("E", "Emergencies", [
  ("M1", "DESIGN", "Please list the danger signs for adults, for children and in pregnancy, in plain Bangla, that must stop a normal booking. For each, what should the patient see first?",
   "Today the plan has no danger-sign check in booking. A patient with chest pain could book a slot for next week.",
   "A danger-sign screen at the start of every booking and every instant request. Emergency number and nearest hospital first, doctor second."),
  ("M2", "DESIGN", "Which hospitals and health complexes in Barguna go on the emergency list, and in which order should they appear with the national emergency number 999?",
   "The list is kept per area, so new areas can be added.",
   "The emergency page and the danger-sign screen."),
  ("M3", "DESIGN", "When a danger sign appears during a call, what must the doctor record (advice given, facility named, a follow-up check)?",
   "BMDC 6.4: in every emergency the patient must be advised to go in person at the earliest.",
   "An 'emergency referral' outcome on the consultation, with a follow-up task."),
 ]),
 ("P", "Patients, children and intake", [
  ("M4", "DESIGN", "Up to what age is a patient a child in the system? Under what age is body weight required before a prescription? Who counts as the adult who must be present, and how does the doctor confirm that on an audio-only call?",
   "BMDC 5.2.3 asks the doctor to ask the age. The data law treats under 18 as a child.",
   "Age bands, a weight field, and an 'adult present' tick for the doctor."),
  ("M5", "DESIGN", "Which questions must every intake ask: pregnancy, breastfeeding, kidney or liver disease, weight, allergies, current medicines? Which are only for certain ages or sexes?",
   "The current profile has age, sex, blood group, allergy, long-term illness and current medicines only.",
   "The intake form and the profile."),
  ("M6", "DESIGN", "Wording of the doctor's opening (name, qualification, BMDC 5.2.4) and of the patient identity check (name, age, address, BMDC 5.2.1 and 5.2.2).",
   "",
   "A short checklist on the doctor's call screen."),
  ("M7", "NOW", "The 5 or 6 specialities to launch with, and the conditions that must never be handled by telemedicine (always send in person).",
   "",
   "The speciality list and a 'not suitable for telemedicine' message."),
 ]),
 ("R", "Prescribing", [
  ("M8", "DESIGN", "Required fields of an electronic prescription. For how many days is a prescription valid? Are refills allowed, and how is a refill shown?",
   "The BMDC annex gives no sample format. BMDC asks for the registration number on every prescription.",
   "The prescription template and its validity date."),
  ("M9", "DESIGN", "Please confirm our reading of the lists: List O in any mode; List A by video, on a first consultation or to continue; List B only as a follow-up within 6 weeks of an in-person visit with the same doctor. If a video call drops to audio, how many minutes of video still count as a video consultation?",
   "Calls fall back to audio by themselves on a weak network, so the mode can change during a consultation.",
   "The rule check uses the mode the call really ran in, and stamps the rule version on each prescription."),
  ("M10", "NOW", "Sleeping, anxiety and strong pain medicines that appear inside the allowed lists (for example clonazepam, zolpidem, tramadol): block all, block some, or warn? This is beyond what the law already blocks; the lawyer gives the legal list.",
   "The annex lists some of these as allowed while the table prohibits narcotic and psychotropic substances.",
   "A blocked list no doctor can pass, and a warning list."),
  ("M11", "NOW", "Antibiotics by audio or text consultation: allow, warn, or block?",
   "",
   "The rule for each mode."),
  ("M12", "NOW", "Which interaction or allergy severity blocks a medicine, which only warns? May the doctor override with a written reason?",
   "",
   "The interaction check."),
  ("M13", "NOW", "Should the diagnosis be free text, or picked from a coded list (ICD), or both?",
   "A diagnosis is required before signing.",
   "The diagnosis field."),
  ("M14", "NOW", "Report-review window for a paused consultation (days). When does a new problem need a new consultation?",
   "The plan promises a free follow-up to show test reports.",
   "The follow-up window setting."),
  ("M15", "NOW", "Time limit to sign after the call. If the doctor cannot sign, who tells the patient, and what is offered?",
   "Another doctor cannot sign for a call he or she did not do.",
   "The unsigned-prescription timer and the alert to the duty supervisor."),
 ]),
 ("L", "Reports and incidents", [
  ("M16", "NOW", "Which lab values in an uploaded report must trigger a same-day alert to a duty doctor, and what is the patient told?",
   "Reports can be uploaded at any time, also between consultations.",
   "A critical-value list and an alert."),
  ("M17", "NOW", "What counts as a clinical incident? Who reviews it? When is a side effect reported to the drug administration? When may a signed prescription be amended or cancelled?",
   "No incident or correction path exists in the plan yet.",
   "An incident form, a review queue, and prescription versions with a 'cancelled' state on the QR check."),
  ("M18", "NOW", "Which questions may a duty doctor answer by text, and when must it become a call or an in-person referral?",
   "",
   "The rules of the doctor chat."),
  ("M19", "NOW", "For which specialities or kinds of consultation should video not be recorded (audio only, or no recording)?",
   "Women's health and skin are likely launch specialities; stored video of an examination is the most sensitive data the system holds.",
   "A recording mode per speciality."),
 ]),
 ("A", "The AI", [
  ("M20", "AI", "Is it safe for the patient helper to say that a value is inside or outside the range printed on the patient's own report? Which tests and which patients (children, pregnancy) must be excluded?",
   "The printed range does not fit children or pregnancy, and 'normal' can falsely reassure. This is switched off until you answer.",
   "The report reader stays off, shows the raw value only, or also says inside or outside the range."),
  ("M21", "AI", "Which parts of an AI draft note must the doctor confirm one by one before signing? How many signed notes per doctor per month are spot-checked, and by whom?",
   "Studies of AI notes find that leaving something out is more common than making something up.",
   "The confirmation step and the quality review sample."),
  ("M22", "AI", "Pass mark for the Bangla speech test, for example the errors allowed in medicine names and doses. Who scores it? May the test use Barguna speakers in real home noise?",
   "Open Bangla speech models are unproven on mixed Bangla and English medical speech.",
   "The go or no-go gate before the AI is used on real calls."),
  ("M23", "AI", "Who writes and approves health education content for the patient helper, and how often is it reviewed?",
   "",
   "The content library the helper is allowed to use."),
 ]),
]

LABEL = {"DESIGN": "Needed before the screens are final", "NOW": "Needed before real patients", "AI": "Needed before the AI is switched on"}
CSS += """
.tag.DESIGN{background:#fdecec;color:#c62828}.tag.AI{background:#f1eeff;color:#4636b8}
"""


def e(s):
    return html.escape(s, quote=False)


def item(qid, when, q, why, use):
    h = [f'<div class="q"><div><span class="qid">{qid}</span><span class="tag {when}">{LABEL[when]}</span></div>',
         f'<div class="qt">{e(q)}</div>']
    if why:
        h.append(f'<div class="found"><b>Why we ask:</b> {e(why)}</div>')
    h.append(f'<div class="use"><b>What the software does with your answer:</b> {e(use)}</div>')
    h.append(f'<textarea data-k="{qid}" placeholder="Answer"></textarea></div>')
    return "".join(h)


count = {"DESIGN": 0, "NOW": 0, "AI": 0}
ids = []
body = ['<div class="wrap"><h1>Health app: questions for the medical lead</h1>',
        '<div class="sub">Prepared 4 December 2026. The product is at the planning stage; nothing is live and no real patient data exists. '
        'These are the clinical decisions the software needs from a doctor. Short answers are fine; "not sure yet" is also an answer.</div>',
        '<div class="bar"><span id="prog"></span><button id="save">Save answers</button><button id="print" class="ghost">Print</button><span id="ok"></span></div>',
        '<div class="who"><label>Answered by<input data-k="_name"></label><label>Date<input data-k="_date"></label></div>',
        '<div class="facts"><b>How the product will work</b><ol>' + "".join(f"<li>{e(f)}</li>" for f in FACTS) + '</ol></div>']
for gid, gtitle, items in Q:
    body.append(f'<h3>{e(gtitle)} ({len(items)})</h3>')
    for it in items:
        body.append(item(*it))
        ids.append(it[0])
        count[it[1]] += 1
body.append('</div>')
js = JS % {"key": json.dumps("health-app-medical-lead-q-2026-12-04"), "fname": json.dumps("health-app-medical-lead-answers-2026-12-04.json")}
page = ('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        f'<title>Health app: medical lead questions</title><style>{CSS}</style></head><body>{"".join(body)}<script>{js}</script></body></html>')
assert len(ids) == len(set(ids)), "duplicate id"
assert "\u2014" not in page, "em dash found"
out = OUT / "HEALTH-APP-MEDICAL-LEAD-QUESTIONS-2026-12-04.html"
out.write_text(page, encoding="utf-8")
pdf = OUT / "HEALTH-APP-MEDICAL-LEAD-QUESTIONS-2026-12-04.pdf"
subprocess.run([CHROME, "--headless", "--disable-gpu", "--no-pdf-header-footer", f"--print-to-pdf={pdf}", out.as_uri()], check=True, capture_output=True)
(HERE / "_check" / "medical_lead_counts.json").write_text(json.dumps({**count, "total": len(ids)}), encoding="utf-8")
print(count, "total", len(ids), "->", out.name, pdf.name, pdf.stat().st_size)
