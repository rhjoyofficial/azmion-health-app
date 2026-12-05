"""Builds sdlc/0001-health-app-build/SPEC-SUMMARY-0001.pdf: the design (spec) in 4 pages for Dr. Moin and Joy.
Page 1 = Bangla summary (Dr. Moin reads Bangla first, his A4 answer); pages 2-4 English: the whole story,
the decisions waiting for Joy, what the Figma file holds. Source = spec.md, spec/09-concerns.md, spec/06-screens.md.
Run: python build/build_spec_summary_pdf.py   then look at build/_check/specsum_*.png
"""
import re
import subprocess
from pathlib import Path

ROOT = Path(r"H:/WORK/AZMION/healthcare-app-2026-12-03")
SD = ROOT / "sdlc" / "0001-health-app-build"
OUT_HTML = SD / "SPEC-SUMMARY-0001.html"
OUT_PDF = SD / "SPEC-SUMMARY-0001.pdf"
CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
FIGMA = "https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp"

conc = (SD / "spec" / "09-concerns.md").read_text(encoding="utf-8")
jq = re.findall(r"^\| (JQ-\d+) \| (.+?) \| (.+?) \| (.+?) \| (.+?) \|$", conc, flags=re.M)
partb = re.findall(r"^\| ((?:C-\d+(?:, C-\d+)?)|Gap \d+) \| (.+?) \| (.+?) \| (.+?) \|$", conc.split("## Part B", 1)[1].split("## Part C", 1)[0], flags=re.M)
scr = (SD / "spec" / "06-screens.md").read_text(encoding="utf-8")
counts = {p: len(re.findall(rf"^\| {p}-\d+ \|", scr, flags=re.M)) for p in ["PA", "DA", "WB", "DC", "AD", "DOC"]}
n_screens = sum(counts.values())
trace = (SD / "spec" / "_trace.md").read_text(encoding="utf-8").splitlines()[0]


def tile(big, small, c=""):
    return f'<div class="tile {c}"><b>{big}</b><span>{small}</span></div>'


def table(head, rows, widths):
    cols = "<colgroup>" + "".join(f'<col style="width:{w}%">' for w in widths) + "</colgroup>"
    th = "".join(f"<th>{h}</th>" for h in head)
    body = "".join("<tr>" + "".join(f"<td>{c}</td>" for c in r) + "</tr>" for r in rows)
    return f"<table>{cols}<tr>{th}</tr>{body}</table>"


CSS = """
@page { size: A4 landscape; margin: 9mm 11mm; }
* { box-sizing: border-box; }
body { font-family: 'Segoe UI', 'Nirmala UI', Arial, sans-serif; font-size: 9.8pt; color: #0F1B2A; margin: 0; line-height: 1.36; }
.bn { font-family: 'Hind Siliguri', 'Nirmala UI', sans-serif; font-size: 10.5pt; line-height: 1.55; }
h1 { font-size: 19pt; margin: 0 0 2px; color: #0E7C74; } h2 { font-size: 12.5pt; margin: 0 0 5px; color: #0E7C74; }
h3 { font-size: 10.5pt; margin: 6px 0 3px; color: #0E7C74; }
.sub { color: #52606d; margin-bottom: 6px; }
.page { page-break-after: always; } .page:last-child { page-break-after: auto; }
.tiles { display: flex; gap: 7px; margin: 6px 0 8px; }
.tile { flex: 1; background: #EEF7F6; border-radius: 6px; padding: 7px 9px; }
.tile b { display: block; font-size: 18pt; line-height: 1.15; color: #0E7C74; } .tile span { font-size: 8.7pt; color: #52606d; }
.tile.ai { background: #F1EEFD; } .tile.ai b { color: #5B47D6; }
.tile.warn { background: #FFF7E6; } .tile.warn b { color: #B45309; }
.cols { display: flex; gap: 9px; margin-bottom: 7px; }
.box { flex: 1; border: 1px solid #d5dde3; border-radius: 6px; padding: 6px 10px; }
.box.good { border-color: #a7d7b3; background: #f3fbf5; } .box.need { border-color: #9fc5e8; background: #f3f8fd; }
.box.warn { border-color: #f3c677; background: #fffaf0; }
.box ul { margin: 0; padding-left: 16px; } .box li { margin: 2px 0; }
table { border-collapse: collapse; width: 100%; font-size: 8.7pt; margin-bottom: 6px; table-layout: fixed; }
th { text-align: left; background: #eef2f4; padding: 3px 6px; border-bottom: 1px solid #cbd5dc; }
td { padding: 3px 6px; border-bottom: 1px solid #edf0f2; vertical-align: top; }
.foot { color: #52606d; font-size: 8.3pt; margin-top: 4px; }
a { color: #0E7C74; }
"""

p1 = f"""<div class="page bn">
<h1>বায়োহেলথ (কাজের নাম): ডিজাইন সারাংশ</h1>
<div class="sub">স্পেক ০০০১ · ধাপ ২ ডিজাইন · ৫ ডিসেম্বর ২০২৬ · শুধু পরীক্ষার ডেটা, কোনো আসল রোগী বা ডাক্তার নয়</div>
<div class="tiles">{tile(n_screens, "স্ক্রিন আঁকা হয়েছে")}{tile(54, "ফিচার ফ্লো, প্রতিটি ধাপসহ")}{tile(165, "চাহিদা, সবগুলো ডিজাইনে আছে")}{tile(167, "ডেটাবেস টেবিল")}{tile(14, "জয়ের সিদ্ধান্ত বাকি", "warn")}</div>
<div class="cols">
<div class="box good"><h3>কী তৈরি হবে</h3><ul>
<li>রোগীর অ্যাপ (Android + iPhone, বাংলা আগে): সাইন আপ, পরিবার, ডাক্তার খোঁজা, তাৎক্ষণিক GP লাইন, ভিডিও/অডিও কনসাল্ট, প্রেসক্রিপশন, ওষুধের রিমাইন্ডার, হেলথ ভল্ট।</li>
<li>ডাক্তারের আলাদা অ্যাপ ও ওয়েব কনসোল: লাইন, কল, প্রেসক্রিপশন লেখা ও সই।</li>
<li>ওয়েবসাইট, অ্যাডমিন প্যানেল (অপারেশন, ফাইন্যান্স, মেডিকেল লিড, কনটেন্ট, রিপোর্ট)।</li>
<li>Bionic পার্ক, ফার্মেসি/ল্যাব/নার্সিং (নমুনা পার্টনার), SSLCommerz স্যান্ডবক্স পেমেন্ট।</li></ul></div>
<div class="box need"><h3>এআই, নিরাপত্তার নিয়ম</h3><ul>
<li>ডাক্তারের সহকারী এআই চুপচাপ শোনে, নোট খসড়া করে; কখনো ওষুধ লেখে না। সম্মতি রেজিস্ট্রেশনে একবার (D1)।</li>
<li>বিপদের লক্ষণ শুনলে আগে জরুরি সাহায্য (৯৯৯, হাসপাতাল) দেখায়।</li>
<li>প্রতিটি এআই কাজের আলাদা সুইচ; প্রতিটি দাম, ফি, সময়সীমা অ্যাডমিন সেটিং।</li>
<li>সব কাজের অডিট লগ; টাকা পূর্ণ টাকায়, ডাবল-এন্ট্রি হিসাবে।</li></ul></div>
</div>
<div class="cols">
<div class="box warn"><h3>ড. মঈন স্যারের কাছে প্রশ্ন (আসল রোগীর আগে, এখন নয়)</h3><ul>
<li>ক্লিনিক্যাল রেকর্ড কত বছর রাখা হবে (ডিফল্ট ৫ বছর)।</li>
<li>লাইভ কনসাল্টে সুপারভাইজার চুপচাপ ঢুকবে না: ঠিক আছে কি না।</li>
<li>জরুরি অ্যাক্সেস সীমিত (৩০ মিনিট, শুধু ডিউটি ডাক্তার): ঠিক আছে কি না।</li>
<li>আসল ব্যবহারের আগে একজন নামধারী মেডিকেল লিড ও দ্বিতীয় চিকিৎসক লাগবে।</li></ul></div>
<div class="box"><h3>এরপর কী</h3><ul>
<li>জয় রিভিউ ফর্মে ১৪টি সিদ্ধান্ত দেবেন, তারপর "accept spec"।</li>
<li>তারপর বিল্ড প্রস্তুতি (ধাপ ৩ক), তারপর কোড: আগে রোগীর অ্যাপ, তারপর ডাক্তারের অ্যাপ।</li>
<li>Figma ফাইলে সব স্ক্রিন, ফ্লো, ডিজাইন সিস্টেম ও কেস স্টাডি দেখা যাবে।</li></ul></div>
</div>
<div class="foot">ছবি: Unsplash / Pexels; ছবির মানুষেরা মডেল, ব্যবহারকারী নন। নাম "বায়োহেলথ" চূড়ান্ত নয়, সেটিং থেকে বদলানো যায়।</div>
</div>"""

p2 = f"""<div class="page">
<h1>Spec 0001: the design in one page</h1>
<div class="sub">SDLC T2 · Stage 2 Design · 5 Dec 2026 · waiting for Joy's "accept spec" · test data only</div>
<div class="tiles">{tile(n_screens, "screens drawn")}{tile(54, "feature flows, every action")}{tile(365, "API endpoints")}{tile(167, "database tables")}{tile(182, "admin settings")}{tile("165/165", "requirements covered")}</div>
<div class="cols">
<div class="box good"><h3>Surfaces</h3>{table(["Surface", "Screens", "Built with"], [
["Patient app (Android + iPhone)", counts["PA"], "Flutter, Bangla first"],
["Doctor app (Android + iPhone)", counts["DA"], "Flutter, English first"],
["Website and patient web", counts["WB"], "React via Inertia"],
["Doctor console", counts["DC"], "React via Inertia"],
["Admin (all staff roles)", counts["AD"], "React via Inertia"],
["Documents (prescription, receipt...)", counts["DOC"], "server PDF + QR verify"]], [50, 15, 35])}</div>
<div class="box need"><h3>Decisions fixed in the design</h3><ul>
<li>One Laravel + PostgreSQL server; LiveKit (self-hosted) for calls and recordings; small Python AI service, fake AI first.</li>
<li>Money in whole taka, double-entry ledger; refunds are new entries; one payout path (doctor asks, finance pays).</li>
<li>Instant queue: each patient offered to one free duty doctor at a time; auto refund after the max wait.</li>
<li>Sign-in: phone code, then PIN or biometric (staff: authenticator or PIN). No passwords.</li>
<li>Append-only audit log with daily seal; consent kept per purpose and version.</li>
<li>Emergency access: duty doctor or supervisor, own case, 30 minutes, reviewed in 1 day.</li></ul></div>
</div>
<div class="cols">
<div class="box"><h3>How it was checked</h3><ul>
<li>{trace.split(": ", 1)[1]}</li>
<li>Fresh-context red team, 3 rounds: 42 findings, each fixed or listed as a concern with an owner.</li></ul></div>
<div class="box warn"><h3>Not in this design</h3><ul>
<li>Deployment and hosting (team, by hand), real patients and doctors, licences, store accounts, prices, the final name.</li></ul></div>
</div>
</div>"""

p3 = f"""<div class="page">
<h2>14 decisions waiting for Joy (on the review form; my recommendation is the default)</h2>
{table(["Id", "Question", "My recommendation", "CR?"], [[a, b, c, e] for a, b, c, d, e in jq], [6, 42, 40, 12])}
</div>"""

p4 = f"""<div class="page">
<h2>Questions for the legal adviser and Dr. Moin (before real patients; the build follows the default)</h2>
{table(["Id", "Concern", "Default in the build", "Owner"], [list(r) for r in partb], [8, 40, 38, 14])}
<h3>The Figma file</h3>
<div>{FIGMA}<br>11 pages: 00 Cover · 01 Case Study · 02 Brand &amp; Logo · 03 Design System · 04 Patient App · 05 Doctor App · 06 Website · 07 Doctor Console · 08 Admin · 09 Documents · 10 Feature Flows.</div>
<div class="foot">Sources: spec.md, spec/01-09, RED-TEAM-0001.md in the private repo rhjoyofficial/azmion-health-app (branch design/0001-spec).</div>
</div>"""

page = ('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Spec 0001 summary</title>'
        f'<style>{CSS}</style></head><body>{p1}{p2}{p3}{p4}</body></html>')
assert "\u2014" not in page, "em dash found"
OUT_HTML.write_text(page, encoding="utf-8")
subprocess.run([CHROME, "--headless", "--disable-gpu", "--no-pdf-header-footer", f"--print-to-pdf={OUT_PDF}", OUT_HTML.as_uri()], check=True, capture_output=True)

import pypdfium2 as pdfium

d = pdfium.PdfDocument(str(OUT_PDF))
chk = ROOT / "build" / "_check"
chk.mkdir(exist_ok=True)
for f in chk.glob("specsum_*.png"):
    f.unlink()
for i in range(len(d)):
    d[i].render(scale=1.25).to_pil().save(chk / f"specsum_{i + 1:02d}.png")
print("pages", len(d), "(expected 4)", "screens", n_screens, counts, "jq", len(jq), "partB", len(partb))
