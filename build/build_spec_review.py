"""Review form for sdlc/0001-health-app-build/spec.md (SDLC Stage 2 gate: "accept spec").
The md files are the record; this page is Joy's way to review them. Rerun after any change:
    python build/build_spec_review.py
"""
import html
import re
from pathlib import Path

import markdown

ROOT = Path(r"H:/WORK/AZMION/healthcare-app-2026-12-03")
SD = ROOT / "sdlc" / "0001-health-app-build"
OUT = SD / "SPEC-REVIEW-0001.html"
KEY = "health-app-spec-0001-review"
SAVE_NAME = "health-app-spec-0001-review.json"
PHRASE = "spec review saved"
FIGMA = "https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp"

PARTS = [
    ("p01", "01 Architecture", "spec/01-architecture.md", "Apps, layers, modules, call and AI pipeline, queues, storage. Read sections 1-6; 13-14 are the gaps and red-team fixes."),
    ("p02", "02 Data model", "spec/02-data-model.md", "167 tables with keys, constraints and indexes; the money ledger; the audit chain; retention; what breaks at 10x and 100x."),
    ("p03", "03 Permissions and security", "spec/03-permissions-security.md", "Who may do what (15 roles), sign-in and two-step, consent, emergency access, threat model."),
    ("p04", "04 Flows", "spec/04-flows.md", "54 flows, step by step, with errors. The same flows are drawn on Figma page 10."),
    ("p05", "05 API", "spec/05-api.md", "365 endpoints: who may call, input, output, errors, rate limits."),
    ("p06", "06 Screens", "spec/06-screens.md", "294 screens with their requirement ids and states. All drawn in Figma pages 04-09."),
    ("p07", "07 AI", "spec/07-ai.md", "Doctor co-pilot and patient helper: switches, safety rules, fake AI first."),
    ("p08", "08 Settings and rules", "spec/08-settings-rules.md", "182 settings with sample defaults; versioned clinical rule data."),
]
FIG_PAGES = ["00 Cover", "01 Case Study", "02 Brand & Logo", "03 Design System", "04 Patient App", "05 Doctor App",
             "06 Website", "07 Doctor Console", "08 Admin", "09 Documents", "10 Feature Flows"]


def md(s):
    return markdown.markdown(s, extensions=["tables"])


def esc(s):
    return html.escape(s, quote=True)


def opts(name, a="ok", al="OK", b="change", bl="Change"):
    return f"""<div class="opts"><label><input type="radio" name="{name}" value="{a}"> {al}</label>
<label><input type="radio" name="{name}" value="{b}"> {bl}</label></div>
<textarea name="{name}_note" placeholder="What to change (use ids: FL-12, PA-07, JQ-03, table name, setting key)"></textarea>"""


master = (SD / "spec.md").read_text(encoding="utf-8")
title = master.splitlines()[0].lstrip("# ").strip()
head_md = master.split("\n## 2.", 1)[0].split("\n", 1)[1]
trace = master.split("<!-- TRACE START -->", 1)[1].split("<!-- TRACE END -->", 1)[0]
decided = master.split("## 3.", 1)[1].split("## 4.", 1)[0].split("\n", 1)[1]

blocks, nav = [], []
nav.append(("overview", "Overview"))
blocks.append(f'<section id="overview"><h2>Overview</h2>{md(head_md)}<h3>Design decisions fixed in this spec</h3>{md(decided)}{opts("overview")}</section>')

# Joy's decisions
conc = (SD / "spec" / "09-concerns.md").read_text(encoding="utf-8")
rows = re.findall(r"^\| (JQ-\d+) \| (.+?) \| (.+?) \| (.+?) \| (.+?) \|$", conc, flags=re.M)
items = []
for jid, q, rec, src, cr in rows:
    items.append(f"""<div class="q"><div class="qh"><span class="qn">{jid}</span> {esc(q)}</div>
<div class="def"><b>My recommendation:</b> {esc(rec)}</div><div class="src">Source: {esc(src)} · CR needed: {esc(cr)}</div>
{opts(jid, "recommended", "Use my recommendation", "change", "Change")}</div>""")
nav.append(("decisions", f"Your {len(rows)} decisions"))
blocks.append(f'<section id="decisions"><h2>Your decisions <span class="cnt">{len(rows)}</span></h2>{"".join(items)}</section>')

# Figma pages
fig_items = "".join(f"""<div class="q"><div class="qh">{esc(p)}</div>{opts("fig" + p[:2])}</div>""" for p in FIG_PAGES)
nav.append(("figma", "Figma pages"))
blocks.append(f'<section id="figma"><h2>Figma pages <span class="cnt">{len(FIG_PAGES)}</span></h2><p>Open <a href="{FIGMA}" target="_blank">the Figma file</a>. Page 01 is the case study; page 10 shows every flow with each action.</p>{fig_items}</section>')

# spec parts
for bid, name, path, summary in PARTS:
    body = (SD / path).read_text(encoding="utf-8")
    nav.append((bid, name))
    blocks.append(f"""<section id="{bid}"><h2>{esc(name)}</h2><p>{esc(summary)}</p>
<details><summary>Open the full part ({len(body.splitlines())} lines, file {esc(path)})</summary><div class="body">{md(body)}</div></details>
{opts(bid)}</section>""")

# concerns B-D (info) + trace
rest = conc.split("## Part B", 1)[1]
blocks.append(f'<section class="info"><h2>Concerns with a default (no answer needed now)</h2><details><summary>Open parts B, C, D</summary>{md("## Part B" + rest)}</details></section>')
blocks.append(f'<section class="info"><h2>Every requirement covered</h2><details><summary>Open the 165-row table</summary>{md(trace)}</details></section>')

nav_html = "".join(f'<a href="#{b}">{esc(n)}</a>' for b, n in nav)
n_marks = 1 + len(rows) + len(FIG_PAGES) + len(PARTS) + 1

page = f"""<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Review: {esc(title)}</title>
<style>
:root {{ --ink:#0F1B2A; --muted:#5b6675; --line:#dde3ea; --brand:#0E7C74; --bg:#F7F9FA; }}
* {{ box-sizing:border-box; }}
body {{ margin:0; font:15px/1.5 Inter, "Segoe UI", system-ui, sans-serif; color:var(--ink); background:var(--bg); }}
.layout {{ display:grid; grid-template-columns:240px 1fr; gap:22px; max-width:1280px; margin:0 auto; padding:24px 18px 120px; }}
nav {{ position:sticky; top:16px; align-self:start; background:#fff; border:1px solid var(--line); border-radius:12px; padding:12px; }}
nav a {{ display:block; padding:5px 8px; border-radius:6px; color:var(--ink); text-decoration:none; font-size:13px; }}
nav a:hover {{ background:#e6f3f2; }} nav a.done {{ color:var(--brand); }} nav a.done::before {{ content:"\\2713  "; }}
.top, section {{ background:#fff; border:1px solid var(--line); border-radius:14px; padding:18px 22px; margin-bottom:14px; }}
section.info {{ background:#fbfcfd; }}
.chip {{ display:inline-block; background:#e6f3f2; color:var(--brand); font-weight:600; font-size:12px; padding:3px 10px; border-radius:99px; margin-right:6px; }}
h1 {{ font-size:21px; margin:10px 0 6px; }} h2 {{ font-size:16px; margin:0 0 8px; color:var(--brand); }} h3 {{ font-size:14px; }}
.cnt {{ font-weight:400; color:var(--muted); font-size:13px; margin-left:6px; }}
.how {{ margin-top:12px; font-size:13.5px; background:#fff8e6; border:1px solid #f0dfb0; border-radius:10px; padding:10px 14px; }}
table {{ border-collapse:collapse; width:100%; font-size:12.5px; margin:6px 0; display:block; overflow-x:auto; }}
th, td {{ border:1px solid var(--line); padding:4px 6px; text-align:left; vertical-align:top; }}
th {{ background:#f1f5f8; }}
details summary {{ cursor:pointer; color:var(--brand); font-weight:600; margin:6px 0; }}
.body {{ font-size:13.5px; max-height:70vh; overflow:auto; border:1px solid var(--line); border-radius:8px; padding:6px 14px; }}
.opts {{ display:flex; gap:18px; margin-top:10px; font-size:14px; flex-wrap:wrap; }}
textarea {{ width:100%; min-height:40px; margin-top:8px; border:1px solid var(--line); border-radius:8px; padding:8px 10px; font:inherit; font-size:14px; resize:vertical; }}
.q {{ border-top:1px solid var(--line); padding:12px 0 6px; }} .q:first-of-type {{ border-top:0; }}
.qh {{ font-weight:600; }} .qn {{ display:inline-block; min-width:56px; color:var(--brand); }}
.def {{ margin-top:5px; font-size:14px; }} .src {{ font-size:12.5px; color:var(--muted); }}
.final {{ border:2px solid var(--brand); }}
.bar {{ position:fixed; left:0; right:0; bottom:0; background:#fff; border-top:1px solid var(--line); padding:12px 18px; display:flex; gap:14px; justify-content:center; align-items:center; }}
button {{ background:var(--brand); color:#fff; border:0; border-radius:10px; padding:11px 22px; font:inherit; font-weight:600; cursor:pointer; }}
#status, #progress {{ color:var(--muted); font-size:13px; }}
@media (max-width:900px) {{ .layout {{ grid-template-columns:1fr; }} nav {{ position:static; }} }}
</style></head><body>
<div class="layout">
<nav><b style="font-size:13px">Sections</b>{nav_html}<a href="#gate">Your gate decision</a></nav>
<main>
<div class="top">
  <span class="chip">SDLC: T2, Stage 2 Design</span><span class="chip">Gate: accept spec</span>
  <h1>{esc(title)}</h1>
  <div class="how"><b>How to review:</b> start with <b>Your decisions</b> (14 questions; my recommendation is the default). Then look at the Figma pages and mark each one. The 8 spec parts are long: open a part only where you want detail; "OK" is fine without reading every line. Choose your gate decision, press <b>Save my answers</b>, then tell me <b>"{PHRASE}"</b>. Typing is kept in this browser.</div>
</div>
{''.join(blocks)}
<section class="final" id="gate">
  <h2>Your gate decision</h2>
  <div class="opts">
    <label><input type="radio" name="gate" value="accept"> Accept spec</label>
    <label><input type="radio" name="gate" value="accept_with_changes"> Accept with the changes I wrote</label>
    <label><input type="radio" name="gate" value="redo"> Rework and show me again</label>
  </div>
  <textarea name="gate_note" placeholder="Anything else"></textarea>
</section>
</main></div>
<div class="bar"><span id="progress"></span><button id="save">Save my answers</button><span id="status"></span></div>
<script>
const KEY = {KEY!r}, TOTAL = {n_marks};
const fields = () => document.querySelectorAll('input[type=radio], textarea');
function collect() {{
  const d = {{}};
  fields().forEach(f => {{ if (f.type === 'radio') {{ if (f.checked) d[f.name] = f.value; }} else if (f.value.trim()) d[f.name] = f.value; }});
  return d;
}}
function paint() {{
  const d = collect();
  document.querySelectorAll('nav a').forEach(a => {{
    const id = a.getAttribute('href').slice(1), sec = document.getElementById(id);
    if (!sec) return;
    const groups = new Set([...sec.querySelectorAll('input[type=radio]')].map(i => i.name));
    a.classList.toggle('done', groups.size > 0 && [...groups].every(g => d[g]));
  }});
  const answered = Object.keys(d).filter(k => !k.endsWith('_note')).length;
  document.getElementById('progress').textContent = answered + ' of ' + TOTAL + ' marked';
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
print("wrote", OUT.name, "| decisions", len(rows), "| figma pages", len(FIG_PAGES), "| parts", len(PARTS), "| marks", n_marks, "| kB", len(page) // 1024)
