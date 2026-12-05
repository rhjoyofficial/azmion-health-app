"""Builds HEALTH-APP-AUDIT-2026-12-04.pdf: the full audit of the health app plan and its question sheets,
done before the Figma design phase (Joy's ask, 4 Dec 2026). English, A4 landscape, page 1 = whole story.
Sources: audit-2026-12-04/A0 (own read), A1 (legal + store fact-check), A2 (technical fact-check), A3 (independent audit).
Run: python build/build_audit_pdf.py   then look at build/_check/audit_*.png
"""
import json, pathlib, re, subprocess

HERE = pathlib.Path(__file__).resolve().parent
ROOT = HERE.parent
CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
OUT_HTML = HERE / "_audit.html"
OUT_PDF = ROOT / "HEALTH-APP-AUDIT-2026-12-04.pdf"

CSS = re.search(r'CSS = """(.*?)"""', (HERE / "build_plan_pdf.py").read_text(encoding="utf-8"), re.S).group(1)
CSS += """
.tile.bad { background: #fdecec; } .tile.bad b { color: #c62828; }
.st { display: inline-block; font-size: 7.8pt; font-weight: 600; border-radius: 4px; padding: 0 5px; white-space: nowrap; }
.st.done { background: #e7f6ec; color: #1e7b45; } .st.part { background: #fff4e5; color: #b45309; } .st.open { background: #eef2f4; color: #52606d; } .st.set { background: #f1eeff; color: #4636b8; }
.two { column-count: 2; column-gap: 14px; } .two li { break-inside: avoid; margin: 2.2px 0; }
ul.tight { margin: 0; padding-left: 15px; } ul.tight li { margin: 2px 0; }
.src { color: #7b8794; font-size: 8pt; }
.dense table { font-size: 8.5pt; } .dense td { padding: 2px 6px; line-height: 1.25; }
.verdict { border-left: 4px solid #0f766e; background: #f0f7f6; padding: 5px 10px; border-radius: 0 6px 6px 0; margin: 5px 0 8px; font-size: 10.3pt; }
"""

adv = json.loads((HERE / "_check" / "adviser_v2_counts.json").read_text(encoding="utf-8"))
med = json.loads((HERE / "_check" / "medical_lead_counts.json").read_text(encoding="utf-8"))
ADV_TOTAL = adv["L"] + adv["T"]

D = {"done": "In Figma v0.1", "part": "Partly in v0.1", "open": "Open", "set": "Built as a switch", "today": "Done today"}


def st(k):
    cls = "done" if k == "today" else k
    return f'<span class="st {cls}">{D[k]}</span>'


def dot(c):
    return f'<span class="dot {c}"></span>'


def table(head, rows, widths):
    cols = "<colgroup>" + "".join(f'<col style="width:{w}%">' for w in widths) + "</colgroup>"
    th = "".join(f"<th>{h}</th>" for h in head)
    body = "".join("<tr>" + "".join(f"<td>{c}</td>" for c in r) + "</tr>" for r in rows)
    return f"<table>{cols}<tr>{th}</tr>{body}</table>"


# (severity, finding, what to do, source, status)
MAIN = [
 ("C", "Danger signs are checked only in the Phase 3 AI chat. Booking has no check, so a patient with chest pain can book a slot for next week.", "A danger-sign screen at the start of every booking from Phase 1. Emergency number and nearest hospital first, doctor second.", "A3", "done"),
 ("H", "Phase 1 as written (10 deliverables) is too big for December and the team.", "One thin slice built end to end on sample data. Say whether 'on this month' means public or a private demo.", "A3, A0", "open"),
 ("H", "The Phase 2 pilot starts real patients before the conditions for real patients are met.", "Split Phase 2: 2a apps on test data, 2b pilot. The real-patient gate sits between them. The AI gets its own gate.", "A0", "open"),
 ("H", "The medical lead owns 13 jobs in the plan and was asked nothing. Clinical questions went to the lawyer.", f"Medical-lead sheet ({med['total']} questions) built today. Name a deputy and a duty supervisor per shift.", "A3", "today"),
 ("H", "The AI helper reading the patient's own report is recorded three different ways (agreed, contradicted in text, shown as decided).", "Two switches, both OFF until the lawyer (C1) and the medical lead (M20) answer.", "A3, A0", "set"),
 ("H", "The prescription rule check has no medicine data and would use the planned call mode, not the real one.", "An owner for the medicine list. Store planned and achieved mode. Stamp the rule version. Two people to publish a rule change.", "A3, A0", "part"),
 ("H", "Consent gaps inside the locked model: guests who join by link, dependants, doctors, and no way to withdraw.", "Everyone on a call is registered. Adult dependant's own permission. Doctor clause. A per-patient off state.", "A3, A0", "part"),
 ("H", "Roles are incomplete (6 named, 14 needed). One OTP phone serves a family. No break-glass rule.", "Roles and data matrix. Profile PIN, device list, re-check before a recording is played.", "A3, A0", "part"),
 ("H", "No rule for a call that drops, or for a prescription that is never signed.", "Slot hold, call-back, masked phone fallback and fee rule, all as settings.", "A3", "part"),
 ("H", "'No AI abroad' covered speech and records. The plan kept only speech. The Bangla test (10 acted calls) is too small.", "A model inside Bangladesh for speech, documents and chat. Test on 30 to 50 real clips with Barguna speech.", "A3, A2", "open"),
 ("H", "Retention is written six different ways across the files.", "One table: each kind of data, its period (a setting), legal hold, deletion that reaches backups.", "A0, A3", "open"),
 ("H", "'Video' recording came from one word in an answer. Over 5 years at 1,000 calls a day it needs about 643 TB, against 13 TB for audio.", "Record per track. Recording mode per speciality. Video quality and video keeping time as settings.", "A0, A2", "set"),
 ("H", "A public sign-up on the shared build server could take in real patient data.", "A separate test host, invite only, hidden from search, 'sample data' banner on every screen.", "A0, A3", "part"),
 ("H", "Using patient data to improve the AI is in the business case but not in the consent or on the adviser sheet.", "A separate optional tick, a data-use flag, adviser question C6.", "A0", "part"),
 ("H", "A dangerous value in an uploaded report triggers nothing.", "Critical-value list from the medical lead (M16). Alert to the duty doctor.", "A3", "open"),
 ("H", "No incident path. A signed prescription cannot be corrected or cancelled.", "Incident form and queue. Prescription versions. The QR check shows the current status.", "A3", "part"),
 ("H", "The AI guard catches made-up lines, not omissions. The pass mark and the warning use the same number.", "The brief shows what it read and what it could not. Judge by the spot-check error rate.", "A3", "part"),
 ("H", "BMDC must-haves are missing: doctor states name and qualification, patient identity and age check, consult type.", "Add as features and as the doctor's in-call checklist.", "A3", "part"),
 ("H", "The designer had no roles list, journey map or screen list. 14 open decisions change Phase 1 screens.", "All three supplied by the audit. Figma v0.1 uses the safe default for each decision (page 6).", "A3", "today"),
]
LEGAL = [
 ("H", "New rule missed on 3 December: the drug administration's AI guideline (January 2026). The AI may count as a medical device. Patient data on servers in Bangladesh. Two-step login for clinicians.", "Adviser A4 and C4. Plan a sandbox pilot. Two-step login for doctors from the start.", "A1", "open"),
 ("H", "Both app stores require consent inside the app and a visible sign while a call is recorded.", "Built as switches, ON for store builds. Management's consent decision stands; this is said once.", "A1", "done"),
 ("H", "New law: the Telecommunication (Amendment) Act 2026 brings calling through apps inside the Act.", "Adviser A6, before real patients.", "A1", "open"),
 ("H", "The telehealth guideline is now formally listed (8 April 2026). A three-month licensing window may already have run.", "Adviser A1 reworded to ask about the clock.", "A1", "open"),
 ("H", "No commercial GPU hosting was found inside Bangladesh.", "Buy a GPU server and place it in a local data centre: its own budget line and lead time. The AI stays off until then.", "A2", "open"),
 ("H", "Bangla speech-to-text is unproven on mixed Bangla and English medical speech (best long-form result: 34% word errors).", "Blind test on consented clips. Drafts only, the doctor reviews.", "A2", "open"),
 ("H", "The LiveKit phone kit has no incoming-call screen (iPhone CallKit, Android call service).", "Plan the native work. Test it in the two-phone trial.", "A2", "open"),
 ("H", "Agora cannot keep call media inside Bangladesh.", "Use it only as a quality benchmark in the trial.", "A2", "open"),
]
MEDIUM = [
 "The doctor console is planned for desktop only; duty doctors will be on phones. Make queue, chat and sign work on a phone.",
 "SMS and push pass through foreign services: no health content in any message.",
 "The shop link tells the shop who uses the health app. Let the customer bring a one-time code instead.",
 "The feature list (144) has no phase, owner or dependency. Add a working backlog.",
 "The usual PDF tool breaks Bangla letters. Render the prescription PDF with Chrome and test early.",
 "Registration consent is described two ways. One decision: separate ticks, each logged (in v0.1).",
 "Four adviser questions were timed too late (A4, A5, D5, B6). Fixed in version 2.",
 "'Follow-up' means three things. Three names; only the BMDC one feeds the prescribing rules.",
 "Feature 91 misstates payment model (b). Reword before a lawyer reads it.",
 "Business values still fixed in wording (first chat free, 7 days, 3, 6 or 12 months). Move to a settings list.",
 "The patient profile lacks weight, pregnancy, breastfeeding, kidney and liver flags.",
 "Children and proxies: age limit, adult present, what happens at 18.",
 "Nothing shows the patient that the person on the call is the registered doctor. Banner with name and BMDC number (in v0.1).",
 "Dose reminders must follow the latest signed prescription and stop when it is cancelled.",
 "'No ad tracking' says app, not website. Apply to every page; add a build check.",
 "Offers based on a diagnosis use health data for selling. OFF by default; adviser F5.",
 "The owner chose AI drafts at launch (B2); the plan moved them to Phase 3 without a note.",
 "Residency beyond the database: backups, logs, error tracking, doctors' documents on the build server.",
 "Start on Laravel 13 and Inertia 3. Laravel 12 lost bug fixes on 13 August 2026.",
 "The PHP LiveKit package is community-kept and thin. Use it for tokens and webhooks; pin a version.",
 "iPhone plugins must support Swift Package Manager; the old package index is being frozen.",
 "SSLCommerz documents no saved cards, no repeat billing, no split payout. Prepaid packages; doctor payouts in the back office.",
 "The national health-record format is at trial version 0.5.0. Keep the data shape, map on export.",
 "An Online Pharmacy Licence now exists. Adviser E1 updated.",
 "Two BMDC notices: registration number on every prescription; a doctor answers for publicity others do.",
 "Google Play: organisation account with a D-U-N-S number; an AI chat needs a report button (in v0.1).",
 "A cyber incident must be reported to the national response team without delay. Adviser A5a.",
 "A refund rule (10 days, original channel) may conflict with refunds to an in-app balance. Adviser G4.",
 "Four answers were carried as decisions though unclear (E1, E2, A5, G1); Barguna moved from labs to the whole service.",
]
LOW = [
 "The 54-question form still shows the old stack in J1 and J2.",
 "No rule for a patient who does not show up.",
 "Nearest-hospital list per upazila as a setting.",
 "Bundled or leading questions in both sheets (split in version 2).",
 "Small gaps from market complaints: second OTP route, device check before a call, 'the doctor will call you', 'BMDC number checked on' date.",
]
n_c = sum(1 for r in MAIN + LEGAL if r[0] == "C")
n_h = sum(1 for r in MAIN + LEGAL if r[0] == "H")
n_m, n_l = len(MEDIUM), len(LOW)
TOTAL = n_c + n_h + n_m + n_l


def rows(data, start):
    out = []
    for i, (sev, f, d, src, s) in enumerate(data, start):
        out.append([f'{dot("r" if sev == "C" else "a")}{i}', f, d, f'<span class="src">{src}</span>', st(s)])
    return out


pg = lambda n: f'<span class="pg">Health app audit · 4 December 2026 · page {n} of 7</span>'

p1 = f"""
<div class="page roomy">
<h1>Health app: full audit before the design phase {pg(1)}</h1>
<div class="sub">What was audited: the plan (10 pages), the 54-question form with its answers, the adviser sheet (28 + 8 questions), the feature list (144) and research R1 to R5. Four passes: my own read, a legal and app-store re-check at source, a technical re-check at source, and an independent audit that did not see my findings.</div>
<div class="tiles">
<div class="tile bad"><b>{n_c} + {n_h}</b><span>critical and high findings, of {TOTAL} in total ({n_m} medium, {n_l} low)</span></div>
<div class="tile"><b>75</b><span>legal, store and technical claims re-checked at their source</span></div>
<div class="tile"><b>36 → {ADV_TOTAL}</b><span>questions for the lawyer and accountant ({adv['NEW']} new, {adv['CHANGED']} reworded)</span></div>
<div class="tile"><b>0 → {med['total']}</b><span>questions for the medical lead (the sheet did not exist)</span></div>
<div class="tile warn"><b>80%</b><span>ready for design (my estimate). To build Phase 1: 55%. For real patients: 25%.</span></div>
</div>
<div class="verdict"><b>Verdict:</b> the direction is sound and design can go ahead. The plan is not ready to build as written, and not ready for real patients. Nothing found stops the product; the findings change the order of work, add safety steps, and add questions that must be answered before the first real patient.</div>
<div class="cols">
<div class="box good"><h3>Sound: keep</h3><ul>
<li>The order of the product: the doctor first, the record second, the AI behind the doctor.</li>
<li>AI output is a draft; only the doctor signs. Rules are data, not code.</li>
<li>Own call server inside Bangladesh: confirmed possible with the chosen tools.</li>
<li>The stack is current: Flutter 3.50, PostgreSQL, LiveKit 1.13 (use Laravel 13, not 12).</li>
<li>Counts in the documents are correct: 54 answers, 36 adviser questions, 144 features.</li>
</ul></div>
<div class="box warn"><h3>Must change before building</h3><ul>
<li><b>Danger-sign check in every booking</b> from Phase 1 (the one critical finding).</li>
<li>Phase 1 cut to one thin slice on sample data.</li>
<li>A gate before real patients: server in Bangladesh, lawyer and medical-lead answers, incident path.</li>
<li>Consent covers everyone on the call: guests, dependants, doctors.</li>
<li>The AI is a separate workstream with its own cost (GPU server in Bangladesh) and its own gate.</li>
</ul></div>
<div class="box need"><h3>Needs you</h3><ul>
<li>Send version 2 of the adviser sheet (not the 3 December one).</li>
<li>Send the new sheet to the medical lead; 8 of its answers shape Phase 1 screens.</li>
<li>14 system decisions change screens (page 6). The design uses a safe default for each; I will ask them one at a time.</li>
<li>Review Figma v0.1; it already carries the audit's design fixes.</li>
</ul></div>
</div>
<h3>Recommended order of work</h3>
<div class="flow">
<div class="step"><b>Phase 1 · one thin slice</b>Sign-up with consent, one adult and one dependant, find and book with the danger-sign screen, browser call with audio fallback, prescription on a sample rule set, minimal admin, consent and audit logs. Private link, sample data.</div>
<div class="step"><b>Phase 2a · apps on test data</b>Android and iPhone apps, incoming-call screen, payment in test mode, roles and profile PIN, dropped-call rules, incident path.</div>
<div class="step"><b>Gate: real patients</b>Server in Bangladesh. The {adv['NOW']} 'before real patients' adviser answers. Medical-lead answers. Licences clarified. Then Phase 2b: the Barguna pilot.</div>
<div class="step"><b>Gate: the AI</b>GPU server in Bangladesh. Bangla blind test passed. Adviser A4, C1, C4 and medical lead M20 to M23. Then drafts for pilot doctors.</div>
<div class="step"><b>Later services</b>Pharmacy, lab, packages, perks. They wait for their own adviser answers, not for the AI results.</div>
</div>
<div class="legend">{dot("r")}critical: can harm a patient or stop the service &nbsp; {dot("a")}high: settle before the screens or before real patients &nbsp; {dot("b")}medium: before Phase 2 &nbsp; {dot("g")}low: tidy-up &nbsp;·&nbsp; Sources: A0 own read, A1 legal and store check, A2 technical check, A3 independent audit (files in audit-2026-12-04).</div>
</div>
"""

p2 = f"""
<div class="page dense">
<h2>Critical and high findings: product, clinical safety, privacy {pg(2)}</h2>
{table(["#", "Finding", "What to do", "Source", "Status"], rows(MAIN, 1), [4, 38, 39, 7, 12])}
</div>
"""

p3 = f"""
<div class="page roomy">
<h2>High findings: law, app stores, technology {pg(3)}</h2>
{table(["#", "Finding", "What to do", "Source", "Status"], rows(LEGAL, len(MAIN) + 1), [4, 40, 37, 7, 12])}
<div class="cols">
<div class="box"><h3>Recording storage, 15-minute calls, 1,000 calls a day, 5 years (A2)</h3>
{table(["Recording mode", "Per call", "5-year total"], [["Composite video 720p", "352 MB", "about 643 TB"], ["Composite video 540p", "97 MB", "about 178 TB"], ["Audio only, two tracks", "7 MB", "about 13 TB"]], [50, 22, 28])}
<div class="small">Divide by 10 for 100 calls a day. Composite video also needs one 4-CPU recorder per live call; per-track recording does not.</div></div>
<div class="box"><h3>Confirmed at source, no change needed</h3><ul>
<li>Data protection Act: No. 63 of 2026; fines seem to start about 10 October 2027; duties apply now.</li>
<li>BMDC telemedicine guideline: July 2020 is still the current version.</li>
<li>Paid one-to-one consultations may use bKash or cards; store billing is not required.</li>
<li>Call server, recording to own storage, silent transcriber: all supported by LiveKit.</li>
</ul></div>
</div>
</div>
"""

p4 = f"""
<div class="page roomy">
<h2>Medium and low findings {pg(4)}</h2>
<h3>{dot("b")}Medium ({n_m}): fix before Phase 2</h3>
<ul class="tight two">{"".join(f"<li>{m}</li>" for m in MEDIUM)}</ul>
<h3>{dot("g")}Low ({n_l})</h3>
<ul class="tight two">{"".join(f"<li>{m}</li>" for m in LOW)}</ul>
</div>
"""

NEVER = [
 ("N1", "Family on one phone: is a parent a profile inside the son's account or a linked account? What may the account holder see?"),
 ("N2", "Recordings: audio only, or audio and video? Who may play one?"),
 ("N3", "Dropped call: how long is the slot held, who calls back, what happens to the fee?"),
 ("N4", "Emergency outside duty hours: what the app shows first, and who keeps the hospital list."),
 ("N5", "Patient identity: phone code only, plus the doctor's check, or also NID?"),
 ("N6", "Children: age limit, booking alone, parent access after 18."),
 ("N7", "Duty supervisor: who it is on each shift."),
 ("N8", "Doctors: recording and AI in their contract; use of their edit rate."),
 ("N9", "Assisted consultations with a health worker or partner clinic."),
 ("N10", "Service area: all Bangladesh from day one, or Barguna only?"),
 ("N11", "Bangla test with real Barguna speakers and consented real clips."),
]
p5 = f"""
<div class="page roomy">
<h2>The questionnaires {pg(5)}</h2>
<div class="cols">
<div class="box"><h3>The 54-question form (your answers)</h3><ul>
<li>All 54 are answered and counted correctly.</li>
<li><b>Four answers are unclear and were carried into the plan as decisions:</b> E1 was asked about audio and answered with video; E2 is ticked 'Later' but the text says 'will not'; A5 'must be on this month' (public or private?); G1 'both' (only one payment model should be built).</li>
<li>D3 is ticked 'Agree' while the typed text says the opposite; resolved by a switch that stays OFF.</li>
<li>The form never asked the 11 system questions on the right.</li>
</ul>
<h3>Adviser sheet: version 2 replaces 3 December</h3>
{table(["", "3 Dec", "Now"], [["Lawyer", "28", str(adv['L'])], ["Accountant", "8", str(adv['T'])], ["Before real patients", "26", str(adv['NOW'])], ["Before the stores", "0", str(adv['STORE'])], ["Before a later service", "10", str(adv['LATER'])]], [56, 22, 22])}
<div class="small">{adv['NEW']} new, {adv['CHANGED']} reworded, split or re-timed. New rules covered: the AI guideline, the telecom amendment, the online pharmacy licence, two BMDC notices, liability, doctors' own consent, police and court requests, the medicine list licence.</div>
<h3>Medical-lead sheet: new</h3>
<div class="small">{med['total']} questions: {med['DESIGN']} needed before the screens are final, {med['NOW']} before real patients, {med['AI']} before the AI. Danger signs, children, prescription fields, the medicine lists by call mode, critical lab values, incidents.</div>
</div>
<div class="box need"><h3>System questions the form never asked (I will ask one at a time)</h3>
{table(["#", "Question"], [[a, b] for a, b in NEVER], [9, 91])}
</div>
</div>
</div>
"""

DEC = [
 ("What Phase 1 delivers, and whether it is public", "Private link, sample data, banner on every screen", "You"),
 ("One terms item or separate ticks; is recording covered", "Separate ticks, each logged", "You, lawyer D1a"),
 ("Family model and an adult dependant's privacy", "Linked profiles; the adult's own permission on file", "You (N1)"),
 ("Guests joining a call", "No link guests: the caregiver is a registered user", "You, lawyer D1b"),
 ("Patient identity level", "Phone code plus the doctor's check in the call", "You (N5)"),
 ("Child age, weight rule, adult present", "Under 18; the doctor ticks 'adult present'", "Medical lead M4"),
 ("Danger-sign list and what shows first", "Emergency number and hospital first, doctor second", "Medical lead M1, M2"),
 ("Dropped-call rules", "Reconnect and audio fallback states only", "You (N3)"),
 ("Recording: audio or video; patient playback", "Indicator shown; no playback screen", "You (N2)"),
 ("Report reader says 'normal or not'", "OFF", "Lawyer C1, medical lead M20"),
 ("Signature method and prescription fields", "PIN to sign, QR to verify, BMDC number shown", "Lawyer B5, medical lead M8"),
 ("Video minutes that count as a video consult", "Rule check uses the real call mode", "Medical lead M9"),
 ("Service area", "Open nationwide, Barguna as pilot", "You (N10)"),
 ("Public doctor ratings", "Hidden; doctors listed by who is free soonest", "Lawyer F1b"),
]
p6 = f"""
<div class="page roomy">
<h2>The 14 decisions that change Phase 1 screens, and the default the design uses {pg(6)}</h2>
{table(["#", "Decision", "Default used in Figma v0.1", "Who decides"], [[str(i), a, b, c] for i, (a, b, c) in enumerate(DEC, 1)], [4, 36, 38, 22])}
<div class="small">A default is the safer choice, chosen so that a later answer removes a screen or a tick rather than adding a missing one. None of them is a business decision made for you.</div>
</div>
"""

p7 = f"""
<div class="page roomy">
<h2>What was not verified, and where the files are {pg(7)}</h2>
<div class="cols">
<div class="box warn"><h3>Not verified</h3><ul>
<li>Legal readings are leads, not advice. Bangla statutes and two notices were machine-read; section numbers need the lawyer.</li>
<li>Read from secondary sources only: the digital commerce refund rule, tax on foreign vendors, the startup VAT report.</li>
<li>Estimates, not measurements: storage totals (assume 15-minute calls), GPU capacity per call, the readiness percentages.</li>
<li>Whether the old iPhone package index was actually frozen on 2 December.</li>
<li>No test on a real phone or a real network yet; that is the two-phone trial.</li>
<li>Figma v0.1 has not been tested with a patient or a doctor.</li>
<li>The 3 December plan PDF and feature list were audited, not changed.</li>
</ul></div>
<div class="box"><h3>Files (folder healthcare-app-2026-12-03)</h3><ul>
<li><b>HEALTH-APP-AUDIT-2026-12-04.pdf</b>: this report.</li>
<li><b>HEALTH-APP-ADVISER-QUESTIONS-v2-2026-12-04.html / .pdf</b>: for the lawyer and the accountant.</li>
<li><b>HEALTH-APP-MEDICAL-LEAD-QUESTIONS-2026-12-04.html / .pdf</b>: for the medical lead.</li>
<li>audit-2026-12-04: the four working reports with every source and date.</li>
<li>Figma: BioHealth v0.1, pages 00 to 03.</li>
</ul>
<h3>What changes in the 3 December plan (on your word)</h3><ul>
<li>Phase table and gates as above; the AI line reads 'speech, documents and chat'.</li>
<li>One retention table; one consent wording used in all documents.</li>
<li>The report reader marked 'pending', not 'decided'.</li>
</ul></div>
</div>
</div>
"""

page = ('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Health app audit</title>'
        f'<style>{CSS}</style></head><body>{p1}{p2}{p3}{p4}{p5}{p6}{p7}</body></html>')
assert "\u2014" not in page, "em dash found"
OUT_HTML.write_text(page, encoding="utf-8")
subprocess.run([CHROME, "--headless", "--disable-gpu", "--no-pdf-header-footer", f"--print-to-pdf={OUT_PDF}", OUT_HTML.as_uri()], check=True, capture_output=True)

import pypdfium2 as pdfium
d = pdfium.PdfDocument(str(OUT_PDF))
chk = HERE / "_check"
for f in chk.glob("audit_*.png"):
    f.unlink()
for i in range(len(d)):
    d[i].render(scale=1.25).to_pil().save(chk / f"audit_{i + 1:02d}.png")
print("pages", len(d), "(expected 7)", "findings", n_c, n_h, n_m, n_l, "total", TOTAL, OUT_PDF.stat().st_size, "bytes")
