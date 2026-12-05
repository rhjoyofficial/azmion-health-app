"""Review form for sdlc/0001-health-app-build/requirements.md (SDLC Stage 1a gate: "accept requirements").
The md is the record; this page is Joy's way to review it. Rerun after any change:
    python build/build_requirements_review.py
"""
import html
import re
from pathlib import Path

import markdown

ROOT = Path(r"H:/WORK/AZMION/healthcare-app-2026-12-03")
SRC = ROOT / "sdlc" / "0001-health-app-build" / "requirements.md"
OUT = ROOT / "sdlc" / "0001-health-app-build" / "REQUIREMENTS-REVIEW-0001.html"
KEY = "health-app-requirements-0001-review"
SAVE_NAME = "health-app-requirements-0001-review.json"
PHRASE = "requirements review saved"

text = SRC.read_text(encoding="utf-8")
title = text.splitlines()[0].lstrip("# ").strip()
top, *secs = re.split(r"^## ", text, flags=re.M)
header_md = top.split("\n", 1)[1]


def md(s):
    return markdown.markdown(s, extensions=["tables"])


def esc(s):
    return html.escape(s, quote=True)


def review_block(bid, name, body, count=""):
    return f"""
<section id="{bid}">
  <h2>{esc(name)} <span class="cnt">{count}</span></h2>
  <div class="body">{md(body)}</div>
  <div class="opts">
    <label><input type="radio" name="{bid}" value="ok"> OK as written</label>
    <label><input type="radio" name="{bid}" value="change"> Change</label>
  </div>
  <textarea name="{bid}_note" placeholder="What to add, drop or change (use the ids, e.g. 'drop FR-SVC-08', 'FR-BKG-05: ...')"></textarea>
</section>"""


blocks, nav = [], []
for s in secs:
    name, body = s.split("\n", 1)
    name = name.strip()
    if name.startswith("Gate") or name.startswith("12") or name.startswith("Traceability"):
        if name.startswith("Traceability"):
            blocks.append(f'<section class="info"><h2>{esc(name)}</h2>{md(body)}</section>')
        continue
    if name.startswith("3."):
        intro, *mods = re.split(r"^### ", body, flags=re.M)
        blocks.append(f'<section class="info"><h2>{esc(name)}</h2>{md(intro)}</section>')
        for m in mods:
            mname, mbody = m.split("\n", 1)
            bid = "m" + mname.split()[0].lower()
            n = len(re.findall(r"^\| FR-", mbody, flags=re.M))
            nav.append((bid, mname.strip()))
            blocks.append(review_block(bid, mname.strip(), mbody, f"{n} requirements"))
        continue
    if name.startswith("10."):
        rows = re.findall(r"^\| (DR-\d+) \| (.+?) \| (.+?) \|$", body, flags=re.M)
        items = []
        for did, q, rec in rows:
            items.append(f"""
<div class="q">
  <div class="qh"><span class="qn">{did}</span> {esc(q)}</div>
  <div class="def"><b>My recommendation:</b> {esc(rec)}</div>
  <div class="opts">
    <label><input type="radio" name="{did}" value="recommended"> Use my recommendation</label>
    <label><input type="radio" name="{did}" value="change"> Change</label>
  </div>
  <textarea name="{did}_note" placeholder="Your decision (needed if you choose Change)"></textarea>
</div>""")
        nav.append(("decisions", "10. Decisions"))
        blocks.append(f'<section id="decisions"><h2>{esc(name)} <span class="cnt">{len(rows)} decisions</span></h2>{"".join(items)}</section>')
        continue
    bid = "s" + name.split(".")[0]
    nav.append((bid, name))
    blocks.append(review_block(bid, name, body))

nav_html = "".join(f'<a href="#{b}">{esc(n)}</a>' for b, n in nav)
n_fields = len(nav) - 1 + len(re.findall(r'class="qn"', "".join(blocks)))

page = f"""<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Review: {esc(title)}</title>
<style>
:root {{ --ink:#1b2430; --muted:#5b6675; --line:#dde3ea; --brand:#0E7C74; --bg:#f6f8fa; }}
* {{ box-sizing:border-box; }}
body {{ margin:0; font:15px/1.5 Inter, "Segoe UI", system-ui, sans-serif; color:var(--ink); background:var(--bg); }}
.layout {{ display:grid; grid-template-columns:250px 1fr; gap:22px; max-width:1280px; margin:0 auto; padding:24px 18px 120px; }}
nav {{ position:sticky; top:16px; align-self:start; background:#fff; border:1px solid var(--line); border-radius:12px; padding:12px; max-height:calc(100vh - 40px); overflow:auto; }}
nav a {{ display:block; padding:5px 8px; border-radius:6px; color:var(--ink); text-decoration:none; font-size:13px; }}
nav a:hover {{ background:#e6f3f2; }}
nav a.done {{ color:var(--brand); }} nav a.done::before {{ content:"\\2713  "; }}
.top, section {{ background:#fff; border:1px solid var(--line); border-radius:14px; padding:18px 22px; margin-bottom:14px; }}
section.info {{ background:#fbfcfd; }}
.chip {{ display:inline-block; background:#e6f3f2; color:var(--brand); font-weight:600; font-size:12px; padding:3px 10px; border-radius:99px; margin-right:6px; }}
h1 {{ font-size:21px; margin:10px 0 6px; }} h2 {{ font-size:16px; margin:0 0 8px; color:var(--brand); }}
.cnt {{ font-weight:400; color:var(--muted); font-size:13px; margin-left:6px; }}
.how {{ margin-top:12px; font-size:13.5px; background:#fff8e6; border:1px solid #f0dfb0; border-radius:10px; padding:10px 14px; }}
.small, .top ul {{ color:var(--muted); font-size:13px; }}
table {{ border-collapse:collapse; width:100%; font-size:13px; margin:6px 0; }}
th, td {{ border:1px solid var(--line); padding:5px 7px; text-align:left; vertical-align:top; }}
th {{ background:#f1f5f8; }}
td:first-child {{ white-space:nowrap; font-weight:600; }}
.opts {{ display:flex; gap:18px; margin-top:10px; font-size:14px; flex-wrap:wrap; }}
textarea {{ width:100%; min-height:42px; margin-top:8px; border:1px solid var(--line); border-radius:8px; padding:8px 10px; font:inherit; font-size:14px; resize:vertical; }}
.q {{ border-top:1px solid var(--line); padding:12px 0 6px; }} .q:first-of-type {{ border-top:0; }}
.qh {{ font-weight:600; }} .qn {{ display:inline-block; min-width:56px; color:var(--brand); }}
.def {{ margin-top:5px; font-size:14px; }}
.final {{ border:2px solid var(--brand); }}
.bar {{ position:fixed; left:0; right:0; bottom:0; background:#fff; border-top:1px solid var(--line); padding:12px 18px; display:flex; gap:14px; justify-content:center; align-items:center; }}
button {{ background:var(--brand); color:#fff; border:0; border-radius:10px; padding:11px 22px; font:inherit; font-weight:600; cursor:pointer; }}
#status, #progress {{ color:var(--muted); font-size:13px; }}
@media (max-width:900px) {{ .layout {{ grid-template-columns:1fr; }} nav {{ position:static; max-height:none; }} }}
</style></head><body>
<div class="layout">
<nav><b style="font-size:13px">Sections</b>{nav_html}<a href="#gate">Your gate decision</a></nav>
<main>
<div class="top">
  <span class="chip">SDLC: T2, Stage 1a Requirement analysis</span><span class="chip">Gate: accept requirements</span>
  <h1>{esc(title)}</h1>
  <div class="small">{md(header_md)}</div>
  <div class="how"><b>How to review:</b> go section by section (left list ticks green when you mark it). Mark OK or Change and write changes using the ids. Answer the 25 decisions. Choose your gate decision at the end, press <b>Save my answers</b>, then tell me <b>"{PHRASE}"</b>. Typing is kept in this browser, so you can stop and come back. This replaces the 5 Dec build form: you do not need to fill that one.</div>
</div>
{''.join(blocks)}
<section class="final" id="gate">
  <h2>Your gate decision</h2>
  <div class="opts">
    <label><input type="radio" name="gate" value="accept"> Accept requirements</label>
    <label><input type="radio" name="gate" value="accept_with_changes"> Accept with the changes I wrote</label>
    <label><input type="radio" name="gate" value="redo"> Rewrite and show me again</label>
  </div>
  <textarea name="gate_note" placeholder="Anything else"></textarea>
</section>
</main></div>
<div class="bar"><span id="progress"></span><button id="save">Save my answers</button><span id="status"></span></div>
<script>
const KEY = {KEY!r}, TOTAL = {n_fields + 1};
const fields = () => document.querySelectorAll('input[type=radio], textarea');
function collect() {{
  const d = {{}};
  fields().forEach(f => {{ if (f.type === 'radio') {{ if (f.checked) d[f.name] = f.value; }} else if (f.value.trim()) d[f.name] = f.value; }});
  return d;
}}
function paint() {{
  const d = collect();
  document.querySelectorAll('nav a').forEach(a => {{
    const id = a.getAttribute('href').slice(1);
    let done = !!d[id];
    if (id === 'decisions') done = [...document.querySelectorAll('#decisions .q')].every(q => q.querySelector('input:checked'));
    a.classList.toggle('done', done);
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
print("wrote", OUT.name, "| review blocks", len(nav), "| decisions", len(re.findall(r'class="qn"', page)), "| total marks", n_fields + 1)
