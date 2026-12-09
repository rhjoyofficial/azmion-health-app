"""Builds STATUS-AND-NEXT-2026-12-09.html: what is done, what Joy needs to know,
what comes next, and a fillable form for his answers (Save my answers -> JSON).
Run: python build/build_status_and_next.py
"""
from html import escape as esc
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
OUT = ROOT / "STATUS-AND-NEXT-2026-12-09.html"
KEY = "health-app-status-next-2026-12-09"
SAVE_NAME = "health-app-status-next-answers-2026-12-09.json"
PHRASE = "status answers saved"

# ---------- 1. Progress (weights are the lead's judgement) ----------
STAGES = [
    ("Stage 1 Plan: requirements + intent", 10, 100, "Accepted by you 5 Dec"),
    ("Stage 2 Design: spec + Figma", 20, 100, "Accepted by you 6 Dec (\"accept spec\")"),
    ("Stage 3a Build readiness", 5, 95, "Written and pushed; waits your gate word"),
    ("Stage 3 Build: 36 work packages", 55, 0, "No code yet (no code before your gate words)"),
    ("Stage 4 Test: end-to-end, verifier, demo", 10, 0, "Runs inside and after each phase"),
]
overall = round(sum(w * p for _, w, p, _ in STAGES) / sum(w for _, w, _, _ in STAGES))

# ---------- 2. Done list ----------
DONE = [
    ("3 Dec", "Idea and research", [
        "Your notes captured word for word (00-SOURCE-INPUT)",
        "Research R1 to R5: regulation, market, BMDC telemedicine guideline (41 pages read and audited)",
        "Question form: you answered all 54 questions",
        "Product plan PDF (10 pages, Bangla summary on page 1)",
        "Adviser sheet for lawyer + accountant (36 questions), now parked",
        "Feature list PDF: 144 features in English + Bangla",
        "Name check: BioHealth is a working name only; the name is a setting",
    ]),
    ("4 Dec", "Audit, first design, project plan", [
        "Full audit of the app idea and the questionnaire (PDF)",
        "Figma v0.1: case study board + clickable prototype",
        "Medical lead questions + adviser sheet v2",
        "Project plan PDF (11 pages) + backlog workbook (41 work packages)",
        "Before-code checklist (34 steps)",
    ]),
    ("5 Dec", "New direction, SDLC, requirements, intent, repo", [
        "Your new direction: build ALL features on test data first, deploy later",
        "Dev tools on your PC: Flutter 3.50.2, Android Studio, VS Code extensions",
        "AI-native SDLC adopted for this project",
        "Requirements accepted (gate 1a) with your changes",
        "Intent accepted (gate 1b): Android AND iPhone, Claude builds everything, you give every gate word",
        "Private GitHub repo rhjoyofficial/azmion-health-app; Alhaz invited with write access",
        "Stage 2 design: spec parts 01 to 09, 3 red-team rounds, Figma 11 pages",
    ]),
    ("6 Dec", "Your spec review applied, spec accepted, build readiness", [
        "Your spec review applied as CR-03 to CR-14 (tokens 120 = 1 taka, health videos module, brand from settings, website first, Rx pictograms, pass to dearer doctor, ...)",
        "Final design: 315 screens, 63 flows, all photos replaced (only Dr. Sadia kept), team block, money shown as 500৳",
        "Spec numbers: 174 requirements traced, 177 database tables, 405 API endpoints, 196 admin settings",
        "Spec summary PDF rebuilt (5 pages, Bangla page 1 for Dr. Moin)",
        "You said \"accept spec\" (gate 2 closed)",
        "Build readiness written: versions checked on 6 Dec, 20 decisions, 36 work packages, environment check",
    ]),
    ("9 Dec", "Today", [
        "Checked: repo clean, nothing changed since 6 Dec, PR #1 still open, BIOS virtualization still off",
        "This status page + form",
    ]),
]

NUMBERS = [("315", "screens in Figma"), ("63", "user flows"), ("174", "requirements"),
           ("177", "database tables"), ("405", "API endpoints"), ("196", "admin settings"),
           ("36", "work packages to build"), ("0", "lines of app code yet")]

# ---------- 3. Need to know ----------
KNOW = [
    ("Nothing is coded yet, on purpose",
     "Our rule: no code before your gate words. Next words: \"accept build readiness\" (once), then \"accept plan\" for each work package."),
    ("PR #1 is still open",
     "The accepted spec lives on branch design/0001-spec. Main does not have it yet. Please merge PR #1 on GitHub. The build-readiness branch is stacked on it."),
    ("CPU virtualization is OFF in your BIOS",
     "Checked today. Without it Docker cannot run, and the Android emulator cannot either. It blocks WP-16 (video calls + recording). Before that, I can work around it with PostgreSQL installed directly on the PC."),
    ("Build order (your CR-13)",
     "Phase A: website = server + public site + patient web + doctor console + admin (WP-01 to 26). Phase B: patient app (WP-27 to 32). Phase C: doctor app, then both apps together (WP-33 to 36)."),
    ("Database first",
     "WP-03 to WP-05 build and test the whole database before any screen. Mistakes in the data are the most expensive to fix later."),
    ("Test data only",
     "No real patients or doctors. Lawyer, accountant, hosting and deployment stay parked until everything is built and tested (your 5 Dec word)."),
    ("Things only you can create",
     "Claude never creates accounts or types secrets. You will need: SSLCommerz sandbox (by WP-13), Firebase test project (by WP-30), an AI test key (after WP-20), your Android phone with USB debugging (WP-28), the paid Apple Developer account, USD 99 a year (WP-30/32)."),
    ("The Apple account takes time",
     "Without it the iPhone app works but cannot ring for calls or show push. Apple's sign-up can take several days, so start it a little before WP-30."),
    ("How each work package runs",
     "Plan file -> your \"accept plan\" -> code on its own branch -> tests + screenshots against Figma -> a fresh verifier checks it -> a PR for you to merge. Alhaz and Rahul may review any PR."),
    ("Locked rules the build follows",
     "Money in whole taka, shown as 500৳. 120 tokens = 1৳ (a setting). Calls fully recorded on our own server. Two-step sign-in ON, patients, family adults, doctors and duty doctors may turn it off. Every business value is an admin setting."),
]

# ---------- 4. Next work ----------
NEXT = [
    ("You, today", "Merge PR #1. Fill in this form and press Save. Tell me \"" + PHRASE + "\"."),
    ("You, this week (5 minutes, one restart)", "Turn on CPU virtualization in the BIOS. I give you the exact steps for your PC if you want them (question 4)."),
    ("Me, right after your gate word", "Write plan-WP-01.md (repo skeleton: Laravel + React + TypeScript, tests, lint, local services, health check). Stop for your \"accept plan\"."),
    ("Me, then", "Build WP-01, then WP-02 core kit (money, settings, audit log, ...), then the database WP-03 to WP-05. Each one stops for your \"accept plan\" first."),
    ("My recommendation", "Turn on virtualization BEFORE WP-01. Then the project starts on Docker from day one, and a direct PostgreSQL install that we would throw away later is not needed."),
]

# ---------- 5. Questions ----------
QUESTIONS = [
    ("q01_gate", "Build readiness gate",
     "Do you accept the build-readiness file (versions, 20 decisions, 36 work packages)? File: sdlc/0001-health-app-build/build-readiness.md",
     [("accept", "Accept build readiness"), ("accept_with_changes", "Accept with the changes I write below"), ("not_yet", "Not yet, I want to read it first")],
     "accept"),
    ("q02_website_scope", "D-03: what \"website first\" means",
     "My reading: the website phase includes the public site, the patient web, the doctor console AND the admin, so a full consultation can be tested in two browsers before any app exists.",
     [("all_web", "Yes, all web surfaces"), ("public_patient_only", "No, only the public site + patient web first"), ("other", "Other (write below)")],
     "all_web"),
    ("q03_pr1", "PR #1 (the accepted spec)",
     "Main needs the spec before WP-01 starts.",
     [("merged", "I merged it"), ("will_merge", "I will merge it today"), ("you_explain", "Show me how to merge it")],
     "will_merge"),
    ("q04_bios", "E1: CPU virtualization in the BIOS",
     "Needed for Docker (all local services) and for the Android emulator.",
     [("will_do", "I will turn it on myself this week"), ("help_me", "Give me step-by-step help for my PC"), ("cannot", "I cannot change the BIOS on this PC")],
     "help_me"),
    ("q05_native_pg", "If Docker is not ready when WP-01 starts",
     "May I install PostgreSQL 18 directly on this PC (Windows installer, local only, password kept in .env)?",
     [("yes", "Yes, install it"), ("wait", "No, wait until Docker works")],
     "wait"),
    ("q06_apple", "K5: paid Apple Developer account (USD 99 a year)",
     "Needed for iPhone push and for ringing calls on a locked iPhone. Needed by WP-30.",
     [("now", "I will buy it now"), ("later", "I will buy it closer to WP-30"), ("no", "Not this year: the iPhone app goes without ring and push")],
     "later"),
    ("q07_sslcommerz", "K1: SSLCommerz sandbox store (free)",
     "Needed by WP-13 (payments). You create it and put the store id and password into .env yourself.",
     [("have", "I already have one"), ("will_create", "I will create it before WP-13"), ("help_me", "Show me how")],
     "will_create"),
    ("q08_demo", "How often you want to see working results",
     "",
     [("per_phase", "A demo after each phase (A, B, C)"), ("per_wp", "Screenshots after every work package"), ("weekly", "A short demo every week")],
     "per_wp"),
    ("q09_reviews", "Code reviews by Alhaz and Rahul",
     "",
     [("optional", "Optional: they may review, you merge"), ("required", "Alhaz must approve every code PR before you merge"), ("none", "No reviews by them")],
     "optional"),
    ("q10_pace", "Pace",
     "",
     [("one_at_a_time", "One work package at a time, at most 2 in parallel when files do not overlap"), ("faster", "Faster: more parallel agents, more for you to review at once")],
     "one_at_a_time"),
    ("q11_assumptions", "Spec assumptions AS-01 to AS-08",
     "Defaults accepted with the spec: caregiver/supervisor keep two-step on; a wallet credit is never more than the money paid; loyalty counts per paying account; perk and loyalty discounts do not stack (better one wins); a new token value re-values all open tokens at once; health videos for signed-in patients only, no comments; bedtime dose reminder at 22:00, patient may move it; minutes only with before/after food.",
     [("keep", "Keep all"), ("change", "Change some (write which below)")],
     "keep"),
]

REC_LABEL = "My recommendation"


def q_html(qid, title, help_text, opts, rec):
    rec_text = dict(opts)[rec]
    radios = "".join(
        f'<label><input type="radio" name="{qid}" value="{v}"> {esc(t)}</label>' for v, t in opts)
    help_block = f'<div class="src">{esc(help_text)}</div>' if help_text else ""
    return (f'<div class="q" id="{qid}"><div class="qh">{esc(title)}</div>{help_block}'
            f'<div class="def"><b>{REC_LABEL}:</b> {esc(rec_text)}</div>'
            f'<div class="opts">{radios}</div>'
            f'<textarea name="{qid}_note" placeholder="Your note (optional)"></textarea></div>')


stage_rows = "".join(
    f'<tr><td>{esc(n)}</td><td>{w}%</td><td><div class="pbar"><i style="width:{p}%"></i></div> {p}%</td><td>{esc(s)}</td></tr>'
    for n, w, p, s in STAGES)
done_html = "".join(
    f'<div class="day"><div class="dt">{esc(d)}</div><div><b>{esc(t)}</b><ul>'
    + "".join(f"<li>{esc(i)}</li>" for i in items) + "</ul></div></div>"
    for d, t, items in DONE)
nums_html = "".join(f'<div class="num"><b>{esc(a)}</b><span>{esc(b)}</span></div>' for a, b in NUMBERS)
know_html = "".join(f'<div class="k"><b>{esc(a)}</b><p>{esc(b)}</p></div>' for a, b in KNOW)
next_html = "".join(f'<li><b>{esc(a)}:</b> {esc(b)}</li>' for a, b in NEXT)
q_all = "".join(q_html(*q) for q in QUESTIONS)
n_q = len(QUESTIONS)

page = f"""<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Health app: status, what to know, what next (9 Dec 2026)</title>
<style>
:root {{ --ink:#0F1B2A; --muted:#5b6675; --line:#dde3ea; --brand:#0E7C74; --bg:#F7F9FA; }}
* {{ box-sizing:border-box; }}
body {{ margin:0; font:15px/1.5 Inter, "Segoe UI", system-ui, sans-serif; color:var(--ink); background:var(--bg); }}
.layout {{ display:grid; grid-template-columns:220px 1fr; gap:22px; max-width:1180px; margin:0 auto; padding:24px 18px 120px; }}
nav {{ position:sticky; top:16px; align-self:start; background:#fff; border:1px solid var(--line); border-radius:12px; padding:12px; }}
nav a {{ display:block; padding:5px 8px; border-radius:6px; color:var(--ink); text-decoration:none; font-size:13px; }}
nav a:hover {{ background:#e6f3f2; }}
.top, section {{ background:#fff; border:1px solid var(--line); border-radius:14px; padding:18px 22px; margin-bottom:14px; }}
.chip {{ display:inline-block; background:#e6f3f2; color:var(--brand); font-weight:600; font-size:12px; padding:3px 10px; border-radius:99px; margin-right:6px; }}
h1 {{ font-size:22px; margin:10px 0 6px; }} h2 {{ font-size:17px; margin:0 0 10px; color:var(--brand); }}
.big {{ font-size:44px; font-weight:700; color:var(--brand); line-height:1; }}
.overall {{ display:flex; gap:18px; align-items:center; margin:8px 0 14px; }}
table {{ border-collapse:collapse; width:100%; font-size:13.5px; }}
th, td {{ border-bottom:1px solid var(--line); padding:7px 8px; text-align:left; vertical-align:middle; }}
th {{ background:#f1f5f8; }}
.pbar {{ display:inline-block; width:110px; height:8px; background:#e9eef2; border-radius:9px; vertical-align:middle; overflow:hidden; }}
.pbar i {{ display:block; height:100%; background:var(--brand); }}
.nums {{ display:grid; grid-template-columns:repeat(4,1fr); gap:10px; margin-bottom:14px; }}
.num {{ background:#f3f8f8; border-radius:10px; padding:10px 12px; }} .num b {{ display:block; font-size:22px; color:var(--brand); }} .num span {{ font-size:12.5px; color:var(--muted); }}
.day {{ display:grid; grid-template-columns:70px 1fr; gap:10px; border-top:1px solid var(--line); padding:10px 0; }}
.dt {{ font-weight:700; color:var(--brand); }} ul {{ margin:4px 0 0; padding-left:20px; }} li {{ margin:2px 0; font-size:14px; }}
.k {{ border-left:3px solid var(--brand); padding:4px 12px; margin:10px 0; }} .k p {{ margin:3px 0 0; font-size:14px; color:#2a3644; }}
.how {{ margin-top:12px; font-size:13.5px; background:#fff8e6; border:1px solid #f0dfb0; border-radius:10px; padding:10px 14px; }}
.q {{ border-top:1px solid var(--line); padding:14px 0 8px; }} .q:first-of-type {{ border-top:0; }}
.qh {{ font-weight:600; }} .src {{ font-size:13px; color:var(--muted); margin-top:3px; }}
.def {{ margin-top:6px; font-size:13.5px; background:#eef7f6; border-radius:8px; padding:5px 10px; display:inline-block; }}
.opts {{ display:flex; gap:8px 20px; margin-top:10px; font-size:14px; flex-wrap:wrap; }}
textarea {{ width:100%; min-height:40px; margin-top:8px; border:1px solid var(--line); border-radius:8px; padding:8px 10px; font:inherit; font-size:14px; resize:vertical; }}
.bar {{ position:fixed; left:0; right:0; bottom:0; background:#fff; border-top:1px solid var(--line); padding:12px 18px; display:flex; gap:14px; justify-content:center; align-items:center; }}
button {{ background:var(--brand); color:#fff; border:0; border-radius:10px; padding:11px 22px; font:inherit; font-weight:600; cursor:pointer; }}
#status, #progress {{ color:var(--muted); font-size:13px; }}
@media (max-width:900px) {{ .layout {{ grid-template-columns:1fr; }} nav {{ position:static; }} .nums {{ grid-template-columns:repeat(2,1fr); }} }}
</style></head><body>
<div class="layout">
<nav><b style="font-size:13px">Sections</b>
<a href="#progress-sec">1. Where we are</a><a href="#done">2. Work done</a><a href="#know">3. What you need to know</a>
<a href="#next">4. What comes next</a><a href="#ask">5. Your answers</a></nav>
<main>
<div class="top">
  <span class="chip">SDLC: T2, Stage 3a Build readiness</span><span class="chip">Gate: accept build readiness</span><span class="chip">9 Dec 2026</span>
  <h1>Azmion health app (working name BioHealth): status, what to know, what next</h1>
  <div class="how"><b>How to use:</b> read sections 1 to 4 (about 5 minutes). Then answer section 5. My recommendation is shown on each question. Your choices are kept in this browser while you type. Press <b>Save my answers</b>, then tell me <b>"{PHRASE}"</b>. Anything you want to ask me, write it in the last box.</div>
</div>

<section id="progress-sec"><h2>1. Where we are</h2>
<div class="overall"><div class="big">{overall}%</div><div>of the whole project (plan, design, build, test).<br><span class="src">Planning and design are complete. The build, the biggest part, has not started yet. The weights per stage are my estimate.</span></div></div>
<table><tr><th>Stage</th><th>Weight</th><th>Done</th><th>State</th></tr>{stage_rows}</table>
</section>

<section id="done"><h2>2. Work done so far</h2>
<div class="nums">{nums_html}</div>
{done_html}
<p class="src">All files are in H:\\WORK\\AZMION\\healthcare-app-2026-12-03 and in the private repo. Figma file: ZwupI8SFRsgTUa8nXdtSSp (11 pages).</p>
</section>

<section id="know"><h2>3. What you need to know</h2>{know_html}</section>

<section id="next"><h2>4. What comes next (my recommendation)</h2><ol>{next_html}</ol></section>

<section id="ask"><h2>5. Your answers ({n_q} questions + your own questions)</h2>
{q_all}
<div class="q" id="q12_free"><div class="qh">Anything you want to ask me, or anything I should know</div>
<textarea name="q12_free_note" style="min-height:90px" placeholder="Ask me anything about the project, or tell me something new"></textarea></div>
</section>
</main></div>
<div class="bar"><span id="progress"></span><button id="save">Save my answers</button><span id="status"></span></div>
<script>
const KEY = {KEY!r}, TOTAL = {n_q};
const fields = () => document.querySelectorAll('input[type=radio], textarea');
function collect() {{
  const d = {{}};
  fields().forEach(f => {{ if (f.type === 'radio') {{ if (f.checked) d[f.name] = f.value; }} else if (f.value.trim()) d[f.name] = f.value; }});
  return d;
}}
function paint() {{
  const n = Object.keys(collect()).filter(k => !k.endsWith('_note')).length;
  document.getElementById('progress').textContent = n + ' of ' + TOTAL + ' answered';
}}
function keep() {{ localStorage.setItem(KEY, JSON.stringify(collect())); document.getElementById('status').textContent = 'Kept in this browser'; paint(); }}
const saved = JSON.parse(localStorage.getItem(KEY) || '{{}}');
fields().forEach(f => {{
  if (f.type === 'radio') {{ if (saved[f.name] === f.value) f.checked = true; }} else if (saved[f.name]) f.value = saved[f.name];
  f.addEventListener('input', keep); f.addEventListener('change', keep);
}});
paint();
document.getElementById('save').onclick = () => {{
  const d = collect(); d._form = KEY; d._saved_at = new Date().toISOString();
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([JSON.stringify(d, null, 2)], {{type:'application/json'}}));
  a.download = {SAVE_NAME!r}; a.click();
  document.getElementById('status').textContent = 'Saved as ' + {SAVE_NAME!r} + ' in Downloads. Now tell Claude: "{PHRASE}"';
}};
</script></body></html>"""

OUT.write_text(page, encoding="utf-8")
print("wrote", OUT.name, "| overall", overall, "% | questions", n_q, "| kB", len(page) // 1024)
