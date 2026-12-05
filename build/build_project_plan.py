"""Builds the full project plan for the health app (Joy's ask, 4 Dec 2026):
  HEALTH-APP-PROJECT-PLAN-2026-12-04.pdf   (page 1 Bangla summary for the approver, then 10 English pages)
  HEALTH-APP-PROJECT-BACKLOG-2026-12-04.xlsx (work packages, 144 features by phase, gates, company tracks, risks)
Sources: the 3 Dec plan, ANSWERS-2026-12-03.md, the 4 Dec audit (A0 to A3), the feature list builder.
The 3 Dec plan PDF is not changed. Run: python -P build/build_project_plan.py  then look at build/_check/pplan_*.png
"""
import json, pathlib, re, subprocess

HERE = pathlib.Path(__file__).resolve().parent
ROOT = HERE.parent
CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
OUT_HTML = HERE / "_project_plan.html"
OUT_PDF = ROOT / "HEALTH-APP-PROJECT-PLAN-2026-12-04.pdf"
OUT_XLSX = ROOT / "HEALTH-APP-PROJECT-BACKLOG-2026-12-04.xlsx"

CSS = re.search(r'CSS = """(.*?)"""', (HERE / "build_plan_pdf.py").read_text(encoding="utf-8"), re.S).group(1)
CSS += """
.tile.bad { background: #fdecec; } .tile.bad b { color: #c62828; }
.dense table { font-size: 8.4pt; } .dense td { padding: 2px 6px; line-height: 1.25; }
.verdict { border-left: 4px solid #0f766e; background: #f0f7f6; padding: 5px 10px; border-radius: 0 6px 6px 0; margin: 5px 0 8px; font-size: 10.2pt; }
.gate { background: #fff7e6 !important; } .gate b { color: #b45309 !important; }
.id { color: #0f766e; font-weight: 600; white-space: nowrap; }
.sz { display: inline-block; font-size: 7.8pt; font-weight: 600; border-radius: 4px; padding: 0 5px; background: #eef2f4; color: #52606d; }
ul.tight { margin: 0; padding-left: 15px; } ul.tight li { margin: 2px 0; }
.two { column-count: 2; column-gap: 14px; } .two li { break-inside: avoid; }
.three { column-count: 3; column-gap: 14px; } .three li { break-inside: avoid; }
td.c { text-align: center; font-weight: 600; } td.A { color: #c62828; } td.R { color: #0f766e; }
.wk { flex: 1; border: 1px solid #d5dde3; border-radius: 6px; padding: 5px 8px; font-size: 8.8pt; }
.wk b { color: #0f766e; display: block; }
.compact .box { font-size: 8.6pt; padding: 4px 9px; } .compact .box li { margin: 1px 0; } .compact .wk { font-size: 8.3pt; padding: 4px 7px; } .compact h3 { margin: 2px 0 2px; }
"""

adv = json.loads((HERE / "_check" / "adviser_v2_counts.json").read_text(encoding="utf-8"))
med = json.loads((HERE / "_check" / "medical_lead_counts.json").read_text(encoding="utf-8"))
ADV_TOTAL = adv["L"] + adv["T"]

# ------------------------------------------------------------------ features (names read from the 3 Dec builder)
FEATURES = []
for line in (HERE / "build_feature_list_pdf.py").read_text(encoding="utf-8").split("\n"):
    if line.startswith('    ("'):
        FEATURES.append(line.split('"')[1])
assert len(FEATURES) == 144, len(FEATURES)

PH1 = [1, 2, 3, 4, 5, 6, 7, 10, 11, 12, 13, 18, 22, 30, 31, 32, 33, 47, 53, 54, 55, 58, 59, 68, 71, 96, 97, 99,
       105, 106, 107, 108, 109, 110, 125, 127, 128, 129, 130, 131, 132, 135, 137, 138, 143, 144]
PH3 = [25, 26, 40, 41, 42, 43, 44, 45, 46, 48, 49, 51, 52, 64, 65, 66, 67, 69, 70, 101, 121]
PH4 = [21, 27, 72, 73, 74, 75, 76, 77, 78, 79, 80, 81, 82, 83, 84, 85, 87, 114, 115]
PH2B = [133]
NOTE = {
 3: "Phase 1: one adult and one dependant. Full family in 2a.", 4: "Phase 1: 'acting for' bar only.", 11: "Rating hidden until the lawyer answers F1b.",
 12: "Phase 1: by speciality only.", 22: "Phase 1: upload into a consultation. Vault in 2a.", 47: "Without AI drafts until Phase 3.",
 54: "Phase 1: sample rule set, marked sample.", 58: "PIN to sign and QR check; method waits adviser B5.", 68: "Phase 1: danger-sign screen in booking (not AI).",
 99: "Phase 1: today's appointments list.", 105: "Phase 1: minimal.", 106: "Role model from day one; full matrix in 2a.",
 108: "Phase 1: only the settings its screens read.", 109: "Versioned from day one.", 127: "Placeholder texts; final texts from the lawyer before real patients.",
 130: "Doctors and admin from the start.", 135: "Restore tested on each environment.", 138: "Data shape only; exchange later.",
 14: "Built and tested in 2a; live in the pilot.", 37: "Default: the caregiver is a registered user (decision 4).", 50: "Built as a switch.",
 56: "Needs a licensed medicine list (company track C9).", 66: "Switch stays OFF until adviser C1 and medical lead M20.", 86: "Test mode in 2a; live at the real-patient gate.",
 89: "Waits adviser G4.", 91: "One model is built; the lawyer picks.", 92: "Built as a switch, OFF until adviser F1b.", 133: "Move to the server in Bangladesh: the real-patient gate.",
 19: "Recording and playback in 2a; AI summary in Phase 3.", 46: "Manual advice field exists from Phase 1.",
}


def phase_of(n):
    if n in PH1: return "1"
    if n in PH3: return "3"
    if n in PH4: return "4"
    if n in PH2B: return "2b"
    return "2a"


COUNT = {p: sum(1 for n in range(1, 145) if phase_of(n) == p) for p in ("1", "2a", "2b", "3", "4")}
assert sum(COUNT.values()) == 144

# ------------------------------------------------------------------ work packages: (id, phase, title, owner, depends, done means, size)
WP = [
 ("P1-01", "1", "Foundations and private test host", "Tech lead", "", "Laravel 13, Inertia 3 and PostgreSQL project; tests run on every push; the test host is invite only, hidden from search, with a 'sample data' banner on every screen.", "S"),
 ("P1-02", "1", "Data model, version 1", "Tech lead", "P1-01", "Tables for identity, profiles, consent, doctors, slots, appointments, consultations, prescriptions, rule data, settings and audit; every migration runs up and down on a copy.", "M"),
 ("P1-03", "1", "Sign-in, roles, limits", "Tech lead", "P1-02", "Phone-code sign-in (sample sender); the Phase 1 roles enforced on the server; two-step login for doctors and admin; request limits on sign-in.", "M"),
 ("P1-04", "1", "Sign-up, consent, profiles", "Backend, design", "P1-03", "Separate consent ticks, each logged with its text version; one adult and one dependant; the 'acting for' bar; Bangla and English.", "M"),
 ("P1-05", "1", "Doctor onboarding and schedule", "Backend", "P1-03", "A doctor registers and uploads documents; the officer approves and records the BMDC check date; a weekly schedule produces bookable slots.", "M"),
 ("P1-06", "1", "Find, book, danger-sign screen", "Backend, design", "P1-04, P1-05", "Directory, doctor profile, slot booking, intake form, danger-sign screen before confirmation, emergency page reachable from every screen, consultation consent.", "L"),
 ("P1-07", "1", "The call in the browser", "Tech lead", "P1-06", "Own call server on the test host; waiting room with device check; video, audio, automatic fall to audio, reconnect; doctor banner; the doctor's identity checklist; planned and real call mode both stored.", "L"),
 ("P1-08", "1", "After-call workspace and e-prescription", "Tech lead", "P1-07, P1-09", "Diagnosis required; builder on the sample rule set (allowed, needs video, blocked); PIN to sign; PDF with correct Bangla letters; QR page shows the prescription status.", "L"),
 ("P1-09", "1", "Rule data and minimal admin", "Backend", "P1-02", "Sample medicine list and rule set with versions; danger signs, helplines, specialities; only the settings Phase 1 reads, each with change history; consent log and audit log viewers.", "M"),
 ("P1-10", "1", "Phase 1 screens in Figma", "Design lead", "Review of v0.1", "Version 0.2 after review: public, patient, doctor and admin screens of the slice, phone-first web at 360 px wide.", "M"),
 ("P1-11", "1", "Test and management walkthrough", "QA, tech lead", "All above", "The 6 journeys pass on a phone browser and a laptop; defects fixed or listed; the approver has used every screen.", "M"),
 ("P1-T1", "1", "Two-phone trial (runs beside the build)", "Flutter", "P1-07 server", "A closed app rings 20 times each on a Xiaomi or Realme phone and an iPhone; a weak-network call; LiveKit and Agora compared for quality.", "M"),

 ("P2a-01", "2a", "Versioned API and the Flutter app shell", "Tech lead, Flutter", "Gate 1", "A published API description; Flutter code generated from it; sign-in, profiles and booking work in the app.", "L"),
 ("P2a-02", "2a", "Incoming call on a closed phone", "Flutter", "P1-T1", "iPhone call screen and Android full-screen call; SMS, then an ordinary phone call, as fallback.", "L"),
 ("P2a-03", "2a", "Payments in test mode", "Backend", "Adviser G1, G4", "Gateway sandbox; automatic refund; receipts; reconciliation; every amount in whole paisa; a repeated payment message never pays twice.", "L"),
 ("P2a-04", "2a", "Instant doctor queue and the reliability rules", "Backend", "Decision N3", "Duty roster, honest hours and waiting time, doctor-late and no-show rules, dropped-call rules, all as settings.", "L"),
 ("P2a-05", "2a", "Health record vault and the paused consultation", "Backend, Flutter", "", "Upload at any time, dated timeline, share controls, free report follow-up inside the window.", "L"),
 ("P2a-06", "2a", "Full roles, family accounts, data rights", "Tech lead", "Decision N1", "Role and data matrix (14 roles); profile PIN; device list; logged emergency access; download, delete and withdraw-consent requests.", "L"),
 ("P2a-07", "2a", "Recording and keeping periods", "Tech lead", "Decision N2", "Per-track recording into own storage; mode per speciality; one keeping-period table; automatic deletion that reaches backups; legal hold; request desk.", "L"),
 ("P2a-08", "2a", "Incidents, corrections, quality review", "Backend", "Medical lead M17", "Incident form and queue; amend or cancel a signed prescription; QR shows the current status; spot-check sampling; complaint desk.", "M"),
 ("P2a-09", "2a", "Notifications and reminders", "Backend, Flutter", "", "Push, SMS and templates with no health content in any message; booking and medicine reminders that follow the latest signed prescription.", "M"),
 ("P2a-10", "2a", "Medicine data and the full rule check", "Tech lead, medical lead", "Company track C9", "Licensed medicine list (brand, generic, group, list); interaction and allergy check; rule check on the real call mode; two people to publish a rule change.", "L"),
 ("P2a-11", "2a", "Full admin", "Backend", "", "All settings, coverage areas, doctor payouts, reports and export, website content, fraud controls.", "L"),
 ("P2a-12", "2a", "Operations readiness", "Tech lead", "", "Monitoring; backups with a tested restore; load test; independent security test; internal test builds in both stores.", "M"),

 ("P2b-01", "2b", "Move to the server in Bangladesh", "Tech lead", "Company track C6", "Database, files and call server inside Bangladesh; the move done as a settings change and rehearsed once; restore tested there.", "M"),
 ("P2b-02", "2b", "Go-live switches", "Tech lead", "Gate 3", "Live payments; final legal texts; real consent texts; sample-data mode off; store builds with the recording sign on.", "S"),
 ("P2b-03", "2b", "Doctors and duty desk ready", "Medical lead", "Company track C10", "Pilot doctors verified and trained; a duty supervisor on each shift; support desk staffed.", "M"),
 ("P2b-04", "2b", "The Barguna pilot", "Medical lead, tech lead", "P2b-01 to 03", "Real consultations with the company's doctors; weekly review of the counted numbers and of every incident.", "L"),
 ("P2b-05", "2b", "Pilot review", "Approver", "P2b-04", "Claims H3 and H4 measured against their pass marks; a decision to widen, hold or change.", "S"),

 ("P3-01", "3", "GPU server inside Bangladesh", "Company, tech lead", "Budget line", "Server bought and placed in a local data centre; reachable only from our own network.", "L"),
 ("P3-02", "3", "Bangla speech test set and blind test", "Medical lead, tech lead", "Decision N11", "30 to 50 consented clips with Barguna speech; three open models scored on word errors and medicine names; the medical lead sets pass or fail.", "L"),
 ("P3-03", "3", "AI service (separate from the main app)", "Tech lead", "P3-01", "A small Python service that joins a call silently, hears each speaker on a separate track, and can swap its models.", "L"),
 ("P3-04", "3", "After-call drafts", "Tech lead", "P3-02 pass", "Draft note and draft prescription; each line linked to its source sentence; what could not be read is shown; nothing leaves unsigned.", "L"),
 ("P3-05", "3", "Pre-visit brief and reading of papers", "Tech lead", "P3-03", "A brief from the history and uploads; a photographed paper becomes dated entries only after a person confirms them.", "L"),
 ("P3-06", "3", "Patient helper and doctor-reviewed chat", "Tech lead, medical lead", "Adviser C1, medical lead M20, M23", "A fixed list of what the helper answers alone; danger signs first; everything else to a duty doctor; report button.", "L"),
 ("P3-07", "3", "AI quality loop", "Medical lead", "P3-04", "Spot checks each month; error rate and edit rate per doctor; a switch to turn the AI off for one doctor or for all.", "M"),

 ("P4-01", "4", "Benefits for shop customers", "Backend", "Adviser F answers", "The customer brings a one-time code; the shop never learns who uses the health app; benefit levels as settings.", "M"),
 ("P4-02", "4", "Prepaid packages and family plans", "Backend", "Accountant answers", "3, 6 or 12 month prepaid plans, no automatic renewal.", "M"),
 ("P4-03", "4", "Partner pharmacies", "Backend", "Online pharmacy licence", "Order from a signed prescription; the patient stays free to use any pharmacy.", "L"),
 ("P4-04", "4", "Home sample collection and lab reports", "Backend", "Partner contracts", "Booking, collection, report into the record.", "L"),
 ("P4-05", "4", "Partner clinics, direct bKash and Nagad", "Backend", "Contracts", "In-person first visit booked in the app; lower payment charges.", "M"),
]
SIZE = {"S": "small", "M": "medium", "L": "large"}

GATES = [
 ("Gate 1", "End of Phase 1", ["The 6 journeys pass on sample data", "The approver has used every screen", "The call technology is chosen from the trial result", "Phase 1 decisions answered or their defaults accepted"], "Approver"),
 ("Gate 2", "End of Phase 2a", ["Apps pass on the test phones (3 GB Android, Xiaomi or Realme, iPhone)", "Payment sandbox, refund and reconciliation pass", "Restore tested; load test passed", "Independent security test: no open high finding"], "Tech lead"),
 ("Gate 3", "Before the first real patient", ["Server inside Bangladesh in use", f"The {adv['NOW']} 'before real patients' adviser answers are in", f"Medical lead's {med['DESIGN'] + med['NOW']} answers signed; rule set version 1 published", "Operating company, name, licences and store accounts settled", "Clinical governance note: deputy, duty supervisor, incident review", "Doctors' contracts cover recording and AI"], "Approver"),
 ("Gate 4", "Before the AI touches a real call", ["GPU server inside Bangladesh running", "Bangla blind test passed at the medical lead's mark", f"Adviser A4, C1, C4 and medical lead M20 to M23 answered", "AI off-switch tested"], "Approver, medical lead"),
 ("Gate 5", "Before each later service", ["The licence and adviser answers for that service", "Partner contract signed"], "Approver"),
]

TRACKS = [
 ("C1", "Name the lawyer and the accountant; send adviser sheet version 2", "Approver", "Gate 3", f"{ADV_TOTAL} questions; {adv['NOW']} needed before real patients"),
 ("C2", "Send the medical-lead sheet; agree the hours and a deputy", "Approver, medical lead", "Phase 1 screens, Gate 3", f"{med['total']} questions; {med['DESIGN']} shape Phase 1 screens"),
 ("C3", "Operating company (separate legal unit)", "Approver", "Gate 3, store accounts", "Decided in answer A1; the unit is not yet named"),
 ("C4", "App name: 3 candidates, then a trademark search", "Approver and team", "Store accounts", "The working name is generic and crowded"),
 ("C5", "D-U-N-S number, Google and Apple organisation accounts", "Admin, tech lead", "Gate 2 (test builds)", "Takes weeks; starts when C3 is done"),
 ("C6", "Server inside Bangladesh (data centre, storage)", "Approver, tech lead", "Gate 3", "We run and back up the database ourselves"),
 ("C7", "Payment gateway merchant account", "Finance", "Gate 3", "Sandbox needs no contract; ask about payout to doctors in writing"),
 ("C8", "SMS sender with a brand name; a phone line for call fallback", "Admin", "Gate 2", ""),
 ("C9", "Licensed medicine list", "Medical lead, approver", "P2a-10", "Phase 1 uses a small sample list"),
 ("C10", "Doctors: contracts with the recording and AI clause; duty supervisor per shift", "Approver, medical lead", "Gate 3", "System question N7 and N8"),
 ("C11", "GPU server for the AI", "Approver", "Gate 4", "Its own budget line and lead time"),
 ("C12", "Budget bands for building and for monthly running", "Approver", "Now", "Cost lines on this page; amounts are yours"),
]

COST_ONCE = ["Operating company set-up and licences", "Name search and trademark", "Store accounts (Google once, Apple each year)", "Independent security test before real patients", "Legal and tax advice", "GPU server for the AI (Phase 3)", "Test phones (one low-cost Android, one iPhone)"]
COST_MONTH = ["Team (design, apps, backend, testing)", "Medical lead, deputy and duty doctors' shifts", "Server and storage in Bangladesh (storage grows with recordings)", "Data centre space for the GPU server", "Text messages and phone-call fallback", "Payment charge on each transaction", "Support desk", "Backup storage and monitoring"]

RISKS = [
 ("r", "The technical lead also runs the ERP, so Phase 1 slips.", "High", "Thin slice; cut order agreed now (page 3); backend support named by week 2; weekly demo shows the truth early.", "Tech lead"),
 ("r", "Designer and Flutter developer are not full time on this.", "High", "Figma v0.1 exists as a base; trial sized to a few days; Phase 2a dates set only when their hours are known.", "Tech lead"),
 ("r", "The medical lead is part time and owns 13 jobs.", "High", "The 23-question sheet now; safe defaults in the design; a deputy named before Gate 3.", "Approver"),
 ("r", "A real patient's data enters the test system.", "Medium", "Invite only, hidden from search, banner on every screen, sign-up closed to the public.", "Tech lead"),
 ("a", "Legal answers arrive late.", "High", "They hold Gate 3, not the build. Every legal unknown is a setting or a switch.", "Approver"),
 ("a", "A closed phone does not ring.", "Medium", "Two-phone trial in December; SMS and phone-call fallback are in the design.", "Flutter"),
 ("a", "Bangla speech test fails the pass mark.", "Medium", "The product stands without AI; drafts stay off; re-test when better models arrive.", "Medical lead"),
 ("a", "GPU server: capital cost and lead time.", "Medium", "Own budget line; ordered before the pilot review, not after.", "Approver"),
 ("a", "Store review refuses the app.", "Medium", "Recording sign and in-app consent built as switches, on for store builds; accounts started early.", "Tech lead"),
 ("a", "Scope grows: 144 features and new ideas.", "High", "Change rule on page 8: a new item enters the backlog, never the running phase.", "Approver"),
 ("a", "No licensed medicine list.", "Medium", "Sample list in Phase 1; the medical lead's own short list for the pilot; no interaction-check claim until data exists.", "Medical lead"),
 ("a", "Self-run database in Bangladesh fails.", "Low", "Daily backups, restore tested on each environment, monitoring, a written recovery drill.", "Tech lead"),
 ("a", "Doctor does not come during the pilot.", "Medium", "Roster, doctor-late timer, another doctor tried, automatic refund; on-time rate reviewed weekly.", "Medical lead"),
 ("g", "Recording storage grows fast.", "Low", "Per-track recording; video quality and keeping period as settings.", "Tech lead"),
]


def dot(c):
    return f'<span class="dot {c}"></span>'


def tile(big, small, color=""):
    return f'<div class="tile {color}"><b>{big}</b><span>{small}</span></div>'


def ul(items, cls="tight"):
    return f'<ul class="{cls}">' + "".join(f"<li>{i}</li>" for i in items) + "</ul>"


def table(head, rows, widths, cls=None):
    cols = "<colgroup>" + "".join(f'<col style="width:{w}%">' for w in widths) + "</colgroup>"
    th = "".join(f"<th>{h}</th>" for h in head)
    body = ""
    for r in rows:
        body += "<tr>" + "".join(f'<td class="{cls[i] if cls else ""}">{c}</td>' if not isinstance(c, tuple) else f'<td class="{c[1]}">{c[0]}</td>' for i, c in enumerate(r)) + "</tr>"
    return f"<table>{cols}<tr>{th}</tr>{body}</table>"


def wp_rows(phase):
    return [[f'<span class="id">{i}</span>', f"<b>{t}</b>", o, d, dm, f'<span class="sz">{SIZE[s]}</span>'] for i, p, t, o, d, dm, s in WP if p == phase]


N_PAGES = 11
pg = lambda n: f'<span class="pg">Health app project plan · 4 December 2026 · page {n} of {N_PAGES}</span>'
n_wp = {p: sum(1 for w in WP if w[1] == p) for p in ("1", "2a", "2b", "3", "4")}

# ------------------------------------------------------------------ page 1: Bangla summary
p0 = f"""
<div class="page bn">
<h1>হেলথ অ্যাপ (কাজের নাম: BioHealth): প্রকল্প পরিকল্পনা এক পাতায়</h1>
<div class="sub">তারিখ 4 ডিসেম্বর 2026। অনুমোদন করবেন: Dr. Chowdhury Md Moin। কারিগরি দায়িত্ব: Joy। এখনো কোনো কোড লেখা হয়নি। 3 ডিসেম্বরের পরিকল্পনা ও 4 ডিসেম্বরের অডিট মিলিয়ে এটি তৈরি। বিস্তারিত পরের 10 পাতায় ইংরেজিতে।</div>
<div class="tiles">
{tile("5", "ধাপ, প্রতিটির শেষে একটি গেট (যাচাই)")}
{tile(f"{COUNT['1']} / 144", "ফিচার ধাপ 1 এ, প্রতিটি সবচেয়ে ছোট আকারে")}
{tile("ডিসেম্বর", "ধাপ 1: ওয়েবসাইট, নমুনা ডেটা, শুধু আমন্ত্রিতদের জন্য", "warn")}
{tile(f"{ADV_TOTAL} + {med['total']}", "প্রশ্ন: আইনজীবী ও হিসাবরক্ষক, এবং মেডিক্যাল লিড")}
{tile(str(len(WP)), "কাজের প্যাকেজ, প্রতিটির দায়িত্বশীল ও শেষ হওয়ার মাপকাঠি আছে")}
</div>
<div class="cols">
<div class="box"><h2>কাজের ক্রম</h2><ol>
<li><b>ধাপ 1 (ডিসেম্বর):</b> ওয়েবসাইটে একটি সম্পূর্ণ পথ, নমুনা ডেটা দিয়ে। সাইন-আপ ও সম্মতি, ডাক্তার খোঁজা ও বুকিং, বিপদ-চিহ্ন যাচাই, ব্রাউজারে কল, প্রেসক্রিপশন।</li>
<li><b>ধাপ 2ক:</b> Android ও iPhone অ্যাপ, পরীক্ষামূলক পেমেন্ট, স্বাস্থ্য রেকর্ড, নোটিফিকেশন, পূর্ণ অ্যাডমিন। তখনো নমুনা ডেটা।</li>
<li><b>গেট, আসল রোগীর আগে:</b> বাংলাদেশের ভেতরে সার্ভার, আইনজীবী ও মেডিক্যাল লিডের উত্তর, লাইসেন্স, নিরাপত্তা পরীক্ষা।</li>
<li><b>ধাপ 2খ:</b> বরগুনায় পাইলট, কোম্পানির নিজস্ব ডাক্তার দিয়ে।</li>
<li><b>ধাপ 3:</b> দুটি AI। আলাদা গেট: দেশের ভেতরে GPU সার্ভার এবং বাংলা কথা লেখার পরীক্ষায় পাস।</li>
<li><b>ধাপ 4:</b> ফার্মেসি, ল্যাব, প্যাকেজ, Bionic ও Bor de Guna ক্রেতাদের সুবিধা।</li>
</ol></div>
<div class="box need"><h2>আপনার কাছ থেকে যা দরকার</h2><ol>
<li>এই পরিকল্পনায় অনুমোদন, অথবা যা বদলাতে চান।</li>
<li>ধাপ 1 এর পরিধি: নমুনা ডেটা, শুধু আমন্ত্রিতদের জন্য (পাতা 4)।</li>
<li>আইনজীবী ও হিসাবরক্ষকের নাম, যাতে {ADV_TOTAL} টি প্রশ্নের নতুন প্রশ্নপত্র (সংস্করণ 2) পাঠানো যায়।</li>
<li>মেডিক্যাল লিডের কাছে {med['total']} টি প্রশ্নের প্রশ্নপত্র পাঠানো, এবং তাঁর একজন সহকারী ঠিক করা।</li>
<li>পরিচালনাকারী কোম্পানি ও অ্যাপের নাম। স্টোর অ্যাকাউন্ট খুলতে এগুলো আগে লাগে এবং কয়েক সপ্তাহ সময় নেয়।</li>
<li>বাজেটের সীমা। খরচের খাতগুলো পাতা 10 এ আছে, অঙ্ক বসাবেন আপনি।</li>
</ol></div>
</div>
<div class="cols">
<div class="box good"><h2>যা আগের মতোই থাকছে</h2>{ul([
"আগে ওয়েবসাইট, তারপর Android ও iPhone। আগে নমুনা ডেটায় পুরো পরীক্ষা, তারপর আসল রোগী।",
"ফি, সময়, নিয়ম: সব সংখ্যা অ্যাডমিন প্যানেলের সেটিং। কোডে কোনো সংখ্যা বাঁধা থাকবে না।",
"AI শুধু খসড়া তৈরি করে। সই করেন শুধু ডাক্তার।",
"লাইসেন্স, আইনি কাগজপত্র ও দাম কোম্পানির সিদ্ধান্ত। সফটওয়্যার সেগুলোর জন্য তৈরি থাকবে।",
])}</div>
<div class="box warn"><h2>তিনটি বড় ঝুঁকি</h2>{ul([
"<b>দলের সময়।</b> কারিগরি প্রধান ERP ও দেখেন; ডিজাইনার ও অ্যাপ ডেভেলপার পুরো সময়ের নন। তাই ধাপ 1 ছোট রাখা হয়েছে, এবং সময় কম পড়লে কোনটি আগে বাদ যাবে তা আগেই লেখা আছে।",
"<b>উত্তর দেরিতে আসা।</b> আইনি ও চিকিৎসা-সংক্রান্ত উত্তর দেরি হলে আসল রোগী শুরু পিছাবে, কিন্তু তৈরির কাজ থামবে না।",
"<b>AI এর আলাদা খরচ।</b> দেশের ভেতরে GPU সার্ভার কিনতে হবে। AI ছাড়াও পণ্যটি চলবে।",
])}</div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 2: whole story
p1 = f"""
<div class="page roomy">
<h1>Health app (working name: BioHealth): project plan {pg(2)}</h1>
<div class="sub">For approval by Dr. Chowdhury Md Moin. Built from the 3 December product plan, Joy's 54 answers and the 4 December audit (61 findings). Stage: plan and design; no code written. This plan says who does what, in which order, and what must be true before each next step. It sets no price and takes no legal position. Amounts in BDT.</div>
<div class="tiles">
{tile("5", "phases, each closed by a gate that someone signs")}
{tile(f"{COUNT['1']} of 144", "features in Phase 1, each in its smallest form")}
{tile("Dec", "Phase 1: one full path on the website, sample data, invite only", "warn")}
{tile(str(len(WP)), f"work packages with an owner and a 'done means' ({n_wp['1']} in Phase 1)")}
{tile(str(len(TRACKS)), "company tracks that run beside the build (page 10)")}
{tile("0", "business numbers fixed in code")}
</div>
<div class="verdict"><b>The plan in one line:</b> build one thin path end to end on sample data this month, widen it to the full platform and the phone apps on test data, open to real patients only through a signed gate, and treat the AI as its own project with its own gate and its own cost.</div>
<div class="flow">
<div class="step"><b>Phase 1 · thin slice</b>Website, sample data, invite only. Sign-up and consent, booking with the danger-sign screen, call in the browser, e-prescription. December.</div>
<div class="step"><b>Phase 2a · full platform on test data</b>Android and iPhone apps, payment sandbox, health record, recording, roles, incidents, full admin.</div>
<div class="step gate"><b>Gate 3 · real patients</b>Server in Bangladesh, adviser and medical-lead answers, licences, security test, clinical governance.</div>
<div class="step"><b>Phase 2b · Barguna pilot</b>Real consultations with the company's doctors. Numbers reviewed every week.</div>
<div class="step"><b>Phase 3 · the two AIs</b>Own gate: GPU server in Bangladesh, Bangla blind test passed. Drafts for pilot doctors first.</div>
<div class="step"><b>Phase 4 · services</b>Shop benefits, packages, pharmacy, lab, partner clinics. Each waits for its own licence.</div>
</div>
<div class="cols">
<div class="box need"><h2>Needs your decision</h2><ol>
<li>Approve this plan, or mark what to change.</li>
<li>Phase 1 scope (page 4): invite only, sample data, {n_wp['1']} work packages.</li>
<li>Name the lawyer and the accountant. Adviser sheet version 2 is ready ({ADV_TOTAL} questions).</li>
<li>Send the medical-lead sheet ({med['total']} questions) and agree a deputy.</li>
<li>Name the operating company and three candidate app names: store accounts wait for both.</li>
<li>Budget bands. The cost lines are on page 10; the amounts are yours.</li>
</ol></div>
<div class="box warn"><h2>What can hurt the plan most (page 11)</h2>{ul([
dot("r") + "The technical lead also runs the ERP. Phase 1 is sized for that, and has a written cut order.",
dot("r") + "The designer and the Flutter developer are not full time on this.",
dot("r") + "The medical lead is part time and owns 13 jobs in the product.",
dot("a") + "Legal answers arrive late. They hold the real-patient gate, not the build.",
dot("a") + "The AI needs a GPU server bought and placed inside Bangladesh.",
], "plain")}</div>
<div class="box good"><h2>How to read this plan</h2>{ul([
"<b>Pages 3 to 6:</b> scope, the work packages of each phase, the gates.",
"<b>Page 7:</b> the database and system design the work starts from.",
"<b>Pages 8 and 9:</b> people, weekly rhythm, testing, security, releases.",
"<b>Pages 10 and 11:</b> company tracks, cost lines, risks, what was not verified.",
"<b>The backlog workbook</b> carries every work package and all 144 features with their phase.",
])}</div>
</div>
<div class="legend">{dot("r")}can stop a phase {dot("a")}needs care {dot("g")}under control. Sizes of work packages are small, medium or large, not dates: only December carries dates, because only its scope and people are known.</div>
</div>
"""

# ------------------------------------------------------------------ page 3: scope
CUT = ["Public pages beyond one landing page and the doctor directory", "The dependant profile (keep the adult only)", "The QR check page (keep the signed PDF)", "Two-step login for admin screens on the test host (keep it for doctors)", "English texts on patient screens (keep Bangla)"]
NEVER_CUT = ["The danger-sign screen in booking", "Consent ticks and the consent log", "The audit log", "Diagnosis before medicine, and the blocked list", "The 'sample data' banner and invite-only access"]
p2 = f"""
<div class="page roomy">
<h2>1. Scope: what each phase delivers, and what it does not {pg(3)}</h2>
{table(["Phase", "Delivers", "Not in it", "Features", "Closed by"], [
 ["<b>1. Thin slice</b><br>December 2026", "One full path on the website: sign-up with consent, one adult and one dependant, find and book with intake and the danger-sign screen, call in the browser with audio fallback, after-call workspace, e-prescription on a sample rule set, minimal admin, consent and audit logs.", "Phone apps, payment, AI, health record vault, notifications, real patients, public sign-up.", f"{COUNT['1']}", "Gate 1: the approver has used every screen"],
 ["<b>2a. Full platform on test data</b>", "Android and iPhone apps, ringing on a closed phone, payment sandbox with automatic refund, instant doctor queue, health record, recording into own storage, full roles and family accounts, incidents and corrections, notifications, medicine data, full admin.", "Real patients, real money, AI, partner services.", f"{COUNT['2a']}", "Gate 2: tests, restore, load and security test passed"],
 ["<b>2b. Barguna pilot</b>", "The move to the server in Bangladesh, live payments, final legal texts, verified pilot doctors, duty desk, real consultations, a weekly review.", "AI, partner services, other districts as a campaign.", f"{COUNT['2b']}", "Gate 3 opens it; the pilot review closes it"],
 ["<b>3. The two AIs</b>", "The doctor's assistant (brief, silent listening, draft note and prescription) and the patient's helper with doctor-reviewed chat. Drafts for pilot doctors first.", "Any AI output that reaches a patient without a doctor.", f"{COUNT['3']}", "Gate 4 opens it; claims H1 and H2 judge it"],
 ["<b>4. Connected services</b>", "Benefits for shop customers, prepaid packages, partner pharmacies, home sample collection, partner clinics, direct bKash and Nagad.", "", f"{COUNT['4']}", "Gate 5, once for each service"],
], [15, 41, 21, 7, 16])}
<div class="small" style="margin-bottom:6px">Feature counts are from the 144-feature list of 3 December; each feature is counted in the phase where it first appears. {COUNT['1']} features in Phase 1 does not mean {COUNT['1']} finished features: each appears in its smallest useful form and grows in Phase 2a (the backlog workbook says how).</div>
<div class="cols">
<div class="box warn"><h2>If December runs short: what is cut first</h2><ol>{"".join(f"<li>{c}</li>" for c in CUT)}</ol>
<div class="small">Cutting is done in this order and said aloud at the weekly demo. A cut item moves to the top of Phase 2a.</div></div>
<div class="box good"><h2>Never cut, even from a demo</h2>{ul(NEVER_CUT)}
<div class="small">These are the safety and trust parts. A demo without them shows a different product.</div></div>
<div class="box"><h2>Out of scope for the whole plan</h2>{ul([
"Hospital management, in-patient care, emergency dispatch.",
"The AI giving a diagnosis, naming a medicine or changing a dose to a patient.",
"Selling or sharing health data; ad tracking on any page.",
"Automatic renewal of packages.",
"Any promise that a food product treats an illness.",
])}</div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 4: phase 1
WEEKS = [
 ("Week 1 · 5 to 10 Dec", "Review of Figma v0.1 and start of v0.2. P1-01, P1-02, P1-03. Call server up on the test host. The three question sheets go out. Phase 1 decisions answered or defaults accepted."),
 ("Week 2 · 12 to 17 Dec", "P1-04, P1-05, P1-09. P1-06 started. Figma v0.2 screens final for sign-up and booking. Trial phones ready. (16 Dec is a public holiday.)"),
 ("Week 3 · 19 to 24 Dec", "P1-06 finished. P1-07 and P1-08. Two-phone trial run and written up. Sample doctors, patients and rule set loaded."),
 ("Week 4 · 26 to 31 Dec", "P1-11: the 6 journeys tested on a phone browser and a laptop, fixes, management walkthrough, Gate 1 review. (25 Dec is a public holiday.)"),
]
p3 = f"""
<div class="page dense compact">
<h2>2. Phase 1 in December: {n_wp['1']} work packages, week by week {pg(4)}</h2>
{table(["Id", "Work package", "Owner", "Needs first", "Done means", "Size"], wp_rows("1"), [6, 17, 10, 9, 51, 7])}
<div class="flow" style="margin-top:6px">{"".join(f'<div class="wk"><b>{a}</b>{b}</div>' for a, b in WEEKS)}</div>
<div class="cols">
<div class="box"><h3>The 6 journeys that Phase 1 must pass</h3><ol class="tight" style="margin:0;padding-left:16px">
<li>Sign up, give consent, make a profile, add a dependant.</li>
<li>Find a doctor, book a slot, pass the danger-sign screen.</li>
<li>Join the call, lose video, continue on audio, reconnect.</li>
<li>Doctor writes and signs the prescription; patient opens the PDF.</li>
<li>Doctor registers; the officer approves; slots appear.</li>
<li>Admin changes a setting and a rule; both changes are in the history.</li>
</ol></div>
<div class="box warn"><h3>What December depends on (my assumptions)</h3>{ul([
"The technical lead has protected hours each week. If the ERP takes a week, the cut order on page 3 applies.",
"The design lead reviews v0.1 in week 1; otherwise v0.1 is built as it is.",
"A backend or testing helper is named by week 2.",
"Phase 1 stays private. These dates are a proposal; Joy sets the dates.",
])}</div>
<div class="box need"><h3>Decisions Phase 1 uses (defaults already in the design)</h3>{ul([
"Separate consent ticks, each logged.",
"Family: linked profiles; an adult dependant gives own permission.",
"Identity: phone code plus the doctor's check in the call.",
"Child: under 18; the doctor ticks 'adult present'.",
"All 14 are on page 6 of the audit, with who decides.",
])}</div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 5: phase 2a + 2b
p4 = f"""
<div class="page dense">
<h2>3. Phase 2a (full platform on test data) and Phase 2b (the Barguna pilot) {pg(5)}</h2>
<h3>Phase 2a: {n_wp['2a']} work packages. No real patient, no real money.</h3>
{table(["Id", "Work package", "Owner", "Needs first", "Done means", "Size"], wp_rows("2a"), [6, 19, 11, 11, 46, 7])}
<h3>Phase 2b: {n_wp['2b']} work packages. Opens only through Gate 3.</h3>
{table(["Id", "Work package", "Owner", "Needs first", "Done means", "Size"], wp_rows("2b"), [6, 19, 11, 11, 46, 7])}
<div class="small">Phase 2a has no dates yet: they are set at Gate 1, when the trial result and the hours of the Flutter developer are known. Its order is fixed: the API and the app shell first, the incoming call second (it carries the most technical risk), money third.</div>
</div>
"""

# ------------------------------------------------------------------ page 6: phase 3 + 4 + gates
p5 = f"""
<div class="page dense">
<h2>4. Phase 3 (the two AIs), Phase 4 (services), and the five gates {pg(6)}</h2>
{table(["Id", "Work package", "Owner", "Needs first", "Done means", "Size"], wp_rows("3") + wp_rows("4"), [6, 19, 11, 13, 44, 7])}
<h3>The gates: nothing passes on a date alone</h3>
{table(["Gate", "When", "What must be true", "Who signs"], [[f"<b>{g}</b>", w, " · ".join(c), s] for g, w, c, s in GATES], [7, 15, 66, 12])}
<div class="small">Phase 3 work that needs no patient data (the AI service, the test set, the GPU server order) may start during Phase 2a. Phase 4 services do not wait for the AI.</div>
</div>
"""

# ------------------------------------------------------------------ page 7: database + system
MODULES = [
 ("Identity and access", "users, phone codes, devices and sessions, roles, permissions, two-step login", "1"),
 ("People", "person profiles, guardian links (who acts for whom, with permission), doctors, doctor documents, verification checks", "1"),
 ("Consent", "consent texts with versions; consents (who, which text, when, withdrawn when)", "1"),
 ("Scheduling", "specialities, schedules, slots, appointments, intake answers, danger-sign result", "1"),
 ("Consultation", "consultations (planned mode, real mode, outcome), call sessions, participants; recordings in 2a", "1, 2a"),
 ("Clinical record", "notes, diagnoses, uploaded documents; stored in the shape of the national health-record standard", "1, 2a"),
 ("Prescriptions", "prescriptions (version, status, rule-set version), items, signatures, check codes for the QR", "1"),
 ("Rule data", "medicines (brand, generic, group, list), rule sets with versions, danger signs, helplines, facilities by area", "1"),
 ("Money", "orders, payments, refunds, balance ledger, doctor payouts", "2a"),
 ("Settings and audit", "settings with a change history; audit events; record-access log", "1"),
 ("AI", "jobs, transcripts, drafts with source links, edit tracking", "3"),
]
p6 = f"""
<div class="page dense">
<h2>5. Database first: the data and system design the work starts from {pg(7)}</h2>
<div class="cols">
<div class="box" style="flex:1.5"><h3>Modules and their main tables</h3>
{table(["Module", "Holds", "Phase"], [[f"<b>{a}</b>", b, c] for a, b, c in MODULES], [22, 68, 10])}</div>
<div class="box good"><h3>Rules of the data model</h3>{ul([
"<b>The database guards itself:</b> keys, unique rules and value checks live in the database, not only in the code.",
"<b>Money in whole paisa.</b> The balance is a ledger that is only added to; a repeated payment message can never pay twice.",
"<b>History is never overwritten:</b> prescriptions, rule sets, consent texts and settings keep every version.",
"<b>No guessable numbers</b> in links: a patient cannot reach another record by changing a digit.",
"<b>One time rule:</b> stored in universal time, shown in Dhaka time.",
"<b>Every table with patient data carries a keeping class</b>, so automatic deletion and legal hold work from one table.",
"<b>An index for each real question</b> (a doctor's day, a patient's appointments, free slots), checked on test data sized for 1,000 consultations a day.",
"<b>Every migration can be undone</b> and is rehearsed on a copy first.",
])}</div>
</div>
<div class="cols">
<div class="box"><h3>System shape</h3>{ul([
"One Laravel 13 application in clear modules, on PostgreSQL. Website, doctor console and admin as React pages served by it.",
"A versioned API with a published description; the Flutter code is generated from it.",
"Own call server (LiveKit) behind one small layer of our own, so the provider can change.",
"Slow work (documents, messages, later AI) runs in queues.",
"The AI is a separate small service; the main app works with it switched off.",
])}</div>
<div class="box"><h3>Three environments</h3>{table(["Environment", "Data", "Who gets in"], [
 ["Test host", "Made-up only", "The team and invited reviewers"],
 ["Staging (from Phase 2a)", "Made-up only, production-sized", "The team and testers"],
 ["Production in Bangladesh (Gate 3)", "Real", "Patients, doctors, named staff"],
], [36, 30, 34])}
<div class="small">The move between them is a change of settings: self-run PostgreSQL and storage that speaks the common S3 language.</div></div>
<div class="box warn"><h3>What breaks first as it grows</h3>{ul([
"<b>10 times:</b> reports slow the main database. Answer: a read-only copy.",
"<b>10 times:</b> recordings fill storage. Answer: per-track audio, video as a setting.",
"<b>100 times:</b> one call server. Answer: add call servers; nothing else changes.",
"<b>100 times:</b> live updates. Answer: tune the live-update server past about 1,000 connections.",
])}</div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 8: people
RACI_HEAD = ["Work", "Approver", "Tech lead", "Medical lead", "Design lead", "Flutter", "Backend, QA", "Lawyer, accountant"]
RACI = [
 ("Scope and priority of each phase", "A", "R", "C", "C", "I", "I", ""),
 ("Screens and design system", "I", "A", "C", "R", "C", "I", ""),
 ("Database, backend, website", "", "A R", "", "", "C", "R", ""),
 ("Phone apps", "", "A", "", "C", "R", "C", ""),
 ("Clinical rules, danger signs, medicine lists", "I", "C", "A R", "", "", "", "C"),
 ("Legal and tax answers, licences", "A", "C", "C", "", "", "", "R"),
 ("Prices, fees, budget", "A R", "I", "", "", "", "", "C"),
 ("Hosting, security, backups", "I", "A R", "", "", "", "R", ""),
 ("Testing and release readiness", "", "A", "C", "", "R", "R", ""),
 ("Opening the next phase (gate)", "A", "R", "C", "", "", "", "C"),
]


def raci_cell(v):
    cls = "c " + ("A" if "A" in v else "R" if "R" in v else "")
    return (v, cls)


p7 = f"""
<div class="page roomy">
<h2>6. People, responsibilities and the weekly rhythm {pg(8)}</h2>
<div class="cols">
<div class="box" style="flex:2.6"><h3>Who is responsible for what (proposed; Joy confirms with the team)</h3>
{table(RACI_HEAD, [[r[0]] + [raci_cell(v) for v in r[1:]] for r in RACI], [30, 10, 9, 10, 9, 9, 11, 12])}
<div class="small"><b>R</b> does the work · <b>A</b> answers for it (one per row) · <b>C</b> is asked before · <b>I</b> is told after. Approver: Dr. Chowdhury Md Moin. Technical lead and backend: Joy. Medical lead: Dr. Newton. Design lead: Rahul Ornob. Flutter: Alhaz Mondal Hredhay.</div></div>
<div class="box warn"><h3>Seats still empty</h3>{ul([
"Backend support and testing (needed by week 2 of December).",
"Deputy to the medical lead (before Gate 3).",
"Duty supervisor for each shift (before Gate 3).",
"Doctor-verification officer (Phase 1 uses a team member).",
"Support desk and finance officer (Phase 2b).",
"Lawyer and accountant (now).",
])}</div>
</div>
<div class="cols">
<div class="box"><h3>Weekly rhythm</h3>{ul([
"<b>One demo each week</b> on the test host: what works is shown, not described.",
"<b>One status line per work package</b>, in percent, in the backlog workbook.",
"<b>One decision log:</b> each decision with its date, who made it, and what it changed.",
"<b>One question at a time</b> to the approver, each with the default that is used meanwhile.",
])}</div>
<div class="box good"><h3>Change rule</h3>{ul([
"A new idea enters the backlog, never the running phase.",
"To add something to a running phase, something of the same size leaves it.",
"A change to a clinical rule needs the medical lead; a change to a price or a legal text needs the approver.",
"A gate is opened by the named person, in writing, with the checklist filled.",
])}</div>
<div class="box"><h3>When is a work package done?</h3>{ul([
"Its 'done means' is shown working on the test host.",
"Tests cover its rules; they run on every push and pass.",
"Each role was tried against it: who must not see it, cannot.",
"Its settings have a change history; nothing is fixed in code.",
"Bangla and English texts are both in place.",
"It was tried on a phone at 360 px wide.",
])}</div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 9: quality, security, release
p8 = f"""
<div class="page roomy">
<h2>7. Quality, security and releases {pg(9)}</h2>
{table(["Kind of test", "What it proves", "From"], [
 ["Rule tests", "The prescription rule check, the danger-sign logic, consent, and every money calculation give the right answer for each written case. The medical lead supplies the clinical cases.", "Phase 1"],
 ["Role tests", "Each of the roles is tried against each screen and each record: what a role must not see, it cannot reach, also by changing the address.", "Phase 1"],
 ["Journey tests in a browser", "The 6 journeys of Phase 1 (10 later) run from start to end on a phone-sized and a laptop-sized screen.", "Phase 1"],
 ["Bangla document test", "The prescription PDF shows joined Bangla letters and the digits correctly.", "Phase 1"],
 ["Phone and network tests", "A low-cost Android phone (3 GB memory), a Xiaomi or Realme phone and an iPhone; a slow and a dropping connection.", "Trial, Phase 2a"],
 ["Restore test", "A backup is restored into an empty server and the app runs on it.", "Every environment"],
 ["Load test", "The expected pilot load and 10 times that: calls, bookings, queue.", "Before Gate 2"],
 ["Independent security test", "An outside tester attacks sign-in, records, recordings, payments and admin.", "Before Gate 3"],
], [20, 66, 14])}
<div class="cols">
<div class="box warn"><h3>Where an attacker or an accident would strike, and the answer</h3>{ul([
"<b>Sign-in by phone code:</b> limits per number and per device, a second route for the code, two-step login for doctors and staff.",
"<b>A family's shared phone:</b> a PIN per adult profile, a device list, a fresh check before a recording is played.",
"<b>Reading another person's record:</b> the server checks every record against the role and the link to the patient; every read is logged.",
"<b>Recordings:</b> encrypted, no public links, short-lived access, each play logged.",
"<b>Payments:</b> signed messages from the gateway, each handled once, a ledger that cannot be edited.",
"<b>Admin and emergency access:</b> a separate, logged action with a reason, reviewed each month.",
"<b>Messages:</b> no health content in any SMS or push.",
"<b>Secrets:</b> never in code, logs or chat.",
], "tight two")}</div>
<div class="box"><h3>How a release happens</h3><ol class="tight" style="margin:0;padding-left:16px">
<li>All tests pass on the exact version to be released.</li>
<li>Database changes are rehearsed on a fresh copy.</li>
<li>A backup is taken; the rollback line is written down.</li>
<li>Release; database changes run before background jobs start.</li>
<li>Check: the app answers, no errors in the log, one journey tried.</li>
<li>New features arrive switched off and are switched on separately.</li>
</ol>
<div class="small">This is the release method the company's ERP already uses.</div></div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 10: company tracks + costs
p9 = f"""
<div class="page roomy">
<h2>8. Company tracks beside the build, and the cost lines {pg(10)}</h2>
{table(["Id", "Track", "Owner", "Needed by", "Note"], [[f'<span class="id">{a}</span>', b, c, d, e] for a, b, c, d, e in TRACKS], [5, 39, 16, 15, 25])}
<div class="small" style="margin-bottom:6px">The software waits for none of these to be built. They decide when a gate can open. The longest ones are C3 to C5 (company, name, store accounts) and C6 (server in Bangladesh); starting them in December keeps Phase 2 from waiting.</div>
<div class="cols">
<div class="box"><h3>Cost lines, one time</h3>{ul(COST_ONCE)}</div>
<div class="box"><h3>Cost lines, every month</h3>{ul(COST_MONTH)}</div>
<div class="box need"><h3>How the amounts get filled</h3>{ul([
"This plan carries no amounts: budget bands are the approver's decision (answer A6).",
"Each line gets a quote or an estimate from its owner; the backlog workbook has a column for it.",
"From the first real consultation the dashboard shows what one consultation costs: doctor's share, payment charge, call minutes, messages, later AI.",
"Reference from the 3 December research: payment charge about 2.5% (reported), text messages BDT 0.28 to 0.64 each.",
])}</div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 11: risks
p10 = f"""
<div class="page dense">
<h2>9. Risks, assumptions, and what was not verified {pg(11)}</h2>
{table(["", "Risk", "Chance", "What we do", "Owner"], [[dot(c), r, ch, w, o] for c, r, ch, w, o in RISKS], [3, 28, 7, 51, 11])}
<div class="cols" style="margin-top:6px">
<div class="box"><h3>Assumptions this plan stands on</h3>{ul([
"Phase 1 is private and on sample data.",
"The team is the one named in Joy's answers; hours are not yet fixed.",
"The stack is as decided: Flutter, Laravel, PostgreSQL, React, own call server.",
"Management's consent decision stands; the system builds the in-call sign as a switch.",
"First area Barguna; sign-up open nationwide unless decided otherwise.",
])}</div>
<div class="box warn"><h3>Not verified</h3>{ul([
"No effort was measured: sizes are judgement, and the December weeks are a proposal.",
"Nothing has been tested on a phone or a network; the trial is the first test.",
"Legal points are research leads, not advice.",
"The hours of the designer, the Flutter developer and the medical lead.",
"Lead times of the company tracks (company, D-U-N-S, data centre, GPU server).",
])}</div>
<div class="box need"><h3>Files that go with this plan</h3>{ul([
"<b>HEALTH-APP-PROJECT-BACKLOG-2026-12-04.xlsx</b>: work packages, 144 features by phase, gates, tracks, risks.",
"<b>HEALTH-APP-AUDIT-2026-12-04.pdf</b>: the 61 findings and the 14 decisions.",
"<b>Adviser sheet version 2</b> and the <b>medical-lead sheet</b> (4 December).",
"<b>HEALTH-APP-PLAN-2026-12-03.pdf</b>: the product plan (what and why). This plan is the how and in which order.",
"Figma: BioHealth v0.1.",
])}</div>
</div>
</div>
"""

page = ('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Health app project plan</title>'
        f'<style>{CSS}</style></head><body>{p0}{p1}{p2}{p3}{p4}{p5}{p6}{p7}{p8}{p9}{p10}</body></html>')
assert "\u2014" not in page, "em dash found"
assert "1609" not in page, "phone number found"
OUT_HTML.write_text(page, encoding="utf-8")
subprocess.run([CHROME, "--headless", "--disable-gpu", "--no-pdf-header-footer", f"--print-to-pdf={OUT_PDF}", OUT_HTML.as_uri()], check=True, capture_output=True)

import pypdfium2 as pdfium
d = pdfium.PdfDocument(str(OUT_PDF))
chk = HERE / "_check"
for f in chk.glob("pplan_*.png"):
    f.unlink()
for i in range(len(d)):
    d[i].render(scale=1.25).to_pil().save(chk / f"pplan_{i + 1:02d}.png")
print("pdf pages", len(d), "(expected", N_PAGES, ")", OUT_PDF.stat().st_size, "bytes")

# ------------------------------------------------------------------ backlog workbook
from openpyxl import Workbook
from openpyxl.styles import Alignment, Font, PatternFill
from openpyxl.utils import get_column_letter
from openpyxl.worksheet.datavalidation import DataValidation

wb = Workbook()
HEAD_FILL = PatternFill("solid", fgColor="0F766E")
HEAD_FONT = Font(bold=True, color="FFFFFF")
WRAP = Alignment(wrap_text=True, vertical="top")
PHASE_NAME = {"1": "1 Thin slice", "2a": "2a Platform on test data", "2b": "2b Barguna pilot", "3": "3 The two AIs", "4": "4 Services"}


def sheet(ws, head, rows, widths, status_col=None):
    ws.append(head)
    for r in rows:
        ws.append(r)
    for i, w in enumerate(widths, 1):
        ws.column_dimensions[get_column_letter(i)].width = w
    for c in ws[1]:
        c.fill, c.font, c.alignment = HEAD_FILL, HEAD_FONT, WRAP
    for row in ws.iter_rows(min_row=2):
        for c in row:
            c.alignment = WRAP
    ws.freeze_panes = "A2"
    ws.auto_filter.ref = ws.dimensions
    if status_col:
        dv = DataValidation(type="list", formula1='"Not started,In progress,Blocked,Done"', allow_blank=True)
        ws.add_data_validation(dv)
        dv.add(f"{status_col}2:{status_col}{len(rows) + 1}")


ws = wb.active
ws.title = "Work packages"
sheet(ws, ["Id", "Phase", "Work package", "Owner", "Needs first", "Done means", "Size", "Status", "Percent", "Note"],
      [[i, PHASE_NAME[p], t, o, d, dm, SIZE[s], "Not started", 0, ""] for i, p, t, o, d, dm, s in WP], [9, 22, 36, 20, 22, 80, 9, 13, 9, 30], "H")
ws2 = wb.create_sheet("Features by phase")
sheet(ws2, ["No.", "Feature (3 Dec list)", "First phase", "Note", "Status"],
      [[n, FEATURES[n - 1], PHASE_NAME[phase_of(n)], NOTE.get(n, ""), "Not started"] for n in range(1, 145)], [6, 34, 24, 70, 13], "E")
ws3 = wb.create_sheet("Gates")
gate_rows = []
for g, w, checks, s in GATES:
    for c in checks:
        gate_rows.append([g, w, c, s, "Not started", ""])
sheet(ws3, ["Gate", "When", "What must be true", "Who signs", "Status", "Evidence"], gate_rows, [9, 30, 70, 22, 13, 40], "E")
ws4 = wb.create_sheet("Company tracks")
sheet(ws4, ["Id", "Track", "Owner", "Needed by", "Note", "Status", "Amount or quote (BDT)"], [[a, b, c, dd, e, "Not started", ""] for a, b, c, dd, e in TRACKS], [6, 60, 24, 24, 50, 13, 22], "F")
ws5 = wb.create_sheet("Cost lines")
sheet(ws5, ["Kind", "Cost line", "Owner", "Amount or quote (BDT)", "Note"], [["One time", c, "", "", ""] for c in COST_ONCE] + [["Every month", c, "", "", ""] for c in COST_MONTH], [14, 60, 20, 24, 40])
ws6 = wb.create_sheet("Risks")
sheet(ws6, ["Level", "Risk", "Chance", "What we do", "Owner", "Status"], [[{"r": "Can stop a phase", "a": "Needs care", "g": "Under control"}[c], r, ch, w, o, "Open"] for c, r, ch, w, o in RISKS], [18, 50, 10, 80, 16, 12])
wb.save(OUT_XLSX)
(chk / "project_plan_counts.json").write_text(json.dumps({"features": COUNT, "wp": n_wp, "wp_total": len(WP), "tracks": len(TRACKS), "risks": len(RISKS), "gates": len(GATES)}), encoding="utf-8")
print("features by phase", COUNT, "work packages", n_wp, "total", len(WP), "->", OUT_XLSX.name)
