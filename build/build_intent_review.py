"""Build the review form for sdlc/0001-health-app-build/intent.md (SDLC Stage 1 gate).

The md file is the record; this HTML is only Joy's way to review it (his rule: anything he fills = HTML form).
Rerun after any change to intent.md:  python -I build/build_intent_review.py
"""
import html
import re
from pathlib import Path

import markdown

ROOT = Path(r"H:/WORK/AZMION/healthcare-app-2026-12-03")
SRC = ROOT / "sdlc" / "0001-health-app-build" / "intent.md"
OUT = ROOT / "sdlc" / "0001-health-app-build" / "INTENT-REVIEW-0001.html"
KEY = "health-app-intent-0001-review"
SAVE_NAME = "health-app-intent-0001-review.json"

MODULES = [
    "Foundation, logins and roles", "Sign-up, family and consent", "Doctors and schedules",
    "Booking (with danger-sign screen)", "Video and audio calls", "Prescription with rules",
    "Health record vault", "Payments (sandbox)", "Notifications and reminders", "Doctor portal",
    "Admin and settings", "The two AIs (test AI)", "Services: pharmacy, lab, nursing, packages",
    "Bionic perks (sample shop)", "Public website",
]

text = SRC.read_text(encoding="utf-8")
title = text.splitlines()[0].lstrip("# ").strip()
parts = re.split(r"^## ", text, flags=re.M)
header_md = parts[0].split("\n", 1)[1] if "\n" in parts[0] else ""
sections = []
for p in parts[1:]:
    name, body = p.split("\n", 1)
    sections.append((name.strip(), body.strip()))


def md(s):
    return markdown.markdown(s, extensions=["tables"])


blocks = []
for i, (name, body) in enumerate(sections):
    sid = f"s{i}"
    if name == "Gate":
        continue
    if name == "Open questions":
        qs = re.findall(r"^(\d+)\. (.+)$", body, flags=re.M)
        items = []
        for n, q in qs:
            qtext, _, rest = q.partition(" · who answers: ")
            who, _, default = rest.partition(" · default: ")
            extra = ""
            if n == "4":
                extra = "<ol class='mods'>" + "".join(f"<li>{html.escape(m)}</li>" for m in MODULES) + "</ol>"
            items.append(f"""
<div class="q" data-id="q{n}">
  <div class="qh"><span class="qn">Q{n}</span> {html.escape(qtext)}</div>
  <div class="meta">Who answers: {html.escape(who)}</div>
  <div class="def"><b>Default:</b> {html.escape(default)}</div>{extra}
  <div class="opts">
    <label><input type="radio" name="q{n}" value="default"> Use the default</label>
    <label><input type="radio" name="q{n}" value="change"> Change</label>
    <label><input type="radio" name="q{n}" value="later"> Later</label>
  </div>
  <textarea name="q{n}_note" placeholder="Your words (needed if you choose Change)"></textarea>
</div>""")
        note = body.split("\n\n")[-1] if body.strip().endswith(")") else ""
        blocks.append(f"""<section><h2>Open questions</h2>{''.join(items)}<p class="small">{html.escape(note.strip('()'))}</p></section>""")
        continue
    blocks.append(f"""
<section data-id="{sid}">
  <h2>{html.escape(name)}</h2>
  <div class="body">{md(body)}</div>
  <div class="opts">
    <label><input type="radio" name="{sid}" value="ok"> OK</label>
    <label><input type="radio" name="{sid}" value="change"> Change</label>
  </div>
  <textarea name="{sid}_note" placeholder="What to change (optional)"></textarea>
</section>""")

page = f"""<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Review: {html.escape(title)}</title>
<style>
:root {{ --ink:#1b2430; --muted:#5b6675; --line:#dde3ea; --brand:#0E7C74; --bg:#f6f8fa; --warn:#9A6B00; }}
* {{ box-sizing:border-box; }}
body {{ margin:0; font:15px/1.55 Inter, "Segoe UI", system-ui, sans-serif; color:var(--ink); background:var(--bg); }}
.wrap {{ max-width:880px; margin:0 auto; padding:28px 18px 120px; }}
.top {{ background:#fff; border:1px solid var(--line); border-radius:14px; padding:22px 24px; }}
.chip {{ display:inline-block; background:#e6f3f2; color:var(--brand); font-weight:600; font-size:12px; padding:3px 10px; border-radius:99px; margin-right:6px; }}
h1 {{ font-size:22px; margin:10px 0 6px; }}
.top ul {{ margin:6px 0 0; padding-left:18px; color:var(--muted); font-size:13.5px; }}
.how {{ margin-top:14px; font-size:13.5px; background:#fff8e6; border:1px solid #f0dfb0; border-radius:10px; padding:10px 14px; }}
section {{ background:#fff; border:1px solid var(--line); border-radius:14px; padding:18px 22px; margin-top:14px; }}
h2 {{ font-size:16px; margin:0 0 8px; color:var(--brand); }}
.body p, .body li {{ margin:4px 0; }}
.opts {{ display:flex; gap:18px; margin-top:10px; font-size:14px; flex-wrap:wrap; }}
.opts label {{ cursor:pointer; }}
textarea {{ width:100%; min-height:44px; margin-top:8px; border:1px solid var(--line); border-radius:8px; padding:8px 10px; font:inherit; font-size:14px; resize:vertical; }}
.q {{ border-top:1px solid var(--line); padding:14px 0 6px; }}
.q:first-of-type {{ border-top:0; padding-top:4px; }}
.qh {{ font-weight:600; }}
.qn {{ display:inline-block; min-width:30px; color:var(--brand); }}
.meta {{ color:var(--muted); font-size:13px; margin-top:2px; }}
.def {{ margin-top:6px; font-size:14px; }}
.mods {{ margin:6px 0 0; font-size:13.5px; color:var(--muted); columns:2; }}
.small {{ color:var(--muted); font-size:13px; }}
.final {{ border:2px solid var(--brand); }}
.bar {{ position:fixed; left:0; right:0; bottom:0; background:#fff; border-top:1px solid var(--line); padding:12px 18px; display:flex; gap:12px; justify-content:center; align-items:center; }}
button {{ background:var(--brand); color:#fff; border:0; border-radius:10px; padding:11px 22px; font:inherit; font-weight:600; cursor:pointer; }}
#status {{ color:var(--muted); font-size:13px; }}
</style></head><body><div class="wrap">
<div class="top">
  <span class="chip">SDLC: T2, Stage 1 Plan</span><span class="chip">Gate: accept intent</span>
  <h1>{html.escape(title)}</h1>
  <div class="small">{md(header_md)}</div>
  <div class="how"><b>How to review:</b> read each part, mark OK or Change, answer the 7 questions, then choose your gate decision at the bottom and press <b>Save my answers</b>. Your typing is kept in this browser if you close the page. Then tell me <b>"intent review saved"</b>.</div>
</div>
{''.join(blocks)}
<section class="final" data-id="gate">
  <h2>Your gate decision</h2>
  <div class="opts">
    <label><input type="radio" name="gate" value="accept"> Accept intent (Stage 2 Design can start)</label>
    <label><input type="radio" name="gate" value="accept_with_changes"> Accept with the changes I wrote</label>
    <label><input type="radio" name="gate" value="redo"> Rewrite and show me again</label>
  </div>
  <textarea name="gate_note" placeholder="Anything else"></textarea>
</section>
</div>
<div class="bar"><button id="save">Save my answers</button><span id="status"></span></div>
<script>
const KEY = {KEY!r};
const fields = () => document.querySelectorAll('input[type=radio], textarea');
function collect() {{
  const d = {{}};
  fields().forEach(f => {{ if (f.type === 'radio') {{ if (f.checked) d[f.name] = f.value; }} else if (f.value.trim()) d[f.name] = f.value; }});
  return d;
}}
function keep() {{ localStorage.setItem(KEY, JSON.stringify(collect())); document.getElementById('status').textContent = 'Kept in this browser'; }}
const saved = JSON.parse(localStorage.getItem(KEY) || '{{}}');
fields().forEach(f => {{
  if (f.type === 'radio') {{ if (saved[f.name] === f.value) f.checked = true; }} else if (saved[f.name]) f.value = saved[f.name];
  f.addEventListener('input', keep); f.addEventListener('change', keep);
}});
document.getElementById('save').onclick = () => {{
  const d = collect(); d._form = KEY; d._saved_at = new Date().toISOString();
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([JSON.stringify(d, null, 2)], {{type:'application/json'}}));
  a.download = {SAVE_NAME!r}; a.click();
  document.getElementById('status').textContent = 'Saved as ' + {SAVE_NAME!r} + ' in Downloads. Now tell Claude: "intent review saved"';
}};
</script></body></html>"""

OUT.write_text(page, encoding="utf-8")
print("wrote", OUT, "sections", len(blocks), "questions", len(re.findall(r'data-id="q\d', page)))
