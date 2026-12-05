"""Builds HEALTH-APP-BEFORE-CODE-CHECKLIST-2026-12-04.html: every step to finish before the first line of code
for the health app (Joy's ask, 4 Dec 2026). A tickable form: checkbox + note per step, kept in the browser,
'Save my answers' downloads a JSON file. Source: the project plan and the audit of 4 Dec.
Step: (id, step, owner, done when, kind)   kind: BLOCK = no code before it, SCREEN = blocks only its own screen,
BESIDE = starts now and runs beside the build.
Run: python -P build/build_before_code_checklist.py
"""
import html, json, pathlib

HERE = pathlib.Path(__file__).resolve().parent
OUT = HERE.parent / "HEALTH-APP-BEFORE-CODE-CHECKLIST-2026-12-04.html"

GROUPS = [
 ("A", "Decisions", [
  ("A1", "Approve the Phase 1 scope: one path on the website, sample data, invite only, 12 work packages. 'On this month' means a private demo for management, not a public launch.", "Joy", "A yes, or the changes marked on page 4 of the project plan.", "BLOCK"),
  ("A2", "The approver agrees to the project plan (the Bangla page is on top).", "Dr. Moin", "A yes, or the changes wanted.", "BLOCK"),
  ("A3", "Family on one phone: is a parent a profile inside the son's or daughter's account, or a linked account of their own? Default in the design: linked profiles, an adult gives own permission.", "Joy", "Default accepted or changed. This one changes the database.", "BLOCK"),
  ("A4", "Sign-up consent: separate ticks, each one logged with its text version (default).", "Joy", "Default accepted or changed.", "SCREEN"),
  ("A5", "Patient identity: phone code plus the doctor's check in the call (default), or also NID?", "Joy", "Default accepted or changed.", "SCREEN"),
  ("A6", "Children: under 18 is a child, the doctor ticks 'adult present' (default).", "Joy, medical lead", "Default accepted, or the medical lead's answer M4.", "SCREEN"),
  ("A7", "Emergency: emergency number and nearest hospital first, doctor second (default). Who keeps the hospital list for Barguna?", "Joy, medical lead", "Default accepted and a keeper named.", "SCREEN"),
  ("A8", "Service area: sign-up open nationwide with Barguna as the pilot (default), or Barguna only?", "Joy", "Default accepted or changed.", "SCREEN"),
  ("A9", "The cut order is accepted: what leaves Phase 1 first if December runs short (page 3 of the plan).", "Joy", "A yes, or a changed order.", "BLOCK"),
 ]),
 ("B", "People", [
  ("B1", "Your own hours for this project in each week of December are fixed and protected from the ERP.", "Joy", "Hours written in the backlog workbook.", "BLOCK"),
  ("B2", "A backend or testing helper is named.", "Joy", "A name, by week 2 of December.", "BESIDE"),
  ("B3", "The hours of the design lead and the Flutter developer are confirmed, and the responsibility table (page 8 of the plan) is agreed with them.", "Joy", "Both said yes to their rows.", "BLOCK"),
  ("B4", "The medical-lead sheet is sent. Questions M1 to M6, M8 and M9 are asked first: they shape Phase 1 screens.", "Joy, medical lead", "Sheet sent; first answers in, or defaults marked 'sample'.", "SCREEN"),
 ]),
 ("C", "Design", [
  ("C1", "The design lead reviews Figma v0.1.", "Design lead", "Comments in the Figma file.", "SCREEN"),
  ("C2", "Figma v0.2 is final for sign-up, consent and booking (the first screens to be built).", "Design lead", "Frames marked 'ready to build', phone-first at 360 px wide.", "SCREEN"),
  ("C3", "The Phase 1 screen list and its roles are agreed: visitor, patient, caregiver, doctor, verification officer, admin.", "Joy, design lead", "One list both work from (it is in the audit, part G1).", "BLOCK"),
  ("C4", "Sample texts exist and are marked 'sample': consent text version 1, danger-sign list, helpline list.", "Claude, then lawyer and medical lead", "Texts in the admin data; real ones replace them before real patients.", "SCREEN"),
 ]),
 ("D", "Technical preparation (still no code)", [
  ("D1", "Data model version 1 on paper: every table, its keys, its rules, its indexes, how long its data is kept.", "Claude, Joy reviews", "Joy can explain every table. Nothing is created in a database yet.", "BLOCK"),
  ("D2", "Status lists: the steps an appointment, a consultation and a prescription can be in, and who may move each one.", "Claude, Joy reviews", "Three small tables, reviewed.", "BLOCK"),
  ("D3", "Who may see and do what: a table of the Phase 1 roles against each screen and each kind of record.", "Claude, Joy reviews", "The table the role tests are written from.", "BLOCK"),
  ("D4", "The list of settings Phase 1 reads (so that no business value is written into code).", "Claude", "A list with a default marked 'sample' for each.", "BLOCK"),
  ("D5", "The code repository: private, in which account, branch rule, commit identity.", "Joy", "Repository exists; only the team can open it.", "BLOCK"),
  ("D6", "The test host: separate from the shared build server, own address, invite only, hidden from search.", "Joy decides where, Claude sets up", "An address that asks for an invitation.", "BLOCK"),
  ("D7", "Versions confirmed against today's documents: Laravel 13, Inertia 3, PHP 8.3 or newer, PostgreSQL, LiveKit.", "Claude", "A short list with version numbers and dates.", "BLOCK"),
  ("D8", "Sample data: doctors, patients, a small medicine list and a rule set, all marked 'sample'.", "Claude, medical lead glances", "Loaded by one command, safe to wipe.", "SCREEN"),
  ("D9", "The 6 journeys of Phase 1 written as test steps, plus the cases for the prescription rule check.", "Claude, Joy reviews", "A tester can follow them without asking.", "SCREEN"),
  ("D10", "The two-phone trial test list: which phones, 20 ring tests each, a weak-network call, pass marks.", "Flutter developer", "One page. The trial itself runs beside the build.", "BESIDE"),
 ]),
 ("E", "Working rhythm", [
  ("E1", "The day of the weekly demo is fixed.", "Joy", "A day and a time.", "BESIDE"),
  ("E2", "One decision log is opened, and the backlog workbook is the only place for status.", "Joy, Claude", "First entries written.", "BESIDE"),
 ]),
 ("F", "Start now: these do not block code, they block real patients", [
  ("F1", "The lawyer and the accountant are named, and adviser sheet version 2 is sent.", "Dr. Moin, Joy", "Sheet sent.", "BESIDE"),
  ("F2", "The operating company is named, and three candidate app names are chosen.", "Dr. Moin and team", "Names written down.", "BESIDE"),
  ("F3", "D-U-N-S number and the Google and Apple organisation accounts are started (after F2).", "Admin, Joy", "Applications filed.", "BESIDE"),
  ("F4", "Budget bands for building and for monthly running.", "Dr. Moin", "Bands given; the cost lines are on page 10 of the plan.", "BESIDE"),
  ("F5", "Quotes asked for a server inside Bangladesh.", "Joy", "At least two quotes.", "BESIDE"),
 ]),
]
LABEL = {"BLOCK": "No code before this", "SCREEN": "Blocks only its own screen", "BESIDE": "Runs beside the build"}

CSS = """
*{box-sizing:border-box}body{font-family:'Segoe UI',Arial,sans-serif;font-size:15px;color:#1f2933;margin:0;background:#f4f7f8;line-height:1.45}
.wrap{max-width:980px;margin:0 auto;padding:22px 18px 60px}h1{color:#0f766e;font-size:25px;margin:0 0 4px}.sub{color:#52606d;margin-bottom:12px}
.bar{position:sticky;top:0;background:#fff;border:1px solid #d5dde3;border-radius:8px;padding:9px 12px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;z-index:5;margin-bottom:12px}
.bar b{color:#0f766e}button{background:#0f766e;color:#fff;border:0;border-radius:6px;padding:8px 14px;font-size:14px;cursor:pointer}button.ghost{background:#fff;color:#0f766e;border:1px solid #0f766e}
h3{color:#0f766e;margin:18px 0 6px;font-size:17px}
.s{background:#fff;border:1px solid #d5dde3;border-radius:8px;padding:10px 12px;margin-bottom:7px;display:grid;grid-template-columns:30px 1fr;gap:4px 8px}
.s.done{background:#f3fbf5;border-color:#a7d7b3}.s input[type=checkbox]{width:20px;height:20px;margin-top:3px;accent-color:#0f766e}
.id{font-weight:700;color:#0f766e;margin-right:6px}.tag{display:inline-block;font-size:12px;font-weight:600;border-radius:4px;padding:0 6px;margin-left:4px;white-space:nowrap}
.tag.BLOCK{background:#fdecec;color:#c62828}.tag.SCREEN{background:#fff4e5;color:#b45309}.tag.BESIDE{background:#eef2f4;color:#52606d}
.meta{color:#52606d;font-size:13.5px;margin-top:2px}.meta b{color:#1f2933}
.note{width:100%;margin-top:5px;border:1px solid #cbd5dc;border-radius:6px;padding:5px 8px;font:inherit;font-size:13.5px}
.key{background:#fff;border:1px solid #d5dde3;border-radius:8px;padding:9px 12px;margin-bottom:6px;font-size:14px}
@media print{.bar button{display:none}.bar{position:static}body{background:#fff}}
"""
JS = """
var KEY='health-app-before-code-2026-12-04';
var st={};try{st=JSON.parse(localStorage.getItem(KEY)||'{}')}catch(e){}
function paint(){var all=document.querySelectorAll('.s'),d=0,b=0,bd=0;
 all.forEach(function(el){var c=el.querySelector('input[type=checkbox]');el.classList.toggle('done',c.checked);if(c.checked)d++;
  if(el.dataset.kind==='BLOCK'){b++;if(c.checked)bd++}});
 document.getElementById('prog').innerHTML='<b>'+d+' of '+all.length+'</b> steps done ('+Math.round(100*d/all.length)+'%) &nbsp;·&nbsp; code blockers: <b>'+bd+' of '+b+'</b>'+(bd===b?' &nbsp; Ready to start code.':'');}
function keep(){document.querySelectorAll('[data-k]').forEach(function(el){st[el.dataset.k]=el.type==='checkbox'?el.checked:el.value});
 localStorage.setItem(KEY,JSON.stringify(st));paint()}
document.querySelectorAll('[data-k]').forEach(function(el){var v=st[el.dataset.k];if(v!==undefined){if(el.type==='checkbox')el.checked=!!v;else el.value=v}
 el.addEventListener('change',keep);el.addEventListener('input',keep)});
document.getElementById('save').onclick=function(){keep();var a=document.createElement('a');
 a.href=URL.createObjectURL(new Blob([JSON.stringify(st,null,1)],{type:'application/json'}));a.download='health-app-before-code-answers-2026-12-04.json';a.click();
 document.getElementById('ok').textContent='Saved to your Downloads folder.'};
document.getElementById('print').onclick=function(){window.print()};
paint();
"""


def e(s):
    return html.escape(s, quote=False)


count = {"BLOCK": 0, "SCREEN": 0, "BESIDE": 0}
ids = []
body = ['<div class="wrap"><h1>Health app: everything to finish before the first line of code</h1>',
        '<div class="sub">Prepared 4 December 2026 from the project plan and the audit. Tick a step when it is done; a note is optional. '
        'Your ticks are kept in this browser. "Save my answers" makes a file you can send back.</div>',
        '<div class="bar"><span id="prog"></span><button id="save">Save my answers</button><button id="print" class="ghost">Print</button><span id="ok"></span></div>',
        '<div class="key"><span class="tag BLOCK">No code before this</span> must be done first. '
        '<span class="tag SCREEN">Blocks only its own screen</span> the backend can start; that one screen waits. '
        '<span class="tag BESIDE">Runs beside the build</span> start it now, it does not hold the code.</div>']
for gid, title, steps in GROUPS:
    body.append(f"<h3>{gid}. {e(title)} ({len(steps)})</h3>")
    for sid, step, owner, done, kind in steps:
        ids.append(sid)
        count[kind] += 1
        body.append(f'<div class="s" data-kind="{kind}"><input type="checkbox" data-k="{sid}"><div><span class="id">{sid}</span>{e(step)}'
                    f'<span class="tag {kind}">{LABEL[kind]}</span>'
                    f'<div class="meta"><b>Who:</b> {e(owner)} &nbsp;·&nbsp; <b>Done when:</b> {e(done)}</div>'
                    f'<input class="note" data-k="{sid}_note" placeholder="Note (optional)"></div></div>')
body.append("</div>")
page = ('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        f'<title>Health app: before code</title><style>{CSS}</style></head><body>{"".join(body)}<script>{JS}</script></body></html>')
assert len(ids) == len(set(ids)), "duplicate id"
assert "—" not in page, "em dash found"
OUT.write_text(page, encoding="utf-8")
(HERE / "_check" / "before_code_counts.json").write_text(json.dumps({**count, "total": len(ids)}), encoding="utf-8")
print(count, "total", len(ids), "->", OUT.name)
