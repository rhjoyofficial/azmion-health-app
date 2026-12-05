"""Builds HEALTH-APP-PLAN-2026-12-03.pdf: the product and technology plan for the approver (Dr. Moin).
Page 0 = one-page Bangla summary (his answer A4), then 8 English pages: whole story, the 5 thesis sections,
technology decision, risks. Sources: 00-SOURCE-INPUT, ANSWERS-2026-12-03.md, research R1-R5.
Run: python build/build_plan_pdf.py   then look at build/_check/plan_*.png
"""
import os, subprocess, pathlib

HERE = pathlib.Path(r"H:\WORK\AZMION\healthcare-app-2026-12-03")
OUT_HTML = HERE / "HEALTH-APP-PLAN-2026-12-03.html"
OUT_PDF = HERE / "HEALTH-APP-PLAN-2026-12-03.pdf"
CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"


def dot(c):
    return f'<span class="dot {c}"></span>'


def tile(big, small, color=""):
    return f'<div class="tile {color}"><b>{big}</b><span>{small}</span></div>'


def ul(items, cls=""):
    return f'<ul class="{cls}">' + "".join(f"<li>{i}</li>" for i in items) + "</ul>"


def table(head, rows, widths=None):
    cols = ""
    if widths:
        cols = "<colgroup>" + "".join(f'<col style="width:{w}%">' for w in widths) + "</colgroup>"
    th = "".join(f"<th>{h}</th>" for h in head)
    body = "".join("<tr>" + "".join(f"<td>{c}</td>" for c in r) + "</tr>" for r in rows)
    return f"<table>{cols}<tr>{th}</tr>{body}</table>"


CSS = """
@page { size: A4 landscape; margin: 9mm 11mm; }
* { box-sizing: border-box; }
body { font-family: 'Segoe UI', Arial, sans-serif; font-size: 9.7pt; color: #1f2933; margin: 0; line-height: 1.34; }
h1 { font-size: 19pt; margin: 0 0 2px; color: #0f766e; }
h2 { font-size: 12.5pt; margin: 0 0 5px; color: #0f766e; }
h3 { font-size: 10.5pt; margin: 7px 0 3px; color: #0f766e; }
.sub { color: #52606d; margin-bottom: 6px; }
.page { page-break-after: always; }
.page:last-child { page-break-after: auto; }
.tiles { display: flex; gap: 7px; margin: 6px 0 8px; }
.tile { flex: 1; background: #f0f7f6; border-radius: 6px; padding: 7px 9px; }
.tile b { display: block; font-size: 18pt; line-height: 1.15; color: #0f766e; }
.tile span { font-size: 8.7pt; color: #52606d; }
.tile.warn { background: #fff7e6; } .tile.warn b { color: #b45309; }
.cols { display: flex; gap: 9px; margin-bottom: 7px; }
.box { flex: 1; border: 1px solid #d5dde3; border-radius: 6px; padding: 6px 10px; }
.box.warn { border-color: #f3c677; background: #fffaf0; }
.box.need { border-color: #9fc5e8; background: #f3f8fd; }
.box.good { border-color: #a7d7b3; background: #f3fbf5; }
.box ul, .box ol { margin: 0; padding-left: 16px; }
.box li { margin: 2px 0; }
ul.plain { list-style: none; padding-left: 0 !important; }
table { border-collapse: collapse; width: 100%; font-size: 8.8pt; margin-bottom: 6px; table-layout: fixed; }
th { text-align: left; background: #eef2f4; padding: 3px 6px; border-bottom: 1px solid #cbd5dc; vertical-align: bottom; }
td { padding: 3px 6px; border-bottom: 1px solid #edf0f2; vertical-align: top; }
.dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: 5px; vertical-align: middle; }
.dot.g { background: #2f9e44; } .dot.a { background: #e8a317; } .dot.r { background: #d64545; } .dot.b { background: #3b82c4; }
.legend { font-size: 8.4pt; color: #52606d; margin-top: 3px; }
.small { font-size: 8.5pt; color: #52606d; }
span.need { color: #1d5fa8; font-weight: 600; }
.roomy { font-size: 10.4pt; } .roomy table { font-size: 9.5pt; } .roomy .step { font-size: 9.3pt; } .roomy .small { font-size: 9pt; }
.pg { float: right; font-size: 8.4pt; color: #7b8794; font-weight: 400; }
.flow { display: flex; gap: 5px; margin: 4px 0 7px; }
.step { flex: 1; background: #f0f7f6; border-radius: 6px; padding: 5px 7px; font-size: 8.7pt; }
.step b { color: #0f766e; display: block; }
.bn { font-family: 'Segoe UI', 'Noto Sans Bengali', 'Hind Siliguri', sans-serif; font-size: 10.6pt; line-height: 1.5; }
.bn h1 { font-size: 18pt; } .bn h2 { font-size: 12.5pt; } .bn .tile span { font-size: 9.4pt; } .bn .sub { font-size: 9.8pt; }
.bn .box li { margin: 2.5px 0; }
"""

# ------------------------------------------------------------------ page 0: Bangla summary
p0 = f"""
<div class="page bn">
<h1>হেলথ অ্যাপ (কাজের নাম: BioHealth): এক পাতায় পুরো পরিকল্পনা</h1>
<div class="sub">তারিখ 3 ডিসেম্বর 2026। অনুমোদন করবেন: Dr. Chowdhury Md Moin। কারিগরি দায়িত্ব: Joy। এখন পরিকল্পনার ধাপ, কোনো কোড লেখা হয়নি। বিস্তারিত পরের 9 পাতায় ইংরেজিতে।</div>
<div class="tiles">
{tile("3", "জায়গায় চলবে: ওয়েবসাইট, Android, iPhone")}
{tile("2", "টি AI: ডাক্তারের সহকারী এবং রোগীর সহায়ক")}
{tile("ডিসেম্বর", "ধাপ 1: ওয়েবসাইট, নমুনা ডেটা দিয়ে (প্রস্তাব)", "warn")}
{tile("বরগুনা", "প্রথম এলাকা, বরিশাল বিভাগ")}
{tile("5 বছর", "রেকর্ড নিজস্ব ভল্টে থাকবে, তারপর নিজে থেকে মুছে যাবে")}
</div>
<div class="cols">
<div class="box"><h2>কী বানানো হচ্ছে</h2>{ul([
"রোগী ঘরে বসে BMDC নিবন্ধিত ডাক্তারের সঙ্গে ভিডিও বা অডিও কলে কথা বলবেন। আগে সময় ঠিক করে (অ্যাপয়েন্টমেন্ট), পরে তাৎক্ষণিক কল।",
"ডাক্তার অ্যাপের ভেতরেই প্রেসক্রিপশন লিখবেন। রোগীর সব রিপোর্ট ও প্রেসক্রিপশন এক জায়গায় থাকবে, পরিবারের সদস্যদের জন্যও।",
"<b>ডাক্তারের AI সহকারী:</b> কলের আগে রোগীর কাগজপত্রের সারাংশ, কলের সময় কথা লিখে রাখা, কলের পরে নোট ও প্রেসক্রিপশনের খসড়া। সই করবেন শুধু ডাক্তার।",
"<b>রোগীর AI সহায়ক:</b> সাধারণ স্বাস্থ্য তথ্য, কোন ধরনের ডাক্তার দেখাবেন, নিজের রিপোর্টের তথ্য খুঁজে দেওয়া, ওষুধ খাওয়ার সময় মনে করানো। চিকিৎসার পরামর্শ দেবেন শুধু ডাক্তার।",
"পরের ধাপে: ওষুধ অর্ডার, বাসা থেকে নমুনা সংগ্রহ, প্যাকেজ, Bionic ও Bor de Guna ক্রেতাদের জন্য সুবিধা।",
])}</div>
<div class="box good"><h2>যে সিদ্ধান্ত হয়ে গেছে</h2>{ul([
"মোবাইল অ্যাপ Flutter দিয়ে (এক কোড থেকে Android ও iPhone)। সার্ভার Laravel ও PostgreSQL। ওয়েবসাইট ও ডাক্তারের প্যানেল React দিয়ে।",
"আগে ওয়েবসাইট, তারপর Android ও iPhone।",
"প্রথমে নমুনা (dummy) ডেটা দিয়ে পুরো পরীক্ষা, তারপর আসল ডাক্তার ও রোগী।",
"ফি, সময়, বিভাগ, ছাড়: সব সংখ্যা অ্যাডমিন প্যানেলের সেটিং। অনুমোদিত ব্যক্তি বসাবেন, কোডে কোনো সংখ্যা বাঁধা থাকবে না।",
"পেমেন্ট: SSLCommerz দিয়ে bKash, Nagad, Rocket ও কার্ড।",
"লাইসেন্স ও আইনি কাগজপত্র কোম্পানি দেখবে। আইনজীবী ও হিসাবরক্ষকের জন্য 36 টি প্রশ্নের আলাদা ফাইল তৈরি আছে।",
"মেডিক্যাল লিড: Dr. Newton (Sangram, Patharghata branch)।",
])}</div>
</div>
<div class="cols">
<div class="box need"><h2>আপনার কাছ থেকে যা দরকার</h2><ol>
<li>এই পরিকল্পনায় অনুমোদন, অথবা যা বদলাতে চান।</li>
<li>ধাপ 1 (এই মাসে) এর পরিধি ঠিক আছে কি না (পাতা 9)।</li>
<li>ভিডিও কলের প্রযুক্তি বেছে নিতে দুই ফোনে ছোট পরীক্ষার অনুমতি: LiveKit (নিজেদের সার্ভারে) বনাম Agora (পাতা 8)।</li>
<li>অ্যাপের জন্য 3 টি সম্ভাব্য নাম।</li>
<li>আইনজীবী ও হিসাবরক্ষকের নাম, যাতে প্রশ্নপত্র পাঠানো যায়।</li>
<li>বাজেটের সীমা (তৈরি এবং মাসিক খরচ), ধাপগুলো দেখে।</li>
</ol></div>
<div class="box warn"><h2>তিনটি বড় ঝুঁকি</h2>{ul([
"রোগী টাকা দিলেন কিন্তু ডাক্তার এলেন না: বাজারের সবচেয়ে বড় অভিযোগ। সমাধান: সত্যিকারের সময়সূচি, নিজে থেকে টাকা ফেরত।",
"বন্ধ থাকা ফোনে কল না বাজা (Xiaomi, Realme, Vivo, Oppo ফোনে বেশি হয়)। সমাধান: আগে পরীক্ষা, সঙ্গে SMS ও সাধারণ ফোন কল।",
"বাংলা ও ইংরেজি মেশানো কথা AI কতটা ঠিক লিখতে পারে তা এখনো প্রমাণিত নয়। সমাধান: কোনো প্রতিশ্রুতির আগে 10 টি নমুনা কলে পরীক্ষা।",
])}</div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 1: whole story
p1 = f"""
<div class="page">
<h1>Health app (working name: BioHealth): product and technology plan <span class="pg">page 2 of 10</span></h1>
<div class="sub">For approval by Dr. Chowdhury Md Moin. Prepared 3 Dec 2026 from the company's notes, Joy's answers to 54 questions, 4 desk research reports and the BMDC Telemedicine Guidelines (July 2020, read in full). Stage: plan only, no code written. Nothing here was tested on a device yet. Amounts in BDT.</div>
<div class="tiles">
{tile("3", "surfaces on one backend: website, Android, iPhone")}
{tile("2", "AIs: the doctor's assistant and the patient's helper")}
{tile("Dec", "Phase 1 this month: website on sample data (proposed, page 9)", "warn")}
{tile("Barguna", "first service area, Barisal division")}
{tile("0", "business numbers fixed in code: every fee, hour and rule is an admin setting")}
{tile("92%", "of phone web traffic in Bangladesh is Android (research)")}
</div>
<div class="cols">
<div class="box"><h2>The product in five lines</h2>{ul([
"<b>Care:</b> video or audio consultation with BMDC-registered doctors. Appointments first, on-demand GP calls second.",
"<b>Records:</b> one health record per person, with family profiles; reports and old prescriptions can be added at any time, before, during or after a call.",
"<b>Doctor's AI assistant:</b> a brief before the call, listening during it, draft note and prescription after it. The doctor signs everything.",
"<b>Patient's AI helper:</b> general health information, finding the right doctor, the patient's own report values, medicine reminders. Advice comes from a doctor.",
"<b>Later:</b> partner pharmacies, home sample collection, prepaid packages, benefits for Bionic and Bor de Guna customers.",
])}</div>
<div class="box good"><h2>Decided (from Joy's answers)</h2>{ul([
dot("g") + "Phone apps in Flutter, backend in Laravel on PostgreSQL, website and doctor console in React",
dot("g") + "Website first, then Android and iPhone from one codebase; Android never waits for iPhone",
dot("g") + "Full test on sample data first, then real doctors and patients",
dot("g") + "All prices, hours, specialities and rules are settings filled in by an authorised person",
dot("g") + "Payments through SSLCommerz (bKash, Nagad, Rocket, cards); prepaid packages, no auto-renewal",
dot("g") + "Calls recorded and kept 5 years in the company's own storage, then deleted automatically",
dot("g") + "Servers: company server while building; a server inside Bangladesh before real patients",
dot("g") + "Licences and legal papers are handled by the company; a 36-question sheet for the lawyer and accountant is ready",
], "plain")}</div>
</div>
<div class="cols">
<div class="box need"><h2>Needs your decision</h2><ol>
<li>Approve this plan, or mark what to change.</li>
<li>Phase 1 scope for December (page 9): website on sample data. Phone apps cannot reach the stores this month.</li>
<li>Allow a short two-phone trial to choose the call technology: LiveKit on our own server, or Agora (page 8).</li>
<li>Three candidate names for the app.</li>
<li>Name the lawyer and the accountant who receive the question sheet.</li>
<li>Budget bands for building and for monthly running, after reading the phases.</li>
</ol></div>
<div class="box warn"><h2>What can hurt us most (page 10 has the full list)</h2>{ul([
dot("r") + "The patient pays and the doctor does not come: the top complaint against today's apps",
dot("r") + "The call does not ring on a closed phone: about half of local phones are brands that stop background apps",
dot("r") + "Bangla mixed with English speech: no published accuracy exists, so the AI is tested before anything is promised",
dot("a") + "The lead engineer also runs the ERP: the health app needs its own team before real patients",
], "plain")}</div>
</div>
<div class="legend">{dot("g")}decided or supported {dot("a")}needs care {dot("r")}can stop the product {dot("b")}needs a decision. Research facts are from public sources read on 3 Dec 2026; legal points are leads for the lawyer, not advice.</div>
</div>
"""

# ------------------------------------------------------------------ page 2: thesis
p2 = f"""
<div class="page roomy">
<h2>1. The thesis: why today's telemedicine apps stop growing, and what we do differently <span class="pg">page 3 of 10</span></h2>
<div class="cols">
<div class="box warn"><h2>Where the first generation fails (from user reviews of 5 local apps)</h2>{ul([
"<b>Paid, then no doctor.</b> The most repeated complaint.",
"<b>Slow refunds</b> and support that cannot be reached.",
"<b>Calls drop</b> and the consultation is lost.",
"<b>Paying again to show a report</b> to the same doctor; limits on report uploads.",
"<b>The doctor starts blind:</b> a short call, no history, papers held up to the camera.",
"<b>Nothing after the call:</b> no follow-up, no reminder, no reason to return.",
])}<div class="small">They work as video-call directories. Trust and repeat use stay low.</div></div>
<div class="box good"><h2>Our core idea: three promises the system keeps</h2>{ul([
"<b>The doctor is prepared.</b> Before the call the AI reads the patient's papers and history and shows the doctor a short brief: abnormal values, long-term illnesses, current medicines.",
"<b>The doctor really comes, or the money returns at once.</b> Honest hours, another doctor tried automatically, automatic refund, audio fallback when the network is weak.",
"<b>The consultation does not end with the call.</b> The doctor finishes in an after-call workspace; the patient shows reports to the same doctor free; reminders follow.",
])}<div class="small">Plus one thing no competitor has: customers of Bionic and Bor de Guna already trust the brand and have a reason to try and to return.</div></div>
</div>
<h3>Four claims we test with real doctors and patients (each can fail; pass marks are proposals for the medical lead and management to set)</h3>
{table(["", "Claim", "How we measure it", "Proposed pass mark"], [
["H1", "A pre-visit brief lets the doctor reach the right question faster.", "Doctor marks each brief useful or not; time from call start to signed prescription, with and without the brief.", "Useful in 7 of 10 calls; time down by one fifth"],
["H2", "AI drafts save the doctor's time without lowering accuracy.", "Share of the draft the doctor changes before signing; minutes spent on the note; errors found in spot checks.", "Under one quarter changed; no rise in errors"],
["H3", "Reliability brings patients back more than low price does.", "Share of patients who book again within 30 days; doctor-on-time rate; refund time.", "1 in 3 books again; refund inside 10 minutes"],
["H4", "Shop customers become health app users when offered a benefit.", "Share of Bionic and Bor de Guna customers who open an account within 60 days of the offer.", "5 in 100"],
], [4, 34, 40, 22])}
<div class="small">Published time savings from similar AI note tools abroad are modest, so H2 is tested honestly before it is sold. The pilot runs in Barguna with the company's own doctors.</div>
<div class="cols" style="margin-top:7px">
<div class="box"><h2>Why it is hard to copy</h2>{ul([
"<b>The record grows with every visit.</b> Papers turned into a timeline are a reason to stay; a patient who leaves loses the history.",
"<b>Our own corrected notes.</b> Every draft a doctor corrects is Bangla medical language we hold, and it makes the next draft better.",
"<b>The shop customers.</b> A channel to families that competitors must buy with advertising.",
"<b>Reliability as the product.</b> Honest hours and instant refunds need discipline in operations, not only software.",
])}</div>
<div class="box need"><h2>Phone plus clinic: a choice that shapes the product</h2>{ul([
"Under the BMDC guideline a doctor who has met the patient only by video may prescribe the common list and refill earlier medicines.",
"Starting long-term medicines (blood pressure, diabetes, thyroid) needs an earlier in-person visit with the same doctor within 6 weeks (5.6.2, List B-1).",
"So a phone-only app serves long-term patients poorly. With partner clinics the first visit is in person and the follow-ups are in the app.",
"Joy's answer: phone plus partner clinics, once the medical lead and the lawyer confirm this reading.",
])}</div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 3: workflow
p3 = f"""
<div class="page roomy">
<h2>2. The workflow: before, during and after the call <span class="pg">page 4 of 10</span></h2>
{table(["", "Before the call", "During the call", "After the call"], [
["<b>Patient's trouble today</b>", "Cannot describe the problem in writing; old papers are photos in a phone; a son or daughter books for a parent.", "Weak network; holds reports up to the camera; forgets what the doctor said.", "Prescription hard to read; pays again to show test results; forgets doses."],
["<b>Doctor's trouble today</b>", "20 or more remote patients a day, each one unknown; no time to read papers.", "Types while listening; misses a detail; cannot see the report clearly.", "Complex cases need more minutes than the call allows; notes are left unfinished."],
["<b>What we build</b>", "Bangla voice note for symptoms; photo upload of reports and old prescriptions; explicit consent step at booking; AI brief for the doctor.", "Shared view of a report that both sides can mark; automatic drop to audio on a weak network; AI writes the conversation down; doctor-only prompts (later phase).", "After-call workspace with AI drafts; signed prescription with medicine names in capitals and directions in Bangla or English; dose reminders; free report follow-up."],
], [12, 29, 29, 30])}
<h3>After-call completion: when the doctor needs 10 to 15 minutes more</h3>
<div class="flow">
<div class="step"><b>1. Call ends</b>Patient sees: "Your doctor is finishing your prescription."</div>
<div class="step"><b>2. Workspace stays open</b>Draft note, draft prescription, reports and the transcript side by side.</div>
<div class="step"><b>3. Doctor checks and signs</b>Diagnosis is required before any medicine can be added.</div>
<div class="step"><b>4. Patient is told</b>App notice and SMS; the prescription can always be downloaded.</div>
<div class="step"><b>5. Time limit</b>If not signed inside the set time, the duty supervisor is alerted.</div>
<div class="step"><b>6. Paused, not closed</b>If tests are needed, the same consultation reopens free when reports arrive.</div>
</div>
<h3>Five features that set the product apart</h3>
{table(["", "Feature", "What it does", "Why it matters here"], [
["1", "Paper to timeline", "A photo of a handwritten prescription or a lab report becomes a dated list of medicines and values. The doctor confirms what the AI read.", "Most patients carry a bag of papers, not a record."],
["2", "Speak your problem", "The patient records a Bangla voice note before booking. The doctor gets a short written summary and can play the original.", "Many patients cannot type their symptoms."],
["3", "Caregiver mode", "A family member books, pays and joins the call from another city as a named adult.", "Children and elderly parents are the real patients; the rule for children needs an identified adult."],
["4", "Low-network mode", "The call falls to audio by itself; report pictures appear as cards on both screens; the consultation is never lost.", "Rural and semi-urban connections."],
["5", "Paused consultation", "Upload the test result and the same doctor reviews it inside the free window, one tap from the upload.", "Removes the most resented second payment. The BMDC guideline (5.5.1) treats it as the same consultation."],
], [3, 15, 47, 35])}
</div>
"""

# ------------------------------------------------------------------ page 4: AI
p4 = f"""
<div class="page roomy">
<h2>3. The two AIs and how they are kept safe <span class="pg">page 5 of 10</span></h2>
<div class="cols">
<div class="box good"><h2>Doctor's assistant (the doctor signs everything)</h2>{ul([
"<b>Before:</b> reads new uploads and the history; shows a short brief.",
"<b>During:</b> listens and writes the conversation down in Bangla and English. Doctor-only prompts (a question not yet asked, an allergy, a drug interaction) come in a later phase.",
"<b>After:</b> drafts the note, the prescription, lab orders and plain-Bangla instructions for the patient.",
"The BMDC guideline (7.4) allows AI to 'assist and support' the doctor; the final prescription and advice go out from the doctor.",
])}</div>
<div class="box"><h2>Patient's helper (information, not treatment)</h2>{ul([
dot("g") + "<b>Alone:</b> general health knowledge; which kind of doctor; how to use the app; the patient's own report values with the normal range printed on that report; what a prescribed medicine is for in general; dose alarms; helpline numbers",
dot("b") + "<b>Hands to a doctor:</b> any question about this patient's own treatment. The AI prepares it; a duty doctor answers by text in his or her own name. First one free; the fee is a setting",
dot("r") + "<b>Never:</b> names a medicine to take, says start, stop or change a dose, or gives a diagnosis",
dot("a") + "<b>Danger signs</b> (chest pain, breathing trouble, heavy bleeding and others): warning first, one button to a doctor, helpline numbers. The list belongs to the medical lead",
], "plain")}</div>
</div>
<h3>How a consultation becomes a signed note</h3>
<div class="flow">
<div class="step"><b>1. Separate sound</b>Doctor and patient arrive on separate audio tracks, so the system always knows who spoke.</div>
<div class="step"><b>2. Speech to text</b>Bangla with English medical words. Service chosen by test, and replaceable.</div>
<div class="step"><b>3. Structure</b>Symptoms, duration, history, medicines mentioned.</div>
<div class="step"><b>4. Checks</b>Allergies and interactions from a medicine database, never from the AI's memory.</div>
<div class="step"><b>5. Drafts</b>Note, prescription, lab orders, patient instructions.</div>
<div class="step"><b>6. Doctor's screen</b>Every line links to the sentence it came from. Unsure words are marked. Nothing leaves unsigned.</div>
</div>
{table(["", "Hard part", "Our answer"], [
[dot("r"), "Bangla mixed with English, regional speech, noisy homes. No vendor publishes accuracy for mixed Bangla and English.", "Test first: 10 acted consultations through the candidate services, scored by the medical lead. AI enters as drafts for a few pilot doctors."],
[dot("r"), "Real patient speech is not to be processed by an AI company outside Bangladesh (management decision).", "Build and test with made-up consultations on any service. Before real patients, an AI that runs on our own server is needed; its Bangla accuracy is unproven, so the test includes one such model."],
[dot("a"), "Handwriting and poor phone photos of reports.", "The AI shows what it read with a confidence mark; the doctor or patient confirms before it enters the record."],
[dot("a"), "The AI states something nobody said.", "A line with no source sentence or record entry is not shown. Medicine facts come only from the database."],
[dot("a"), "The doctor signs without reading.", "Diagnosis and each medicine must be confirmed one by one; random signed notes are reviewed; the share of text changed is measured per doctor."],
], [3, 42, 55])}
<div class="small">Recording: audio and video are kept in the company's own storage for 5 years (a setting), then deleted automatically. The transcript stays linked to the note. A patient's request for a recording older than 7 days is handled by an authorised officer in the admin panel.</div>
</div>
"""

# ------------------------------------------------------------------ page 5: Bionic + money
p5 = f"""
<div class="page roomy">
<h2>4. The link with Bionic and Bor de Guna, and how money moves <span class="pg">page 6 of 10</span></h2>
<div class="cols">
<div class="box good"><h2>From shop to health app: benefits flow one way</h2>{ul([
"The shop tells the health app only a customer's <b>benefit level</b>, matched by phone number, after the customer agrees.",
"Levels come from shop spending in a recent period. The period and the amounts are settings.",
"Benefits: consultation discount, one free follow-up, a priority slot, more record storage. Each value is a setting.",
"A shop order can carry a message: 'Your health account benefit is ready.'",
])}</div>
<div class="box warn"><h2>The wall that protects the brand</h2>{ul([
"Health data never goes to the shop, to marketing or to advertising tools. No ad tracking code inside the health app.",
"Nothing in the app or in a message says or suggests that a food product treats an illness.",
"The service is advertised, not individual doctors. The wording of benefits is on the lawyer's sheet.",
])}</div>
</div>
<h3>Money: the system holds the rules, management holds the numbers</h3>
{table(["Setting in the admin panel", "What it controls", "Market today, for reference (public pages, 3 Dec 2026)"], [
["Consultation fee, per doctor or speciality", "What the patient pays for an appointment or an on-demand call", "On-demand GP from BDT 50; specialists up to about BDT 1,260"],
["Platform service fee", "The company's share of a specialist's fee", "Not published by competitors"],
["Duty doctor shift rate", "Pay for doctors who guarantee the on-demand hours", "The largest monthly cost of the service"],
["Doctor-reviewed chat fee", "The text answer from a duty doctor; first one free", "No direct comparison found"],
["Packages: 3, 6, 12 months prepaid", "Family or single plans; no automatic renewal because bKash asks for the PIN on every payment", "Monthly plans from BDT 99 to 500"],
["No-show rule", "Try another doctor after a set number of minutes, then refund automatically", "Competitors: manual refunds, the second biggest complaint"],
["Refund route and time", "To the in-app balance at once; back to bKash or card on request", ""],
["Free report follow-up window", "Days in which the same doctor reviews test results at no charge", "Competitors charge again"],
], [27, 43, 30])}
<div class="cols">
<div class="box"><h2>What one consultation costs the company</h2>
Fee, minus the doctor's share, minus the payment charge (about 2.5% reported for the gateway), minus call minutes, minus text messages (BDT 0.28 to 0.64 each), minus AI use. The dashboard shows this per consultation from the first day, so prices are set on real figures.</div>
<div class="box"><h2>When the system suggests the next step</h2>{ul([
"After a prescription: order the medicines (later phase); the patient stays free to use any pharmacy.",
"After a lab order: book home sample collection (later phase).",
"After a long-term diagnosis: a follow-up package.",
"After a missed follow-up date: a reminder.",
])}</div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 6: technology
p6 = f"""
<div class="page roomy">
<h2>Technology decision: what we build with, and why <span class="pg">page 7 of 10</span></h2>
{table(["", "Part", "Choice", "Why"], [
[dot("g"), "Phone apps", "Flutter: one codebase for Android and iPhone", "A developer with about 4 years of Flutter is on the team. Official LiveKit package for Flutter. The most used incoming-call package is on Flutter."],
[dot("g"), "Backend", "Laravel (PHP) on PostgreSQL, one application split into clear modules", "It is the company's production stack: faster to build, easier to staff and maintain."],
[dot("g"), "Website, doctor console, admin panel", "React pages served by the same Laravel application; public pages rendered on the server so search engines can read them", "The pattern the ERP already uses. One deployment, one login system."],
[dot("g"), "Link between apps and server", "A versioned API with a published description from which the Flutter code is generated", "The app and the server cannot drift apart silently."],
[dot("a"), "Video and audio calls", "LiveKit on our own server (recommended) or Agora: the two-phone trial decides (page 8)", "Only a call system we can host ourselves fits three decisions already made: server in Bangladesh, recordings in our own storage, no processing abroad."],
[dot("g"), "Live updates (queue, doctor online, chat)", "Laravel Reverb", "Already running in the ERP."],
[dot("g"), "Payments", "SSLCommerz first; direct bKash and Nagad later for lower fees", "One contract brings all local methods."],
[dot("g"), "Health records", "Shaped on the national standard (the health directorate's FHIR guide, 'Bangladesh Core')", "Hospitals, labs and government systems can be connected later without redesign."],
[dot("a"), "AI", "A small separate service; speech and language models can be replaced without touching the rest", "The best Bangla service is not yet known, and the rule on processing abroad may change the choice."],
[dot("a"), "Hosting", "Company server while building; a data centre in Bangladesh before real patients", "No ready-made managed database service was found in Bangladesh, so we run and back up the database ourselves, with restore tested."],
[dot("g"), "Reaching the patient", "App notice, with SMS or WhatsApp as second route, and an ordinary phone call as last route for an incoming consultation", "About half of local phones are Xiaomi, Vivo, Oppo or Realme, which stop background apps."],
], [3, 17, 38, 42])}
<div class="cols">
<div class="box good"><h2>Built to last</h2>{ul([
"Every business value is a setting with a history of who changed it and when.",
"Prescription rules (which medicine in which kind of consultation, blocked medicines) are data owned by the medical lead, not code.",
"Each role sees only its own screens: patient, doctor, duty supervisor, support, finance, admin. Every sensitive action is logged.",
"Consent is recorded per patient and per consultation, with date and time.",
"Modules are separate (care, records, prescriptions, payments, AI), so pharmacy and lab plug in later.",
])}</div>
<div class="box"><h2>When it grows ten times</h2>{ul([
"<b>Calls:</b> add call servers; nothing else changes.",
"<b>Database:</b> a second read-only copy for reports and dashboards.",
"<b>Recordings:</b> my estimate is 40 to 70 MB for a 10-minute video consultation, so 1,000 consultations a month need roughly 2.4 to 4.2 TB over 5 years. An audio-only setting cuts this to about one twentieth.",
"<b>Slow work</b> (AI, documents, messages) runs in queues, so the app stays fast.",
])}</div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 7: LiveKit vs Agora + trial
p7 = f"""
<div class="page roomy">
<h2>The call technology: LiveKit or Agora, and the trial that decides <span class="pg">page 8 of 10</span></h2>
{table(["Question", "LiveKit", "Agora", "Checked?"], [
["Can the call servers run on our own machine, and later inside Bangladesh?", dot("g") + "Yes. Open source; the same software runs on our server or on their cloud.", dot("r") + "No option found. Agora's documents say sound and video pass through Agora's servers.", "Official documents, 3 Dec 2026"],
["Can our AI join the call on the server and hear each speaker separately?", dot("g") + "Yes, built in.", dot("a") + "Through extra services or its Linux server kit.", "Official documents"],
["Recording into our own storage for 5 years", dot("g") + "Yes, with its own recording component on our server.", dot("a") + "A recording tool can run on our Linux server; the call itself still passes through Agora.", "Official documents"],
["Price", dot("g") + "Own server: server cost only. Their cloud: about USD 1 per 1,000 participant-minutes (my estimate from the price list).", dot("a") + "USD 3.99 per 1,000 minutes for HD video, USD 0.99 for audio; 10,000 minutes free each month.", "Price pages"],
["Behaviour on weak Bangladeshi mobile networks", dot("a") + "Not known.", dot("a") + "Not known. The Flutter developer reports good experience.", "Nothing measured: the trial answers this"],
["Works with Flutter and Laravel", dot("g") + "Official Flutter package. For Laravel a community package; the access pass is a standard signed token.", dot("g") + "Flutter package exists; server tools available.", "Flutter: checked. Laravel side: likely"],
["Who runs it day to day", dot("a") + "We do: servers, certificates, a relay for strict networks.", dot("g") + "Agora does.", ""],
], [26, 30, 30, 14])}
<div class="cols">
<div class="box need"><h2>My recommendation</h2>{ul([
"<b>LiveKit as the main choice</b>, because the server location, the 5-year recordings and the no-processing-abroad decision all need a system we host ourselves.",
"<b>Agora stays in the trial</b> as the comparison. If it is clearly better on local networks, management can weigh that against the hosting rule.",
"The app talks to the call system through one small layer of our own, so changing the provider later is a small job, not a rebuild.",
])}</div>
<div class="box"><h2>The trial (a few days, two phones, before the design is frozen)</h2>
{table(["Test", "How", "Proposed pass mark"], [
["Ring a closed app", "A Xiaomi or Realme phone and an iPhone, app fully closed, 20 calls each", "Rings inside 10 seconds in 18 of 20"],
["Weak network call", "Speed limited to a poor mobile connection; LiveKit and Agora side by side", "Speech stays clear; video falls back to audio by itself"],
["Bangla speech", "10 acted consultations through the candidate speech services, including one that runs on our own server", "The medical lead judges the notes usable"],
], [22, 48, 30])}
<div class="small">If ringing fails on a brand of phone, the fallback is already in the design: SMS, then an ordinary phone call to the patient.</div></div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 8: phases
p8 = f"""
<div class="page roomy">
<h2>5. Phases, the gates between them, and how success is counted <span class="pg">page 9 of 10</span></h2>
{table(["Phase", "What is delivered", "Not in it", "Gate to open the next phase"], [
["<b>1. Website on sample data</b><br>December 2026 (proposed)", "Public site; patient sign-up with phone code; doctor profiles with BMDC number; appointment booking; video call in the browser; consent step; e-prescription with the BMDC rules; record with uploads; admin panel with all settings; sample payment (gateway test mode).", "Phone apps in the stores, real money, real patients, AI.", "Management has used every screen with sample data. Call technology chosen by the trial. Design led in Figma."],
["<b>2. Phone apps and pilot</b>", "Android app, then iPhone, from one Flutter codebase; real payments; ringing calls with SMS fallback; on-demand GP queue with honest hours and automatic refund; support desk; pilot in Barguna with the company's doctors.", "AI, pharmacy, lab.", "Store accounts open. Server in Bangladesh ready. Medical lead has signed the clinical rules. The lawyer's 'before real patients' answers are in."],
["<b>3. The two AIs</b>", "Doctor's brief and after-call drafts for pilot doctors; patient helper with doctor-reviewed chat; live prompts only after the Bangla test passes.", "", "H1 and H2 pass their marks (page 3)."],
["<b>4. The connected services</b>", "Partner pharmacies, home sample collection (Barguna and Barisal first), prepaid packages, Bionic and Bor de Guna benefits; later nursing and hospital cash with an insurer.", "", "Licences for each service in hand (company)."],
], [17, 43, 16, 24])}
<div class="cols">
<div class="box"><h2>How success is counted</h2>{ul([
"<b>Main number:</b> consultations completed each week with a signed prescription or advice and no refund.",
"Doctor-on-time rate; minutes from payment to doctor on screen.",
"Minutes from call end to signed prescription.",
"Share of the AI draft the doctor changes.",
"Share of patients who book again within 30 days.",
"Calls lost to network; refunds and how long they took.",
"Shop customers who open a health account.",
])}</div>
<div class="box"><h2>People (as proposed by Joy)</h2>{table(["Role", "Who"], [
["Approver", "Dr. Chowdhury Md Moin"],
["Medical lead: clinical rules, danger signs, AI wording", "Dr. Newton (Sangram, Patharghata branch)"],
["Technical lead and backend (Laravel)", "Joy"],
["Phone apps (Flutter)", "Alhaz Mondal Hredhay"],
["Product design (Figma)", "Rahul Ornob"],
["Backend support and testing", "To be named"],
], [58, 42])}</div>
<div class="box warn"><h2>About December</h2>{ul([
"A website on sample data is realistic this month if the scope stays as listed and the design starts now (my estimate; Joy sets the date).",
"Phone apps in the stores are not: both stores need an organisation account with a D-U-N-S number, which takes weeks and waits for the operating company to be named.",
"Later phases carry no dates until the trial and the store accounts are done.",
])}</div>
</div>
</div>
"""

# ------------------------------------------------------------------ page 9: risks
p9 = f"""
<div class="page">
<h2>Risks and what the system does about each <span class="pg">page 10 of 10</span></h2>
{table(["", "Risk", "What we do", "Owner"], [
[dot("r"), "Patient pays, doctor does not come or comes late", "Hours shown honestly; another doctor tried after a set time; automatic refund; doctor-on-time rate on the dashboard", "System + medical lead"],
[dot("r"), "The call does not ring on a closed phone", "Two-phone trial before the design is frozen; SMS and ordinary phone call as fallback; a one-time guide for phone brands that stop background apps", "System"],
[dot("r"), "Bangla speech accuracy is unknown", "Test before any promise; AI starts as drafts for pilot doctors; the speech service is replaceable", "System + medical lead"],
[dot("a"), "The AI writes something wrong and the doctor signs it", "Each line linked to its source sentence; key fields confirmed one by one; spot checks; change rate measured", "Medical lead"],
[dot("a"), "Prescription rules: the BMDC lists differ by kind of consultation, and the annex contradicts itself in places", "Rules kept as data owned by the medical lead; a blocked list no doctor can pass; diagnosis required before a medicine", "Medical lead"],
[dot("a"), "The patient helper crosses from information into advice (BMDC 7.4; BMDC may blacklist a platform)", "Fixed list of what the helper answers alone; everything else goes to a duty doctor; wording owned by the medical lead; on the lawyer's sheet as C1", "Medical lead + company"],
[dot("a"), "Recording and AI listening are shown to the patient in the registration terms only (accepted by management)", "Built with a switch for an on-screen mark, in case an app store review asks for one", "Company"],
[dot("a"), "Server inside Bangladesh: no managed database service found", "We run the database ourselves: daily backups, a tested restore, monitoring; the move from the build server is planned as a settings change", "System"],
[dot("a"), "AI on our own server for real patient speech may be less accurate than foreign services", "Included in the Bangla test; the decision is revisited with the test result", "Company"],
[dot("a"), "Store accounts need an organisation account and a D-U-N-S number", "Start the week the operating company is named", "Company"],
[dot("a"), "The team is not yet in place and the lead also runs the ERP", "A dedicated team before Phase 2; Phase 1 kept small", "Company"],
[dot("a"), "Licences, data protection, payments and tax", "Handled by the company. 36 questions are ready for the lawyer and the accountant, 26 of them marked 'before real patients'", "Company"],
[dot("g"), "No automatic renewal on bKash", "Prepaid packages for 3, 6 or 12 months", "System"],
], [3, 34, 48, 15])}
<div class="cols">
<div class="box"><h2>What was not verified</h2>{ul([
"Nothing was tested on a device or a network. The trial on page 8 is the first real test.",
"Prices and product facts come from public pages read on 3 Dec 2026 and can change.",
"Legal and tax points are research leads. The BMDC guideline was read from the July 2020 file; whether it is the current version is a question for the lawyer.",
"Pass marks, storage sizes and the per-minute call cost are my proposals and estimates, not measurements.",
])}</div>
<div class="box need"><h2>Files that go with this plan</h2>{ul([
"<b>HEALTH-APP-ADVISER-QUESTIONS-2026-12-03</b> (.html to fill, .pdf to print): 28 questions for the lawyer, 8 for the accountant.",
"<b>HEALTH-APP-QUESTIONS-2026-12-03.html</b>: the 54 questions Joy answered.",
"Research notes (regulation, technology, market, local services, BMDC guideline audit) are kept in the project folder for reference.",
])}</div>
</div>
</div>
"""

page = ('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Health app plan</title>'
        f'<style>{CSS}</style></head><body>{p0}{p1}{p2}{p3}{p4}{p5}{p6}{p7}{p8}{p9}</body></html>')
assert "\u2014" not in page, "em dash found"
OUT_HTML.write_text(page, encoding="utf-8")
subprocess.run([CHROME, "--headless", "--disable-gpu", "--no-pdf-header-footer", f"--print-to-pdf={OUT_PDF}", OUT_HTML.as_uri()], check=True, capture_output=True)

import pypdfium2 as pdfium
d = pdfium.PdfDocument(str(OUT_PDF))
chk = HERE / "build" / "_check"
chk.mkdir(exist_ok=True)
for f in chk.glob("plan_*.png"):
    f.unlink()
for i in range(len(d)):
    d[i].render(scale=1.25).to_pil().save(chk / f"plan_{i + 1:02d}.png")
print("pages", len(d), "(expected 10)", OUT_PDF.stat().st_size, "bytes")
