# WP-10 step 0 (g): Figma frames of the public website

Read 23 Dec 2026, read-only. File `ZwupI8SFRsgTUa8nXdtSSp`, page `06 Website` (`65:5049`); the two admin frames are on page `08 Admin` (`65:3788`). Every picture is exported at 1:1 and was looked at. Texts below are copied from the text layers, not read off the picture.

## 1. Files

| Frame | Node | File | Size |
|---|---|---|---|
| WB-01 Home landing | `74:48262` | `WB-01-home-1440.png` | 1440 x 4621 |
| WB-02 Services | `74:48661` | `WB-02-services-1440.png` | 1440 x 2405 |
| WB-03 How it works | `74:48851` | `WB-03-how-it-works-1440.png` | 1440 x 3341 |
| WB-04 Doctors directory | `74:51589` | `WB-04-doctors-1440.png` | 1440 x 1492 |
| WB-05 Doctor public profile | `74:51972` | `WB-05-doctor-profile-1440.png` | 1440 x 1271 |
| WB-06 FAQ | `74:52251` | `WB-06-faq-1440.png` | 1440 x 1732 |
| WB-07 Blog list | `74:53525` | `WB-07-blog-list-1440.png` | 1440 x 1888 |
| WB-08 Blog post | `74:53741` | `WB-08-blog-post-1440.png` | 1440 x 1675 |
| WB-09 Legal page with Draft mark | `74:53868` | `WB-09-legal-1440.png` | 1440 x 1099 |
| WB-01 Home landing (390) | `76:46670` | `WB-01-home-390.png` | 390 x 2750 |
| WB-04 Doctors directory (390) | `76:46841` | `WB-04-doctors-390.png` | 390 x 1610 |
| WB-05 Doctor public profile (390) | `76:46977` | `WB-05-doctor-profile-390.png` | 390 x 1316 |
| WB-19 Book (390), not a WP-10 page, saved because the brief asks for every 390 frame | `76:47096` | `WB-19-book-390.png` | 390 x 1298 |
| Extra: WB-07 state empty | `74:53687` | `WB-07-state-empty.png` | 640 x 480 |
| Extra: AD-40 Blog (admin) | `73:26759` | `AD-40-blog-1440.png` | 1440 x 900 |
| Extra: AD-71 Video topics and settings (admin) | `118:18845` | `AD-71-video-topics-1440.png` | 1440 x 900 |

**Missing in Figma (not drawn):**
- No 390 frame of WB-02, WB-03, WB-06, WB-07, WB-08, WB-09. The page has four 390 frames in all: WB-01, WB-04, WB-05, WB-19.
- No 360 or 1024 frame, no Night frame, no English frame, no low-data frame of any public page.
- No frame of the public video pages (WB-30 and WB-31 are the signed-in patient's pages), of `/legal` (the list) or of `/legal/consent`.

State frames that exist (640 x 480, text read, no picture saved): WB-01 loading `74:48624`; WB-04 empty `74:51891`, loading `74:51908`, error `74:51945`; WB-05 loading `74:52200`, error `74:52224`; WB-07 empty `74:53687` (saved), loading `74:53704`.

## 2. The counts decision 36 marks ASSUMPTION

| Setting | Plan | Figma | Verdict |
|---|---|---|---|
| `site.home_services` | 4 | **No services section on the home page, at 1440 or at 390.** WB-02 draws 6 services, 3 in a row | Not confirmed. In the drawn 3-column grid 4 leaves one card alone in a row: 3 or 6 fits |
| `site.home_doctors` | 4 | 4 in one row at 1440; **2 at 390** | 4 is right at 1440. One setting cannot give 2 on a phone; the 390 frame needs "show the first 2" by CSS, or 4 stacked |
| `site.home_posts` | 3 | **No blog section on the home page**, at either width | Not confirmed; 3 fits the 3-column grid of WB-07 |
| `site.home_questions` | 5 | **3** (first one open). None at 390 | **Differs: 3** |
| `site.posts_per_page` | 10 | **7**: one large lead post, then 6 cards in 3 x 2 | **Differs.** 10 also fills the drawing (1 lead + 9 = 3 full rows); 7 is what is drawn |
| `site.doctors_per_page` | 12 | **6** at 1440 (3 x 2, "প্রতি পেজে 6"); **4** at 390 | **Differs.** 12 fills the 3-column grid (4 rows) |
| `site.post_topics_max` | 3 | One topic per post is drawn on every card and on the post | No conflict (not an ASSUMPTION) |

## 3. Shared: top bar and footer

**Top bar, 1440:** logo; ডাক্তার খুঁজুন, কীভাবে কাজ করে, সুবিধা, ডাক্তারদের জন্য, সাহায্য; then English (globe), সাইন ইন, button ডাক্তার বুক করুন.
**Top bar, 390:** logo and the menu icon only. The open menu is not drawn.

**Footer, 1440:** logo; "বাংলাদেশের পরিবারের জন্য টেলিমেডিসিন। Azmion-এর একটি সেবা।"; red pill "জরুরি অবস্থায় 999 নম্বরে কল করুন"; four columns:
- সেবা: ডাক্তার খুঁজুন, কীভাবে কাজ করে, দাম, সুবিধা
- প্রতিষ্ঠান: Azmion সম্পর্কে, ডাক্তারদের জন্য, পার্টনার ক্লিনিক, চাকরি
- সাহায্য: সাহায্য কেন্দ্র, যোগাযোগ ও অভিযোগ, প্রেসক্রিপশন যাচাই
- আইনি: শর্তাবলি, গোপনীয়তা নীতি, রিফান্ড নীতি

Last line: "© 2026 Azmion. দরদী একটি কাজের নাম, চূড়ান্ত নাম নয়।", "ছবি: Unsplash / Pexels। ছবির মানুষেরা মডেল, রোগী বা ডাক্তার নন।", "বাংলা | English".
**Footer, 390:** "Dorodi", "জরুরি অবস্থায় 999 নম্বরে কল করুন", "© 2026 Azmion · শর্তাবলি · গোপনীয়তা নীতি". No columns, no refund link, no language link.

Differences from the plan:
- DIFF. The menu order of lead decision K1 is Find a doctor, Services, How it works, Questions, For doctors, Perks, Blog, Videos. Figma's five are Find a doctor, How it works, Perks, For doctors, Help. **Services, Questions and Health blog stand in no menu and no footer column of Figma.**
- DIFF. K2 shows the language link beside the menu button under 768 px; the 390 frames show the menu button without it, and the button has no word.
- DIFF. The low-data and large-text switches are drawn nowhere (K2 puts them in the menu and the footer).
- DIFF. The plan names four footer columns and no other form for a phone; the 390 frames have no columns.
- Do not copy: "দরদী একটি কাজের নাম, চূড়ান্ত নাম নয়" (a working-name note, from before the name was fixed). The photo credit line has no place in the plan; stock photos of people carry the sentence that they are models, so the lead should decide whether it stays.

## 4. Page by page

### WB-01 Home, 1440
1. **Hero.** Badge টেলিমেডিসিন. H1 "ঘরে বসে রেজিস্টার্ড ডাক্তারের পরামর্শ". "ভিডিও, অডিও বা চ্যাটে ডাক্তার দেখান। প্রেসক্রিপশন সাথে সাথে ফোনে, QR দিয়ে যাচাই করা যায়।" Buttons: **ডাক্তার দেখান**, **কীভাবে কাজ করে**. Three ticks: BMDC রেজিস্টার্ড ডাক্তার; ভিডিও, অডিও বা চ্যাট; QR যাচাই প্রেসক্রিপশন. Photo with a chip "পরবর্তী ডাক্তার / প্রায় 10 মিনিটে".
2. **Emergency strip** (red). "বুকে ব্যথা, শ্বাসকষ্ট, অজ্ঞান হওয়া বা খিঁচুনি হলে ভিডিও কলের অপেক্ষা করবেন না। এখনই 999 নম্বরে কল করুন বা কাছের হাসপাতালে যান।" Button জরুরি সাহায্য.
3. **কীভাবে কাজ করে**, 3 cards: "1. ডাক্তার বাছুন" / বিশেষজ্ঞ, ভাষা ও সময় দেখে বাছুন।; "2. পেমেন্ট করুন" / বিকাশ, নগদ বা কার্ডে।; "3. কথা বলুন" / কলের পরই প্রেসক্রিপশন ফোনে পাবেন।
4. **আজ যাঁদের দেখাতে পারেন**, 4 doctor cards in one row. "সব ডাক্তারের BMDC নম্বর আমরা নিজে যাচাই করি। নাম ও ছবি নমুনা।" Button সব ডাক্তার দেখুন.
5. **দাম আগেই জানুন**, 3 price cards: এখনই ডাক্তার 400৳ (badge সবচেয়ে দ্রুত); সময় বুক করে 500৳ থেকে; ফলো-আপ ফ্রি. "পেমেন্টের আগে পুরো দাম দেখাবে। কোনো লুকানো খরচ নেই।"
6. **কেন দরদী**, 3 cards: যাচাই করা ডাক্তার; দুর্বল নেটেও চলে; সব রেকর্ড এক জায়গায়.
7. **Story**, 2 photos and "গ্রামে বসেই শহরের ডাক্তার". Button পরিবার যোগ করুন.
8. **Perks band** (yellow). "Bionic ও Bor de Guna-র ক্রেতাদের জন্য সুবিধা". Button সুবিধা দেখুন.
9. **App band** (green). "বাবা-মায়ের জন্যও ডাক্তার দেখান", "পরিবারের সবাইকে এক অ্যাকাউন্টে যোগ করুন।" ONE button অ্যাপ নিন.
10. **প্রশ্ন ও উত্তর**, 3 questions, the first open: ডাক্তার কি সত্যিই রেজিস্টার্ড?; জরুরি অবস্থায় কী করব?; আমার তথ্য কি নিরাপদ?

**At 390** the order is another one: photo first, then badge, H1 and the two buttons full width; **prices** (3 rows); doctors (**2**, small button সব); story (1 photo, no button); perks (card, no button); **emergency block at the end** ("বিপদের লক্ষণ? এখনই সাহায্য নিন", buttons "999 নম্বরে কল" and "কাছের হাসপাতাল"); short footer. **Not there at 390:** how it works, কেন দরদী, the app band, the questions.

Differences from decision 18:
- DIFF. Order: plan = hero, steps, services, doctors, perks, questions, videos, app, posts. Figma = hero, emergency, steps, doctors, prices, why, story, perks, app, questions. App stands before the questions in Figma, after them in the plan.
- DIFF. In the plan and not in Figma: services, the videos card, the latest posts.
- DIFF. In Figma and not in the plan: the emergency strip as a section, prices, "why", the story.
- DIFF. Hero buttons: the plan has "Find a doctor", "See a doctor now" (hidden until WP-12, K6) and "Sign in"; Figma has "ডাক্তার দেখান" and "কীভাবে কাজ করে". Sign in stands in the bar only.
- DIFF. App: two buttons with "Coming soon" (CR-20) against one button "অ্যাপ নিন".
- DIFF. The strip's title: K8 "আমাদের ডাক্তাররা", Figma "আজ যাঁদের দেখাতে পারেন" (a promise about today).
- Promises W2 keeps out of the built-in words: "প্রায় 10 মিনিটে", the three prices, "BMDC রেজিস্টার্ড ডাক্তার", "আমরা নিজে যাচাই করি", "পুরো টাকা ফেরত", "7 দিনের ফলো-আপ ফ্রি". The same promises stand on WB-02, WB-04, WB-05 and WB-06.

### WB-02 Services, 1440 (no 390 frame)
1. **আমাদের সেবা**. "ভিডিও, অডিও বা চ্যাটে ডাক্তার দেখান। প্রেসক্রিপশন সাথে সাথে ফোনে আসে।"
2. **6 cards, 3 x 2**, each photo, title, one line, price line: ভিডিও কনসাল্ট (500৳ থেকে); অডিও কল (500৳ থেকে); চ্যাটে প্রশ্ন (ফ্রি প্রশ্ন, শর্ত প্রযোজ্য); এখনই ডাক্তার (400৳); পরিবারের জন্য (অতিরিক্ত খরচ নেই); রেকর্ড ভল্ট (ফ্রি). No button on a card.
3. **দাম কীভাবে ঠিক হয়**, 4 points: পেমেন্টের আগে পুরো দাম; কল না হলে টাকা ফেরত; 7 দিনের ফলো-আপ ফ্রি; কোনো লুকানো খরচ নেই.
4. **যা অনলাইনে হয় না**, 4 red boxes: বুকে ব্যথা, শ্বাসকষ্ট, অজ্ঞান হওয়া; দুর্ঘটনা বা বেশি রক্তপাত; ঘুমের ও নিয়ন্ত্রিত ওষুধের প্রেসক্রিপশন; অপারেশন বা ভর্তির সিদ্ধান্ত. "নিরাপত্তার জন্য এসব ক্ষেত্রে সরাসরি হাসপাতালে যান।"
5. App band, as on the home page.

Differences from decision 20: DIFF, a grid of short cards against one section with an anchor per service. DIFF, a price line on every card against "no price". DIFF, sections 3 and 4 have no fixed place in the plan (an editor can write them as blocks; the 4-column look is not in the block set). DIFF, no app band in the plan outside the home page.

### WB-03 How it works, 1440 (no 390 frame)
1. **কীভাবে কাজ করে**. "ফোন নম্বর থাকলেই চলবে। পাসওয়ার্ড লাগবে না।"
2. The same 3 cards as on the home page, under a second heading কীভাবে কাজ করে.
3. **5 steps**, photo and text on alternating sides: 1. ফোন নম্বর দিয়ে সাইন ইন; 2. বিপদের লক্ষণ যাচাই; 3. ডাক্তার ও সময় বাছুন; 4. কথা বলুন ("কলের শুরুতে মুখে সম্মতি দেবেন। কল রেকর্ড হয় এবং 5 বছর নিরাপদে রাখা হয়।"); 5. প্রেসক্রিপশন ফোনে.
4. Blue note: "নেট দুর্বল হলে কল নিজে থেকেই অডিওতে চলে যাবে। কল কেটে গেলে ডাক্তার আবার কল দেবেন।"
5. App band.

Differences: the plan makes this page a plain CMS page (`how-it-works`). DIFF, no block gives photo beside text on alternating sides; an image block and a paragraph stand under each other. DIFF, two lists stand on the page (3 cards, 5 steps); the home page takes "three steps from the first list block", so the short 3-step list must stay the FIRST list. The 390 look is ours to choose.

### WB-04 Doctors, 1440
1. **ডাক্তার খুঁজুন**. "সব ডাক্তারের BMDC নম্বর যাচাই করা। নাম ও ছবি নমুনা।" Search field with "জ্বর, ডায়াবেটিস, শিশু..." and button খুঁজুন.
2. 7 chips: সব, মেডিসিন, শিশু, স্ত্রীরোগ, চর্ম, ডায়াবেটিস ও হৃদরোগ, এখনই ফ্রি.
3. Left column **ফিল্টার**: ডাক্তার (মহিলা ডাক্তার, পুরুষ ডাক্তার); সময় (আজ, কাল, এই সপ্তাহে); দাম (500৳ পর্যন্ত, 501৳ থেকে 800৳, 800৳-এর বেশি); মুছে ফেলুন.
4. Right: "24 জন ডাক্তার · আজ ফ্রি সময় আছে", "সাজান: পরবর্তী সময়", **6 cards, 3 x 2**, then "24 জনের মধ্যে 1 থেকে 6", "প্রতি পেজে 6", pages 1 2 3 4.
Card: photo, name with (Sample), degrees, speciality, BMDC chip, পরবর্তী সময়, fee. **No language and no button on the card.**

**At 390:** no intro line; search field without a button; 4 chips (এখন ফ্রি, মেডিসিন, শিশু, নারী ডাক্তার); "24 জন ডাক্তার" and a button ফিল্টার (the panel is not drawn); **4 cards** in one column; one button **আরও দেখুন** in place of page numbers.

States. Empty: "কোনো ডাক্তার পাওয়া যায়নি", "ফিল্টার কমিয়ে দেখুন, অথবা এখনই ডাক্তারের কিউতে যান।", button ফিল্টার মুছুন. Error: "ডাক্তারের তালিকা আনা যায়নি", "নেট সংযোগ দেখে আবার চেষ্টা করুন। জরুরি হলে 999 নম্বরে কল করুন।", button আবার চেষ্টা করুন.

Differences from decision 28: DIFF, page numbers, a total and a page-size choice against previous and next by cursor with no total. DIFF, a sort label against one fixed order. DIFF, search by illness ("জ্বর") against search by name only: the drawn hint must not be copied. DIFF, "free now" chip against no such filter. DIFF, fixed fee bands and today / tomorrow / this week against a fee range and one date. DIFF, the language filter of the plan is not drawn. DIFF, sex as two checkboxes against one value. DIFF, the plan's card shows languages. The empty text sends people to the instant queue, which K6 hides until WP-12.

### WB-05 Doctor profile, 1440
Left: (1) large photo, name, tag Sample, degrees, "মেডিসিন বিশেষজ্ঞ · 10 বছরের অভিজ্ঞতা", "BMDC: Sample · যাচাই করা", "বাংলা ও English", "সাধারণত 5 মিনিটের মধ্যে কল ধরেন", "4.7 · 96টি রেটিং (নমুনা)"; (2) **ডাক্তার সম্পর্কে**, with 6 chips under যেসব সমস্যা দেখেন; (3) 2 review cards.
Right: **সময় বুক করুন**: ভিডিও / অডিও / চ্যাট; 3 days; 6 times; ফি 500৳; button "4:45 PM বুক করুন"; "কল না হলে পুরো টাকা ফেরত। 7 দিনের ফলো-আপ ফ্রি।"

**At 390:** small round photo in the middle, name, two badges; 3 number tiles (4.8 রেটিং, 1,240 কনসাল্ট, 12 বছর অভিজ্ঞতা); **booking before the text about the doctor**; 1 review; a bar at the bottom "500৳, ভিডিও · 15 মিনিট" with button **বুক করুন**.

Error state: "এই ডাক্তার এখন বুকিং নিচ্ছেন না", "অন্য ডাক্তার দেখুন। আপনার আগের বুকিং থাকলে তা ঠিক থাকবে।"

Differences from decision 29: DIFF, no slot picker in WP-10 (WP-12), so the right card holds only the fee rows, the next free time and the button. DIFF, no rating, no reviews, no number of consults. DIFF, years of experience, "picks up within 5 minutes" and the illness chips are in no field of the page contract. DIFF, the fee rows of the plan (kind and mode) are not drawn: one fee only. DIFF, a chat mode is drawn; the contract knows video and audio.

### WB-06 FAQ, 1440 (no 390 frame)
1. **প্রশ্ন ও উত্তর**. "উত্তর না পেলে আমাদের লিখুন, সাধারণত 1 দিনের মধ্যে জবাব দিই।" Search field "প্রশ্ন লিখে খুঁজুন".
2. 6 chips: সব, পেমেন্ট ও রিফান্ড, কল ও নেট, প্রেসক্রিপশন, তথ্যের নিরাপত্তা, পরিবার.
3. **One list of 7 questions**, the first open: ডাক্তার কি সত্যিই রেজিস্টার্ড?; কল না হলে টাকা কি ফেরত পাব?; নেট দুর্বল হলে কী হবে?; আমার কল কি রেকর্ড হয়?; বাবা-মায়ের জন্য কি আমি বুক করতে পারব?; প্রেসক্রিপশন কি ফার্মেসিতে চলবে?; জরুরি অবস্থায় কী করব?
4. App band.

Differences from decision 21: DIFF, topics are chips that filter one flat list; the plan lists topic headings with their questions and has no chips. (Chips can work in the browser, like the search, with no new read.) DIFF, the "1 day" promise and the "write to us" line need a contact page (WP-15).

### WB-07 Blog list, 1440 (no 390 frame)
1. **স্বাস্থ্য পরামর্শ**. "ডাক্তারদের লেখা সহজ বাংলায়। প্রতিটি লেখা একজন ডাক্তার যাচাই করেছেন।"
2. **Topic chips: YES, drawn.** 6: সব (chosen), শিশু, ডায়াবেটিস, মায়ের স্বাস্থ্য, গরমে সাবধান, বয়স্কদের যত্ন.
3. One lead post: large photo, topic badge, title, summary, "ডা. তানভীর আহমেদ (Sample) · 03/12/2026 · 5 মিনিট".
4. **6 cards, 3 x 2**: photo, topic badge, title, "02/12/2026 · 4 মিনিট". No summary.
5. Button **আরও লেখা দেখুন**.

Empty state: "এই বিষয়ে এখনো লেখা নেই", "অন্য বিষয় দেখুন, অথবা ডাক্তারকে সরাসরি প্রশ্ন করুন।", button সব লেখা দেখুন.

Differences from decision 22: the chips above the list agree with the plan. DIFF, every card shows a topic badge; the plan says "the cards of a list show none". DIFF, the lead post is larger; the plan names no lead post. DIFF, cards have no summary, the plan prints one. DIFF, author and reading time are drawn, the plan has neither. DIFF, one button "more" against "Older posts" and "Newest posts". DIFF, the claim "every post is checked by a doctor" must not become a built-in word. DIFF, the "no posts in this topic" state cannot happen in the plan (such a topic is a 404).

### WB-08 Blog post, 1440 (no 390 frame)
One column, 800 wide: topic badge শিশু; H1; author with photo, degrees, BMDC and date 03/12/2026, button **শেয়ার**; photo; text with 2 headings (ঘরে যা করবেন; যখন দেরি করবেন না); red note "এই লেখা সাধারণ তথ্য, চিকিৎসা নয়। জরুরি অবস্থায় 999 নম্বরে কল করুন।"; green band "জ্বর নিয়ে চিন্তা? এখনই শিশু বিশেষজ্ঞের সাথে কথা বলুন।" with button শিশু ডাক্তার দেখুন.

Differences: DIFF, a doctor as author against "Published by {brand}". DIFF, "শেয়ার" against "লিংক কপি করুন". DIFF, health note and emergency line are one red box; the plan has two texts. DIFF, the green band to a speciality is not in the plan (an editor can use a button block). Topic above the title: agrees.

### WB-09 Legal page, 1440 (no 390 frame)
1. Full-width orange bar: "খসড়া · DRAFT · আইনজীবীর যাচাই বাকি। চূড়ান্ত না হওয়া পর্যন্ত এই লেখা ব্যবহারের শর্ত নয়।"
2. Left card **এই পেজে** with 7 links (1. আমরা কোন তথ্য রাখি ... 7. যোগাযোগ) and 3 chips: শর্তাবলি, গোপনীয়তা, রিফান্ড.
3. Right: badge "খসড়া · Draft", H1 গোপনীয়তা নীতি, "সংস্করণ 0.3 · শেষ পরিবর্তন 05/12/2026", sections, grey note.

Differences from decision 23: draft bar and draft mark agree; the words differ (plan: "এই লেখাটি খসড়া। আইনজীবীর অনুমোদনের আগে এটি চূড়ান্ত নয়।"); the mark stands ABOVE the title, the plan says beside it. DIFF, the list "on this page" and the 3 chips are not in the plan. DIFF, version and last change are drawn; the page props of a CMS legal page have neither, and T3 forbids a last change. DIFF, no print button and no consent texts are drawn.

## 5. Topics in the admin (decision 22a)

- **No blog topic page is drawn and no topic picker is drawn.** All frames of page `08 Admin` were listed and its texts searched. AD-40 has only the list and two small states; the post editor itself is not drawn.
- AD-40's list shows one grey line under each title: "Health tips", "Safety", "Using the app". It reads like a topic, but nothing in the file names it so.
- **AD-71 "Video topics and settings" (`118:18845`) is the nearest drawing** and can be the pattern: a table Topic / Status, each row English name, Bangla name and a count, Active or Inactive, up and down arrows, a menu, button "Add topic"; its state "A topic with this name already exists."

## 6. Words: Figma against the plan's glossary

| Meaning | Plan | Figma |
|---|---|---|
| How it works | যেভাবে কাজ করে | কীভাবে কাজ করে |
| Services (title) | সেবাসমূহ | আমাদের সেবা |
| Questions and answers | সাধারণ প্রশ্ন ও উত্তর | প্রশ্ন ও উত্তর |
| Health blog | স্বাস্থ্য ব্লগ | স্বাস্থ্য পরামর্শ |
| Get the app | অ্যাপ নামান | অ্যাপ নিন |
| Next free time | পরবর্তী ফাঁকা সময় | পরবর্তী সময় |
| Female doctor | নারী ডাক্তার | মহিলা ডাক্তার (1440), নারী ডাক্তার (390) |
| Older posts | আগের লেখা | আরও লেখা দেখুন |
| Search the questions | প্রশ্ন খুঁজুন | প্রশ্ন লিখে খুঁজুন |
| No doctor matches | আপনার খোঁজের সাথে কোনো ডাক্তার মেলেনি | কোনো ডাক্তার পাওয়া যায়নি |
| Fee | ফি {amount} থেকে | 500৳ (card, no word) |
| Clear filters | ফিল্টার মুছুন | মুছে ফেলুন (panel), ফিল্টার মুছুন (empty state) |

## 7. Mistakes in the drawings, not to be copied

- WB-05 at 390: all six times carry the chosen tick. Rating and years differ from the 1440 frame of the same doctor (4.8 and 12 years against 4.7 and 10 years).
- WB-04 at 1440: "500৳ পর্যন্ত" and "আজ" are chosen, yet cards of 600৳ and 700৳ and of tomorrow stand in the list.
- WB-01 at 390: the gift icon of the perks card is white on pale yellow and can hardly be seen.
- WB-01 at 1440: the arrow on "সব ডাক্তার দেখুন" points left, like a "back" arrow.
- Doctor cards print BMDC twice (in the degree line and in the chip).
- WB-03: the same heading stands twice, one under the other.
