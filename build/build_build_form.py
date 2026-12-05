"""Builds HEALTH-APP-BUILD-QUESTIONS-AND-FEATURES-2026-12-05.html.

Joy's direction 5 Dec 2026: build every feature on test data, test it, and only then plan
deployment, legal and real patients. This form holds ONLY what changes the build:
part 1 = questions (each with a default), part 2 = what only Joy can create for testing,
part 3 = the full feature list (144 from 3 Dec + 18 added by the 4 Dec audit) with keep/drop/change.

Edit QUESTIONS / ITEMS / ADDED below and rerun:  python build/build_build_form.py
Feature data: build/_features_144.json (extracted 5 Dec from build_feature_list_pdf.py GROUPS
and the backlog workbook's 'Features by phase' sheet).
"""
import json
import html
from pathlib import Path

ROOT = Path(r"H:/WORK/AZMION/healthcare-app-2026-12-03")
OUT = ROOT / "HEALTH-APP-BUILD-QUESTIONS-AND-FEATURES-2026-12-05.html"
KEY = "health-app-build-form-2026-12-05"
SAVE_NAME = "health-app-build-answers-2026-12-05.json"

# (id, section, question, why it changes the build, default)
QUESTIONS = [
    ("W1", "How we work",
     "Who writes the code?",
     "Decides who builds each part and how reviews work.",
     "Claude writes the backend (Laravel), the website, the doctor console and admin. Joy reviews every module, "
     "runs it, and approves before the next one starts. Alhaz builds the Flutter app against the same API. Rahul reviews design."),
    ("W2", "How we work",
     "In what order are the features built?",
     "'All features' is about 160 items. The order decides what can be tested first.",
     "Module by module, each tested before the next: 1 foundation and roles, 2 sign-up, family and consent, "
     "3 doctors and schedules, 4 booking with danger-sign screen, 5 video and audio calls, 6 prescription with rules, "
     "7 health record vault, 8 payments in sandbox, 9 notifications and reminders, 10 doctor portal, 11 admin and settings, "
     "12 the two AIs (test AI), 13 services (pharmacy, lab, nursing, packages) with sample partners, 14 Bionic perks with a sample shop, "
     "15 public website. A short demo after each module."),
    ("W3", "How we work",
     "Design before code, or design as we go?",
     "Waiting for every screen in Figma first can hold the build for weeks.",
     "Build from the Figma v0.1 design system. Claude designs each missing screen in the same Figma file one module ahead "
     "of the code. Rahul reviews in Figma; his changes are applied in the next pass."),
    ("W4", "How we work",
     "Which platforms, in which order?",
     "iPhone builds need a Mac with Xcode; this PC is Windows.",
     "Website, doctor console and admin first (they run in the browser). Android app next (Flutter, tested on a real phone by USB). "
     "iPhone app last, when a Mac is available; the Flutter code is the same."),
    ("W5", "How we work",
     "Where does the code live?",
     "Needed before the first commit.",
     "A new PRIVATE repository; only the team can open it. Joy says which GitHub account or company organisation owns it."),
    ("W6", "How we work",
     "Where does it run while we build?",
     "Deployment is parked (your word). Something must still run for testing.",
     "Only on this PC: Laravel, PostgreSQL and a LiveKit call server installed locally. Nothing on the internet, no server cost. "
     "Phones on the same Wi-Fi reach it for testing."),

    ("P1", "Product decisions",
     "Family: is a parent a profile inside the son's account, or a linked account of their own?",
     "Changes the database design of accounts and who sees what.",
     "Both kinds: a dependant profile inside an account (children, or an adult who gives permission), and a linked adult account "
     "with chosen sharing. The account holder sees only what the profile allows."),
    ("P2", "Product decisions",
     "Sign-up consent: one tick or separate ticks?",
     "Changes the sign-up screen and the consent log table.",
     "Separate ticks (terms, recording + AI, optional improvement use, optional marketing), each saved with its text version."),
    ("P3", "Product decisions",
     "Can someone join a call by a link without registering?",
     "Guest links need a different call and consent flow.",
     "No link guests. A caregiver is a registered user; an invited person signs up with a phone code first."),
    ("P4", "Product decisions",
     "Patient identity: phone code only, or also NID?",
     "Changes sign-up fields and the verification screens.",
     "Phone code plus the doctor's check in the call. NID number is an optional profile field (no NID check service now)."),
    ("P5", "Product decisions",
     "Children: what age, and what happens at 18?",
     "Changes profile rules, booking rules and a birthday job.",
     "Under 18 is a child: a guardian books and joins, the doctor ticks 'adult present'. At 18 the profile can move to its own account."),
    ("P6", "Product decisions",
     "Danger signs: what shows first?",
     "Changes the booking screen and the AI chat.",
     "Emergency number and nearest hospital first, then a duty doctor. Uses a SAMPLE danger-sign list until a doctor gives the real one."),
    ("P7", "Product decisions",
     "A call drops: what happens?",
     "Changes call states, slot holding and refunds.",
     "Automatic reconnect, then fall to audio, then the doctor calls back. The slot is held for a set time and the fee rule is a setting "
     "(sample values: hold 10 minutes, full refund if the doctor never returns)."),
    ("P8", "Product decisions",
     "Recording: audio only, or audio and video?",
     "Changes storage, the recording service and the playback screen.",
     "Build both. Each person's audio and video saved as separate tracks. Recording mode is a setting per speciality "
     "(default audio). The patient may replay for 7 days, stream only, no download."),
    ("P9", "Product decisions",
     "Patient AI helper: what may it answer on its own?",
     "Changes the AI rules and which switches exist.",
     "Build every capability, each with its own on/off switch. Defaults: general health information and finding a doctor ON; "
     "anything about the patient's own condition goes to a duty doctor; 'is my report normal' OFF. In testing you may turn any switch on."),
    ("P10", "Product decisions",
     "Doctor AI live prompts during the call: build now?",
     "The hardest AI part (live Bangla speech).",
     "Yes, built behind a switch, after the after-call drafts work. Tested with acted calls only."),
    ("P11", "Product decisions",
     "How does a doctor sign a prescription?",
     "Changes the prescription screen and the PDF.",
     "PIN to sign, QR code to check it, BMDC number printed. A signed prescription can be amended or cancelled with a reason and a new version."),
    ("P12", "Product decisions",
     "Payments: who collects the money?",
     "You answered 'both' on 3 Dec. Building both doubles the money module.",
     "Build both models behind a setting: (a) the platform collects and pays doctors, (b) the doctor's own fee is passed through. "
     "Sandbox only. Wallet / credit built too, refunds go to the original method by default."),
    ("P13", "Product decisions",
     "Instant GP: patient chooses the doctor, or first free doctor?",
     "Changes the queue logic.",
     "First free doctor, with the doctor's name and BMDC number shown before the call starts."),
    ("P14", "Product decisions",
     "Messages between patient and doctor outside a call?",
     "Changes chat, notifications and doctor workload.",
     "No open chat. Only a follow-up window after a consultation (report follow-up, days = setting) and the doctor-reviewed chat."),
    ("P15", "Product decisions",
     "Digits on Bangla screens: 0-9 or Bangla digits?",
     "Every Bangla screen and the prescription PDF.",
     "Latin digits (0-9), as in the Figma screens; a setting can switch to Bangla digits later."),
    ("P16", "Product decisions",
     "Doctor console on a phone?",
     "Duty doctors will answer from phones.",
     "The doctor console works in a phone browser for queue, chat and signing. No separate doctor app now."),
    ("P17", "Product decisions",
     "Doctor ratings: build them?",
     "Changes doctor profile, directory sort and moderation.",
     "Build ratings and reviews with moderation, behind a switch that starts OFF; the directory sorts by who is free soonest."),
    ("P18", "Product decisions",
     "Assisted consultations (a health worker or partner clinic with the patient)?",
     "Adds a role and a consult type.",
     "Build it in module 13: a health-worker role that books and joins for a patient, recorded as an assisted consult."),
    ("P19", "Product decisions",
     "Medicine list: what do we use while testing?",
     "No licensed Bangladesh medicine database is in hand.",
     "A SAMPLE list of about 200 common generics and brands with sample BMDC list tags (O, A, B-1, B-2, blocked), "
     "replaceable later by one import."),
    ("P20", "Product decisions",
     "Call technology for the build?",
     "LiveKit and Agora need different code.",
     "LiveKit only, on this PC. Agora only as a quality comparison in the two-phone trial, if at all."),
    ("P21", "Product decisions",
     "Product name inside the app?",
     "Name appears on every screen, the PDF and the store builds.",
     "'BioHealth' as a setting; one change renames it everywhere."),
]

# Things only Joy can create (accounts / keys / devices). (id, item, why, default)
ITEMS = [
    ("K1", "SSLCommerz sandbox (test) store", "Payments module 8. Free test account; no real money.",
     "You sign up for the sandbox and put the test keys in the app's .env yourself. I never type keys."),
    ("K2", "Firebase project for push notifications", "Android push in module 9. Free.",
     "You create it with the company Google account; I give the exact steps when we reach module 9."),
    ("K3", "AI provider for testing", "The two AIs in module 12, with made-up data only.",
     "Decide when we reach module 12. Until then the code uses a fake AI that returns sample answers."),
    ("K4", "An Android phone for testing", "Calls, ringing on a closed phone, push.",
     "Your own phone or a spare one on a USB cable (the emulator needs virtualization turned on in the BIOS)."),
    ("K5", "A Mac with Xcode", "Only for the iPhone build at the end.",
     "Not needed until the Android app is done. Borrow, buy or use a cloud Mac later."),
    ("K6", "SMS sender", "Phone codes and reminders.",
     "Not needed now: in testing the codes are shown in a log screen, no SMS is sent."),
]

# Features the 4 Dec audit added (not in the 3 Dec list of 144).
ADDED = [
    ("App PIN / fingerprint lock", "অ্যাপ খুলতে PIN বা ফিঙ্গারপ্রিন্ট; পরিবারের এক ফোনে গোপনীয়তা।"),
    ("Device list and new-device check", "কোন কোন ফোনে লগইন আছে দেখা; নতুন ফোনে OTP ও PIN দুটোই।"),
    ("Phone number change", "নম্বর বদলালে নিরাপদভাবে অ্যাকাউন্ট নতুন নম্বরে নেওয়া।"),
    ("Patient ID fields", "ঠিকানা ও পরিচয়পত্র নম্বর (ঐচ্ছিক), BMDC নিয়মে রোগী যাচাইয়ের জন্য।"),
    ("Doctor credential expiry", "ডাক্তারের কাগজের মেয়াদ ও BMDC যাচাইয়ের তারিখ; মেয়াদ শেষ হলে সতর্কতা।"),
    ("Clinical incident log", "কোনো ভুল বা ক্ষতির ঘটনা লেখা, তদন্ত ও বন্ধ করার সারি।"),
    ("Prescription amend / cancel", "সই করা প্রেসক্রিপশন কারণসহ সংশোধন বা বাতিল; প্রতিটি সংস্করণ রাখা।"),
    ("Consult type label", "প্রথম পরামর্শ, ফলো-আপ ও BMDC ফলো-আপ আলাদা চিহ্ন।"),
    ("Re-consent on new terms", "শর্ত বদলালে পরের লগইনে আবার সম্মতি নেওয়া।"),
    ("Doctor-drops-mid-call path", "ডাক্তারের কল কেটে গেলে স্লট ধরে রাখা, আবার কল ও টাকার নিয়ম।"),
    ("Critical value alert", "আপলোড করা রিপোর্টে বিপজ্জনক মান থাকলে ডিউটি ডাক্তারকে সতর্কতা।"),
    ("Danger-sign screen in booking", "বুকিংয়ের শুরুতেই বিপদ চিহ্ন যাচাই; জরুরি নম্বর আগে।"),
    ("Doctor in-call checklist", "কলের শুরুতে ডাক্তারের নাম ও ডিগ্রি বলা, রোগীর বয়স ও পরিচয় যাচাই।"),
    ("No-show rule", "রোগী বা ডাক্তার না এলে কী হবে, সেটিংসে ঠিক করা।"),
    ("Nearest hospital list", "উপজেলা অনুযায়ী কাছের হাসপাতালের তালিকা, সেটিংসে রাখা।"),
    ("Emergency access log", "জরুরি প্রয়োজনে রেকর্ড খোলা শুধু কারণ লিখে, প্রতিটি লগে থাকবে।"),
    ("Duty supervisor role", "প্রতি শিফটে একজন দায়িত্বশীল ডাক্তার; রোস্টারসহ।"),
    ("Phone-friendly doctor console", "ডাক্তার ফোনের ব্রাউজার থেকেই সারি, চ্যাট ও সই করতে পারবেন।"),
]

GROUP_TITLES = {
    "patient account": "Patient account", "find and book": "Find and book", "health vault": "Health record vault",
    "call": "The call", "doctor AI co-pilot": "Doctor's AI assistant", "prescription": "Prescription",
    "patient AI helper": "Patient's AI helper", "services": "Services (pharmacy, lab, care)", "Bionic link": "Bionic / Bor de Guna link",
    "payments": "Payments", "trust and support": "Trust and support", "doctor portal": "Doctor portal", "admin": "Admin",
    "website": "Public website", "security and system": "Security and system",
}

e = html.escape


def build():
    feats = json.loads((ROOT / "build" / "_features_144.json").read_text(encoding="utf-8"))
    assert len(feats) == 144, len(feats)
    feats = feats + [
        {"n": f"A{i}", "group": "added by the audit", "en": en, "bn": bn, "phase": "", "note": ""}
        for i, (en, bn) in enumerate(ADDED, 1)
    ]
    total = len(feats)

    q_html, sec = [], None
    for qid, s, q, why, default in QUESTIONS:
        if s != sec:
            q_html.append(f'<h3>{e(s)}</h3>')
            sec = s
        q_html.append(f'''
<div class="q" data-id="{qid}">
  <div class="qh"><span class="qid">{qid}</span><b>{e(q)}</b></div>
  <div class="why">Why it matters: {e(why)}</div>
  <div class="def"><span>Default</span>{e(default)}</div>
  <div class="opts">
    <label><input type="radio" name="{qid}" value="default"> Use the default</label>
    <label><input type="radio" name="{qid}" value="change"> Change it (write below)</label>
    <label><input type="radio" name="{qid}" value="discuss"> Discuss with me first</label>
  </div>
  <textarea name="{qid}_note" placeholder="Your words (optional)"></textarea>
</div>''')

    k_html = []
    for kid, item, why, default in ITEMS:
        k_html.append(f'''
<div class="q" data-id="{kid}">
  <div class="qh"><span class="qid">{kid}</span><b>{e(item)}</b></div>
  <div class="why">Needed for: {e(why)}</div>
  <div class="def"><span>Plan</span>{e(default)}</div>
  <div class="opts">
    <label><input type="radio" name="{kid}" value="ok"> OK</label>
    <label><input type="radio" name="{kid}" value="done"> Already done</label>
    <label><input type="radio" name="{kid}" value="change"> Different plan (write below)</label>
  </div>
  <textarea name="{kid}_note" placeholder="Your words (optional)"></textarea>
</div>''')

    f_html, grp = [], None
    for f in feats:
        g = f["group"]
        if g != grp:
            title = GROUP_TITLES.get(g, "Added by the 4 Dec audit (not in the 3 Dec list)")
            count = sum(1 for x in feats if x["group"] == g)
            f_html.append(f'<tr class="g"><td colspan="4">{e(title)} <span>({count})</span></td></tr>')
            grp = g
        fid = f"F{f['n']}"
        note = e(f["note"]) if f["note"] else ""
        f_html.append(f'''<tr data-id="{fid}">
  <td class="n">{e(str(f["n"]))}</td>
  <td><b>{e(f["en"])}</b><div class="bn">{e(f["bn"])}</div>{f'<div class="fn">Earlier plan: {note}</div>' if note else ''}</td>
  <td class="ch">
    <label><input type="radio" name="{fid}" value="keep"> Keep</label>
    <label><input type="radio" name="{fid}" value="drop"> Drop</label>
    <label><input type="radio" name="{fid}" value="change"> Change</label>
  </td>
  <td><input type="text" name="{fid}_note" placeholder="note"></td>
</tr>''')

    page = TEMPLATE.format(
        KEY=KEY, SAVE=SAVE_NAME, NQ=len(QUESTIONS), NK=len(ITEMS), NF=total, NA=len(ADDED),
        QUESTIONS="\n".join(q_html), ITEMS="\n".join(k_html), FEATURES="\n".join(f_html),
    )
    OUT.write_text(page, encoding="utf-8")
    print(OUT, len(QUESTIONS), len(ITEMS), total)


TEMPLATE = """<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Health app: build questions and full feature list, 5 Dec 2026</title>
<style>
:root{{--teal:#0E7C74;--violet:#5B47D6;--gold:#9A6B00;--red:#C62828;--ink:#1b2430;--muted:#5b6675;--line:#e2e6ea;--bg:#f6f8f9}}
*{{box-sizing:border-box}} body{{margin:0;font:15px/1.5 Inter,"Segoe UI",system-ui,sans-serif;color:var(--ink);background:var(--bg)}}
header{{background:var(--teal);color:#fff;padding:24px 28px}} header h1{{margin:0 0 6px;font-size:23px}} header p{{margin:2px 0;opacity:.92}}
.bar{{position:sticky;top:0;z-index:5;background:#fff;border-bottom:1px solid var(--line);padding:10px 28px;display:flex;gap:10px;align-items:center;flex-wrap:wrap}}
.bar button{{background:var(--teal);color:#fff;border:0;border-radius:8px;padding:8px 14px;font-weight:600;cursor:pointer}}
.bar button.alt{{background:#eef0f3;color:var(--ink)}} .bar .count{{color:var(--muted);font-size:13px;margin-left:auto}}
main{{max-width:1100px;margin:0 auto;padding:20px}}
section{{background:#fff;border:1px solid var(--line);border-radius:12px;padding:18px 22px;margin-bottom:18px}}
section h2{{margin:0 0 4px;font-size:20px}} section .lead{{color:var(--muted);margin:0 0 10px}}
h3{{margin:18px 0 6px;font-size:16px;color:var(--teal)}}
.q{{border:1px solid var(--line);border-radius:10px;padding:12px 14px;margin:10px 0}}
.q.answered{{border-color:#9fd4cd;background:#fbfefd}}
.qh b{{font-size:15.5px}} .qid{{display:inline-block;min-width:34px;font-weight:700;color:var(--violet);margin-right:6px}}
.why{{color:var(--muted);font-size:13.5px;margin:4px 0}}
.def{{background:#f1effc;border-radius:8px;padding:8px 10px;margin:6px 0;font-size:14px}}
.def span{{display:inline-block;font-weight:700;color:var(--violet);margin-right:8px}}
.opts{{display:flex;gap:16px;flex-wrap:wrap;margin:6px 0}} .opts label{{cursor:pointer}}
textarea{{width:100%;min-height:40px;border:1px solid var(--line);border-radius:8px;padding:6px 8px;font:inherit}}
table{{width:100%;border-collapse:collapse}} td{{border-bottom:1px solid var(--line);padding:7px 6px;vertical-align:top}}
tr.g td{{background:#e6f4f2;color:var(--teal);font-weight:700;padding:8px}} tr.g span{{font-weight:400;color:var(--muted)}}
td.n{{width:42px;color:var(--muted);font-weight:600}} .bn{{font-family:"Hind Siliguri","Nirmala UI",sans-serif;color:#33404f}}
.fn{{font-size:12.5px;color:var(--gold)}} td.ch{{white-space:nowrap;font-size:13.5px}} td.ch label{{margin-right:8px;cursor:pointer}}
td input[type=text]{{width:100%;min-width:120px;border:1px solid var(--line);border-radius:6px;padding:4px 6px;font:inherit;font-size:13px}}
tr.drop td{{background:#fdecea}} tr.change td{{background:#fff8e6}}
.note{{font-size:13px;color:var(--muted)}}
@media print{{.bar{{display:none}} textarea,input[type=text]{{border:1px solid #ccc}}}}
</style></head><body>
<header>
<h1>Health app (BioHealth, working name): build questions and the full feature list</h1>
<p>Your direction, 5 Dec 2026: build every feature on test data, test it, and only then plan deployment, legal and real patients.</p>
<p>This page holds only what changes the build: {NQ} questions, {NK} things only you can create, {NF} features ({NA} of them added by the audit).</p>
</header>
<div class="bar">
  <button onclick="saveFile()">Save my answers</button>
  <button class="alt" onclick="keepAll()">Mark every unmarked feature 'Keep'</button>
  <button class="alt" onclick="window.print()">Print</button>
  <span class="count" id="count"></span>
</div>
<main>
<section>
<h2>How to use it</h2>
<p class="lead">Every question already has a default. If you agree, tick "Use the default". Your ticks stay in this browser even if you close it.
When you finish, press "Save my answers": a file <b>{SAVE}</b> goes to your Downloads folder. Then tell me <b>"build answers saved"</b>.</p>
<p class="note">Parked by your word, not in this page: lawyer and accountant questions, medical-lead questions, hosting and the server in Bangladesh,
company name and store accounts, real doctors and patients. Those files stay on disk for later. Clinical lists (danger signs, medicines, critical values)
use SAMPLE data, marked "sample" on every screen.</p>
</section>

<section>
<h2>Part 1. Questions that change the build ({NQ})</h2>
<p class="lead">W = how we work, P = product. One question per box.</p>
{QUESTIONS}
</section>

<section>
<h2>Part 2. Things only you can create, for testing ({NK})</h2>
<p class="lead">All free or test-only. None is needed on day one; each is needed when its module starts.</p>
{ITEMS}
</section>

<section>
<h2>Part 3. The full feature list ({NF})</h2>
<p class="lead">1 to 144 = the 3 December list. A1 to A{NA} = added by the 4 December audit. "Earlier plan" lines are from the phased plan, which your new
direction replaces: now everything is built. Not marked = Keep.</p>
<table>
{FEATURES}
</table>
</section>
</main>
<script>
const KEY = "{KEY}";
let st = {{}};
try {{ st = JSON.parse(localStorage.getItem(KEY) || '{{}}'); }} catch (e) {{}}
function restore() {{
  document.querySelectorAll('input[type=radio]').forEach(r => {{ if (st[r.name] === r.value) r.checked = true; }});
  document.querySelectorAll('textarea, input[type=text]').forEach(t => {{ if (st[t.name]) t.value = st[t.name]; }});
  paint();
}}
function paint() {{
  document.querySelectorAll('.q').forEach(q => q.classList.toggle('answered', !!st[q.dataset.id]));
  document.querySelectorAll('tr[data-id]').forEach(tr => {{
    tr.classList.toggle('drop', st[tr.dataset.id] === 'drop');
    tr.classList.toggle('change', st[tr.dataset.id] === 'change');
  }});
  const qs = [...document.querySelectorAll('.q')], fs = [...document.querySelectorAll('tr[data-id]')];
  const qa = qs.filter(q => st[q.dataset.id]).length;
  const dropN = fs.filter(f => st[f.dataset.id] === 'drop').length, chN = fs.filter(f => st[f.dataset.id] === 'change').length;
  document.getElementById('count').textContent = `Answered ${{qa}} of ${{qs.length}} questions and items · features: ${{dropN}} drop, ${{chN}} change`;
}}
document.addEventListener('input', ev => {{
  const t = ev.target; if (!t.name) return;
  st[t.name] = t.value; localStorage.setItem(KEY, JSON.stringify(st)); paint();
}});
function keepAll() {{
  document.querySelectorAll('tr[data-id]').forEach(tr => {{
    const id = tr.dataset.id; if (!st[id]) {{ st[id] = 'keep'; const r = tr.querySelector('input[value=keep]'); if (r) r.checked = true; }}
  }});
  localStorage.setItem(KEY, JSON.stringify(st)); paint();
}}
function saveFile() {{
  const data = {{ form: KEY, saved_at: new Date().toISOString(), answers: st }};
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], {{ type: 'application/json' }}));
  a.download = "{SAVE}"; a.click();
}}
restore();
</script>
</body></html>
"""

if __name__ == "__main__":
    build()
