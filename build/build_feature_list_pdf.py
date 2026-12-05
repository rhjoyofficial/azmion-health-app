"""Builds HEALTH-APP-FEATURE-LIST-BN-2026-12-03.pdf: numbered feature list only, short Bangla lines, for print.
Joy's ask 3 Dec: only the list, no headings, no context, minimum space.
Run: python build/build_feature_list_pdf.py   then look at build/_check/features_*.png
Edit the GROUPS list to add or change features (groups only add a small gap, no heading text).
"""
import html, subprocess
from pathlib import Path

HERE = Path(__file__).resolve().parent.parent
OUT_HTML = HERE / "build" / "_feature_list.html"
OUT_PDF = HERE / "HEALTH-APP-FEATURE-LIST-BN-2026-12-03.pdf"
CHECK = HERE / "build" / "_check"
CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
FONTS = Path(r"C:\Users\media\AppData\Local\Microsoft\Windows\Fonts")

GROUPS = [
  [  # patient account
    ("Phone OTP sign-up", "মোবাইল নম্বর ও OTP দিয়ে সহজ রেজিস্ট্রেশন ও লগইন।"),
    ("Patient profile", "বয়স, লিঙ্গ, রক্তের গ্রুপ, অ্যালার্জি, দীর্ঘমেয়াদি রোগ ও চলমান ওষুধ।"),
    ("Family profiles", "এক অ্যাকাউন্টে পরিবারের সবার প্রোফাইল; শিশুর সাথে অভিভাবক বাধ্যতামূলক।"),
    ("Caregiver mode", "রোগীর হয়ে পরিবারের কেউ বুকিং, কল ও রেকর্ড সামলাতে পারবেন।"),
    ("Registration consent", "শর্তাবলি ও AI শোনার আলাদা টিক রেজিস্ট্রেশনে নেওয়া ও লগ রাখা।"),
    ("Consultation consent", "প্রতিটি পরামর্শের আগে BMDC নিয়মে রোগীর সম্মতি রেকর্ড।"),
    ("Bangla / English", "পুরো অ্যাপ ও ওয়েবসাইট বাংলা ও ইংরেজিতে, এক চাপে বদল।"),
    ("Privacy controls", "কোন ডাক্তার কোন রেকর্ড দেখবেন, রোগী নিজে ঠিক করবেন।"),
    ("My data rights", "নিজের তথ্য ডাউনলোড, অ্যাকাউন্ট মুছে ফেলা, পুরনো রেকর্ডিং চাওয়া।"),
  ],
  [  # find and book
    ("Doctor directory", "বিভাগ ও বিশেষজ্ঞতা অনুযায়ী ডাক্তারের তালিকা।"),
    ("Doctor profile", "নাম, ডিগ্রি, BMDC নম্বর, অভিজ্ঞতা, ভাষা, ফি ও রেটিং।"),
    ("Search and filter", "বিশেষজ্ঞতা, সময়, ভাষা, ফি, রেটিং ও ডাক্তারের লিঙ্গ দিয়ে খোঁজা।"),
    ("Scheduled booking", "খালি স্লট দেখে ভিডিও বা অডিও অ্যাপয়েন্টমেন্ট বুক।"),
    ("Instant GP", "সারিতে ঢুকে কয়েক মিনিটে সাধারণ ডাক্তারের সাথে কথা।"),
    ("Honest availability", "ডাক্তার সত্যিই অনলাইনে কিনা ও আনুমানিক অপেক্ষার সময় দেখানো।"),
    ("Reschedule / cancel", "নিয়ম মেনে সময় বদল বা বাতিল, টাকা ফেরতসহ।"),
    ("Booking reminders", "কলের আগে SMS ও পুশ নোটিফিকেশনে মনে করানো।"),
    ("Pre-visit symptom form", "কলের আগে সমস্যা, কতদিন ধরে ও চলমান ওষুধ লিখে দেওয়া।"),
    ("Bangla voice-note intake", "লিখতে না পারলে বাংলায় ভয়েস নোটে সমস্যা বলা।"),
    ("Second opinion / referral", "ডাক্তার অন্য বিশেষজ্ঞের কাছে রেফার করতে পারবেন।"),
    ("In-person follow-up", "প্রয়োজনে পার্টনার ক্লিনিকে সরাসরি দেখানোর বুকিং।"),
  ],
  [  # health vault
    ("Upload anytime", "বুকিংয়ের আগে, কলের সময় ও পরে রিপোর্ট, ছবি, প্রেসক্রিপশন আপলোড।"),
    ("Health vault", "সব প্রেসক্রিপশন, রিপোর্ট, এক্স-রে ও কলের নোট এক জায়গায়।"),
    ("Health timeline", "তারিখ অনুযায়ী রোগ, ওষুধ ও রিপোর্টের ইতিহাস।"),
    ("Prescription OCR", "হাতে লেখা পুরনো প্রেসক্রিপশনের ছবি থেকে ওষুধের তালিকা তৈরি।"),
    ("Report value tracking", "রিপোর্টের মান ও স্বাভাবিক সীমা, সময়ের সাথে গ্রাফ।"),
    ("Wellness log", "প্রেশার, সুগার, ওজন নিজে লিখে রাখা ও গ্রাফ দেখা।"),
    ("Share with doctor", "নির্দিষ্ট রেকর্ড নির্দিষ্ট সময়ের জন্য ডাক্তারকে দেখার অনুমতি।"),
    ("Offline view", "ইন্টারনেট না থাকলেও অ্যাপে নিজের প্রেসক্রিপশন দেখা।"),
  ],
  [  # call
    ("Video call", "ব্রাউজার ও অ্যাপে ডাক্তার-রোগী ভিডিও কল।"),
    ("Audio call", "কম ইন্টারনেটে শুধু অডিও কল।"),
    ("Auto audio fallback", "নেট দুর্বল হলে কল না কেটে ভিডিও থেকে নিজে অডিওতে নামা।"),
    ("Reconnect", "কল কেটে গেলে এক চাপে আবার যুক্ত হওয়া।"),
    ("Incoming call ring", "অ্যাপ বন্ধ থাকলেও ফোনের মতো কল বাজবে।"),
    ("In-call document share", "কলের মাঝে রিপোর্ট খুলে দুজনেই দেখা ও দাগ দেওয়া।"),
    ("In-call chat", "কলের মাঝে লেখা বার্তা ও ফাইল পাঠানো।"),
    ("Guest join", "পরিবারের আরেকজন লিংক দিয়ে কলে যোগ দিতে পারবেন।"),
    ("Call recording", "অডিও ও ভিডিও রেকর্ড নিজেদের সার্ভারে, নির্ধারিত সময় পর্যন্ত।"),
    ("Call quality monitor", "খারাপ কল ধরে রাখা, যাতে ফেরত বা ফ্রি কল দেওয়া যায়।"),
  ],
  [  # doctor AI co-pilot
    ("Pre-visit AI brief", "কলের আগে রিপোর্ট পড়ে সারাংশ: অস্বাভাবিক মান, রোগ, চলমান ওষুধ।"),
    ("Silent AI listener", "কলের সময় AI চুপচাপ শুনে বাংলা-ইংরেজি কথা লিখে রাখে।"),
    ("Live transcript", "ডাক্তারের স্ক্রিনে লক্ষণ, সময়কাল ও তথ্য সাজানো আকারে।"),
    ("Doctor-only prompts", "বাদ পড়া প্রশ্ন, সম্ভাব্য রোগ, ওষুধের পারস্পরিক ক্রিয়া ও অ্যালার্জি সতর্কতা।"),
    ("SOAP note draft", "কল শেষে AI চিকিৎসা নোটের খসড়া দেয়, ডাক্তার ঠিক করে সই করেন।"),
    ("Prescription draft", "AI প্রেসক্রিপশন ও টেস্টের খসড়া দেয়, চূড়ান্ত করেন ডাক্তার।"),
    ("Bangla care plan", "রোগীর জন্য সহজ বাংলায় কী করবেন, কী এড়াবেন, কবে আবার দেখাবেন।"),
    ("Post-call workspace", "কল শেষে সময় নিয়ে রিপোর্ট দেখে পরে প্রেসক্রিপশন পাঠানো।"),
    ("AI confidence and source", "AI কোন তথ্য কোথা থেকে নিল ও কতটা নিশ্চিত তা দেখানো।"),
    ("AI edit tracking", "ডাক্তার AI খসড়া কতটা বদলালেন তা মাপা, মান উন্নয়নের জন্য।"),
    ("AI indicator switch", "দরকার হলে সেটিং থেকে কলে 'AI চালু' চিহ্ন দেখানো যাবে।"),
    ("Self-hosted AI option", "আসল রোগীর কথা দেশের সার্ভারেই প্রসেস করার ব্যবস্থা।"),
    ("Swappable AI vendor", "AI সেবাদাতা বদলাতে কোড নয়, শুধু সেটিং বদল।"),
  ],
  [  # prescription
    ("e-Prescription builder", "দ্রুত প্রেসক্রিপশন লেখার স্ক্রিন, টেমপ্লেট ও পছন্দের ওষুধসহ।"),
    ("BMDC medicine rules", "কলের ধরন অনুযায়ী O, A, B তালিকা মানা; নিষিদ্ধ ওষুধ আটকে দেওয়া।"),
    ("Diagnosis required", "রোগ নির্ণয় না লিখলে প্রেসক্রিপশন সই হবে না।"),
    ("Drug database", "দেশের ওষুধের নাম, জেনেরিক, শক্তি ও কোম্পানির তালিকা।"),
    ("Interaction and allergy check", "ঝুঁকিপূর্ণ ওষুধের জোড়া ও রোগীর অ্যালার্জিতে সতর্কতা।"),
    ("Digital signature + QR", "ডাক্তারের ডিজিটাল সই ও QR কোড, যেকোনো ফার্মেসি যাচাই করবে।"),
    ("Prescription PDF", "ওষুধের নাম বড় অক্ষরে, BMDC নম্বরসহ ডাউনলোড ও প্রিন্ট।"),
    ("Lab test order", "প্রেসক্রিপশনে টেস্ট লেখা, এক চাপে বুকিং।"),
    ("Medicine reminders", "প্রেসক্রিপশন থেকে নিজে ওষুধ খাওয়ার অ্যালার্ম তৈরি।"),
    ("Follow-up scheduling", "ডাক্তার পরের দেখার তারিখ দেবেন, রোগী মনে করানো পাবেন।"),
    ("Free report follow-up", "নির্দিষ্ট দিনের মধ্যে রিপোর্ট দেখাতে আবার টাকা লাগবে না।"),
  ],
  [  # patient AI helper
    ("Health info chat", "সাধারণ স্বাস্থ্য তথ্য ও প্রতিরোধের পরামর্শ, AI উত্তর বলে চিহ্নিত।"),
    ("Doctor finder chat", "কোন সমস্যায় কোন বিশেষজ্ঞ দেখাবেন তা বলে দেওয়া।"),
    ("My report reader", "নিজের রিপোর্টের মান ও স্বাভাবিক সীমা বোঝানো, চিকিৎসা ছাড়া।"),
    ("My medicine explainer", "প্রেসক্রিপশনের ওষুধ কী কাজের তা সাধারণভাবে বোঝানো, ডোজ বদল নয়।"),
    ("Danger sign alert", "বিপদের লক্ষণে আগে সতর্কতা, তারপর সাথে সাথে ডাক্তারের সাথে যুক্ত।"),
    ("Send to duty doctor", "স্বাভাবিকের বাইরে হলে চ্যাট এক চাপে ডিউটি ডাক্তারের কাছে।"),
    ("Doctor-reviewed chat", "ডাক্তার নিজের নামে লিখিত উত্তর দেবেন; প্রথমটি ফ্রি।"),
    ("Emergency helplines", "জরুরি হেল্পলাইন নম্বরের তালিকা, এক চাপে কল।"),
  ],
  [  # services
    ("Home lab sample", "বাসা থেকে রক্ত বা অন্য নমুনা সংগ্রহের বুকিং।"),
    ("Lab report delivery", "টেস্টের রিপোর্ট সরাসরি অ্যাপের ভল্টে।"),
    ("Medicine order", "সম্মতিতে পার্টনার ফার্মেসিতে অর্ডার; যেকোনো ফার্মেসি বেছে নেওয়ার স্বাধীনতা।"),
    ("Home nursing / physio", "বাসায় নার্স বা ফিজিওথেরাপি সেবার বুকিং।"),
    ("Partner clinics and hospitals", "পার্টনার ক্লিনিক ও হাসপাতালে ছাড় ও সরাসরি সেবা।"),
    ("Health packages", "মাসিক বা বার্ষিক মেম্বারশিপ: নির্দিষ্ট কল, টেস্ট ও সুবিধা।"),
    ("Family plan", "এক প্যাকেজে পুরো পরিবার।"),
    ("Corporate plan", "প্রতিষ্ঠানের কর্মীদের জন্য স্বাস্থ্য প্যাকেজ।"),
    ("Hospital cashback / insurance", "লাইসেন্সধারী বীমা কোম্পানির মাধ্যমে হাসপাতাল খরচে সহায়তা।"),
  ],
  [  # Bionic link
    ("Bionic customer link", "Bionic ও Bor de Guna-র ক্রেতা যাচাই করে সুবিধা চালু।"),
    ("Perk tiers", "কেনাকাটা অনুযায়ী ছাড়, ফ্রি ফলো-আপ, অগ্রাধিকার স্লট, বেশি ভল্ট জায়গা।"),
    ("One-way data rule", "শপ থেকে সুবিধা আসবে; স্বাস্থ্য তথ্য কখনো মার্কেটিংয়ে যাবে না।"),
    ("Coupons and promo codes", "কুপন ও প্রোমো কোড তৈরি ও ব্যবহার।"),
    ("Invite reward", "বন্ধুকে আমন্ত্রণে সুবিধা, সেটিং থেকে চালু-বন্ধ।"),
  ],
  [  # payments
    ("Online payment", "SSLCommerz দিয়ে bKash, Nagad, Rocket, কার্ড ও ব্যাংক।"),
    ("Direct bKash / Nagad", "পরে সরাসরি bKash ও Nagad সংযোগ।"),
    ("Auto refund", "ডাক্তার না এলে বা কল ব্যর্থ হলে নিজে থেকে টাকা ফেরত।"),
    ("Wallet / credit", "ফেরত টাকা ওয়ালেটে রেখে পরের কলে ব্যবহার।"),
    ("Invoice and receipt", "প্রতিটি পেমেন্টের রসিদ।"),
    ("Two payment models", "রোগী ডাক্তারকে বা প্ল্যাটফর্মকে পেমেন্ট, দুই মডেলই চালু করা যাবে।"),
  ],
  [  # trust and support
    ("Ratings and reviews", "কলের পর ডাক্তার ও সেবার রেটিং।"),
    ("Complaint / grievance", "অভিযোগ জমা, টিকিট নম্বর ও অগ্রগতি দেখা।"),
    ("Support chat and call", "সাহায্যের জন্য চ্যাট ও কল সেন্টার।"),
    ("Notification centre", "সব বার্তা, মনে করানো ও আপডেট এক জায়গায়।"),
  ],
  [  # doctor portal
    ("Doctor registration", "BMDC নম্বর ও কাগজ যাচাই করে ডাক্তার যুক্ত করা।"),
    ("Schedule and slots", "নিজের সময়সূচি, স্লট ও ছুটি নিজে ঠিক করা।"),
    ("Duty doctor roster", "ইনস্ট্যান্ট কল ও চ্যাটের জন্য পালা অনুযায়ী ডিউটি।"),
    ("Patient queue", "আজকের রোগীর তালিকা, অপেক্ষার অবস্থা ও প্রস্তুত রিপোর্ট।"),
    ("Patient history view", "রোগীর অনুমতিতে আগের সব রেকর্ড এক স্ক্রিনে।"),
    ("Chat inbox", "ডাক্তারের কাছে আসা লিখিত প্রশ্নের তালিকা ও উত্তর।"),
    ("Templates and favourites", "বারবার লেখা ওষুধ, উপদেশ ও নোটের টেমপ্লেট।"),
    ("Earnings and payout", "কত কল, কত আয়, কবে পেমেন্ট তার হিসাব।"),
    ("Doctor performance", "রেটিং, সময়মতো আসা ও অভিযোগের সারাংশ।"),
  ],
  [  # admin
    ("Admin dashboard", "দৈনিক কল, আয়, ফেরত, অভিযোগ ও ডাক্তারের উপস্থিতির সারাংশ।"),
    ("Roles and permissions", "কে কী দেখবে ও করবে তা ভূমিকা অনুযায়ী।"),
    ("Doctor approval", "নতুন ডাক্তার যাচাই, অনুমোদন ও স্থগিত করা।"),
    ("Business settings", "ফি, প্ল্যাটফর্ম %, শিফট রেট, প্যাকেজ, সুবিধা সব অ্যাডমিন থেকে।"),
    ("Medicine rule data", "মেডিকেল লিড ওষুধের তালিকা ও নিয়ম অ্যাডমিন থেকে হালনাগাদ করবেন।"),
    ("Departments and specialities", "বিভাগ ও বিশেষজ্ঞতার তালিকা পরিচালনা।"),
    ("Coverage areas", "কোন এলাকায় সেবা চালু, প্রথমে বরগুনা।"),
    ("Payment reconciliation", "পেমেন্ট মেলানো, ফেরত অনুমোদন ও হিসাব।"),
    ("Doctor payouts", "ডাক্তারদের পাওনা হিসাব ও পরিশোধ।"),
    ("Partner management", "ল্যাব, ফার্মেসি, নার্স ও ক্লিনিক পার্টনার যুক্ত ও পরিচালনা।"),
    ("Lab and pharmacy orders", "নমুনা সংগ্রহ ও ওষুধ অর্ডারের কাজ ভাগ ও অবস্থা দেখা।"),
    ("Complaint desk", "অভিযোগ সমাধানের কাজের তালিকা ও সময়সীমা।"),
    ("Recording requests", "পুরনো রেকর্ডিং চাওয়ার অনুরোধ সামলানো।"),
    ("Quality review", "মেডিকেল লিড নমুনা কল ও প্রেসক্রিপশন পরীক্ষা করবেন।"),
    ("Website CMS", "ওয়েবসাইটের পেজ, FAQ ও স্বাস্থ্য ব্লগ সম্পাদনা।"),
    ("Message templates", "SMS, ইমেইল ও পুশ বার্তার লেখা অ্যাডমিন থেকে বদল।"),
    ("AI settings", "AI ফিচার চালু-বন্ধ, সেবাদাতা বদল ও খরচ দেখা।"),
    ("Reports and export", "সব রিপোর্ট Excel ও PDF-এ নামানো।"),
    ("Brand settings", "অ্যাপের নাম, লোগো ও রং সেটিং থেকে বদল।"),
    ("Fraud control", "ভুয়া অ্যাকাউন্ট, বারবার ফেরত ও অপব্যবহার ধরা।"),
  ],
  [  # website
    ("Public website", "হোম, সেবা, ডাক্তার তালিকা, মূল্য, FAQ ও যোগাযোগ।"),
    ("Health blog", "সাধারণ স্বাস্থ্য শিক্ষার লেখা।"),
    ("Legal pages", "শর্তাবলি, গোপনীয়তা নীতি ও ফেরত নীতি।"),
    ("Web booking and call", "ওয়েবসাইট থেকেই পুরো বুকিং, পেমেন্ট ও কল।"),
  ],
  [  # security and system
    ("Encryption", "সব তথ্য সংরক্ষণে ও আদান-প্রদানে এনক্রিপ্টেড।"),
    ("Two-step login", "ডাক্তার ও অ্যাডমিনের জন্য দুই ধাপের লগইন।"),
    ("Audit log", "কে কখন কোন রেকর্ড দেখল বা বদলাল তার পুরো হিসাব।"),
    ("Consent log", "সব সম্মতির তারিখ ও সংস্করণ সংরক্ষণ।"),
    ("Data in Bangladesh", "চালুর সময় সার্ভার ও রেকর্ডিং দেশের ভেতরে।"),
    ("Auto data deletion", "নির্ধারিত সময় পরে (ডিফল্ট 5 বছর) রেকর্ড নিজে মুছে যাবে।"),
    ("Backup and restore", "নিয়মিত ব্যাকআপ ও ফেরত আনার পরীক্ষা।"),
    ("Uptime monitoring", "সিস্টেম বন্ধ হলে সাথে সাথে সতর্কবার্তা।"),
    ("Login and request limits", "সন্দেহজনক লগইন ও অতিরিক্ত অনুরোধ আটকানো।"),
    ("Standard health records", "রেকর্ড FHIR আকারে, অন্য হাসপাতালের সাথে আদান-প্রদানযোগ্য।"),
    ("Mobile API", "Flutter অ্যাপের জন্য নথিভুক্ত API।"),
    ("Android and iOS apps", "এক কোডে দুই অ্যাপ, ওয়েবসাইটের সাথে একই তথ্য।"),
    ("Push notifications", "অ্যাপে তাৎক্ষণিক বার্তা।"),
    ("Low-data mode", "কম ইন্টারনেটে হালকা ছবি ও কম ডেটা খরচ।"),
    ("Easy-use design", "বড় লেখা, সহজ বোতাম; সবার জন্য সহজ ব্যবহার।"),
    ("Sample data mode", "আসল রোগীর আগে নকল তথ্য দিয়ে পুরো পরীক্ষা।"),
  ],
]

items_html, n = [], 0
for gi, group in enumerate(GROUPS):
    for name, desc in group:
        n += 1
        cls = ' class="gs"' if gi > 0 and name == group[0][0] else ""
        items_html.append(f'<li{cls}><span class="n">{n}.</span> <b>{html.escape(name)}</b> {html.escape(desc)}</li>')

def face(fam, file, weight):
    return f"@font-face {{ font-family: '{fam}'; src: url('{(FONTS / file).as_uri()}'); font-weight: {weight}; }}"

doc = f"""<!DOCTYPE html><html lang="bn"><head><meta charset="utf-8"><style>
{face('HS', 'HindSiliguri-regular.ttf', 400)}
{face('HS', 'HindSiliguri-600.ttf', 600)}
@page {{ size: A4 portrait; margin: 9mm 9mm 9mm 9mm; }}
body {{ font-family: 'HS', sans-serif; font-size: 8.75pt; line-height: 1.27; color: #111; margin: 0; }}
ol {{ list-style: none; margin: 0; padding: 0; column-count: 2; column-gap: 7mm; column-rule: 0.4pt solid #ccc; }}
li {{ break-inside: avoid; padding: 1.1px 0 1.1px 24px; text-indent: -24px; }}
li.gs {{ margin-top: 4px; border-top: 0.4pt solid #ddd; padding-top: 3px; }}
.n {{ display: inline-block; width: 23px; text-indent: 0; color: #0f766e; font-weight: 600; }}
b {{ font-weight: 600; }}
</style></head><body><ol>
{''.join(items_html)}
</ol></body></html>"""

OUT_HTML.write_text(doc, encoding="utf-8")
subprocess.run([CHROME, "--headless", "--disable-gpu", "--no-pdf-header-footer", f"--print-to-pdf={OUT_PDF}", OUT_HTML.as_uri()], check=True, capture_output=True)

import pypdfium2 as pdfium
CHECK.mkdir(exist_ok=True)
d = pdfium.PdfDocument(str(OUT_PDF))
for i in range(len(d)):
    d[i].render(scale=2).to_pil().save(CHECK / f"features_{i+1}.png")
print(f"{n} features, {len(d)} pages -> {OUT_PDF}")
