# verify W10-E1: the content pages of the website (head ce354a8e)

| What | Run | Result |
|---|---|---|
| Red at c14504ba (tests alone) | `out/W10-E1-red.txt` | 67 failed, 215 passed; reasons: missing heading, link, button, text; one missing module |
| Types (both configs), lint, format at ce354a8e | `out/W10-E1-green.txt` | 0, 0, 0, 0 |
| Whole unit suite at ce354a8e | same | 152 files, 1497 tests passed |
| Browser: website pages, site, page weight at ce354a8e | same | 3 files, 140 tests passed |
| Pictures, looked at one by one | `out/W10-E1-shots/` (side/ = beside the drawing) | see hand-back |
| Print, 4 pages from Night | `out/W10-E1-shots/legal-draft-night.pdf` | draft line on every page, no menu, no footer |

The print PDF was made from the page's own HTML and CSS with the text repeated six times (scratch script `w10-e1-held/pdf.mjs`).
The pictures were taken before one last change that touches paper only (space under the title of a printed legal text).
Page weight (gzip, scripts + words + styles, no fonts): home 332 KB, the others 316 to 323 KB; 241 KB of it is the app's own start.

## Words for the native read (new)
| Key | English | Bangla |
|---|---|---|
| `site.home.badge` | Telemedicine | টেলিমেডিসিন |
| `site.home.how_more` | See every step | সব ধাপ দেখুন |
| `site.home.services_more` | See all services | সব সেবা দেখুন |
| `site.home.doctors_more` | See all doctors | সব ডাক্তার দেখুন |
| `site.home.perks_more` | See the perks | সুবিধা দেখুন |
| `site.home.app_note` | For Android phones and iPhone. | Android ফোন ও iPhone-এর জন্য। |
| `site.home.app_android` | Android app | Android অ্যাপ |
| `site.home.app_ios` | iPhone app | iPhone অ্যাপ |
| `site.home.questions_more` | See all questions | সব প্রশ্ন দেখুন |
| `site.home.videos_note` | No sign-in needed | সাইন ইন ছাড়াই দেখুন |
| `site.home.posts_more` | See all posts | সব লেখা দেখুন |
| `site.services.empty_title` | The list of services is being prepared | সেবার তালিকা তৈরি হচ্ছে |
| `site.services.empty_message` | Meanwhile you can look for a doctor. | এর মধ্যে আপনি ডাক্তার খুঁজে দেখতে পারেন। |
| `site.page.doctor_sign_up` | Join as a doctor | ডাক্তার হিসেবে যোগ দিন |
| `site.faq.topics_label` | Choose a topic | বিষয় বেছে নিন |
| `site.faq.all` | All | সব |
| `site.faq.found.one` | {count} question found | {count}টি প্রশ্ন পাওয়া গেছে |
| `site.faq.found.other` | {count} questions found | {count}টি প্রশ্ন পাওয়া গেছে |
| `site.faq.no_match_title` | No question matches these words | এই কথায় কোনো প্রশ্ন পাওয়া যায়নি |
| `site.faq.no_match_message` | Try other words, or see all questions. | অন্য শব্দ লিখে দেখুন, অথবা সব প্রশ্ন দেখুন। |
| `site.faq.show_all` | See all questions | সব প্রশ্ন দেখুন |
| `site.faq.empty_title` | Questions and answers are being prepared | প্রশ্ন ও উত্তর তৈরি হচ্ছে |
| `site.blog.topics_label` | Topics | লেখার বিষয় |
| `site.blog.all` | All | সব |
| `site.blog.empty_title` | There are no posts yet | এখনো কোনো লেখা নেই |
| `site.blog.empty_message` | New posts will appear here. | নতুন লেখা এলে এখানে দেখতে পাবেন। |
| `site.blog.pages_label` | Pages of posts | লেখার পাতা |
| `site.post.share` | Share | শেয়ার করুন |
| `site.post.copy_failed` | The link was not copied. You can copy it from here: | লিংকটি কপি হয়নি। এখান থেকে কপি করতে পারেন: |
| `site.post.note_label` | About this text | এই লেখা সম্পর্কে |
| `site.legal.on_this_page` | On this page | এই পাতায় |
| `site.legal.pages_heading` | Policies and terms | নীতি ও শর্ত |
| `site.legal.consent_intro` | Patients agree to these texts when they open an account. | অ্যাকাউন্ট খোলার সময় রোগীরা এই লেখাগুলোতে সম্মতি দেন। |
| `site.legal.consent_open` | Read the consent texts | সম্মতিপত্র পড়ুন |
| `site.legal.empty_title` | There is no text here yet | এখানে এখনো কোনো লেখা নেই |

## Words changed (G11)
| Key | Bangla |
|---|---|
| `site.services.heading` | আমাদের সেবা |
| `site.faq.heading` | প্রশ্ন ও উত্তর |
| `site.blog.heading` | স্বাস্থ্য পরামর্শ |
| `nav.website.how_it_works` | কীভাবে কাজ করে |
| `nav.website.services` | আমাদের সেবা |
| `nav.website.faq` | প্রশ্ন ও উত্তর |
| `nav.website.blog` | স্বাস্থ্য পরামর্শ |

## W10-E1b (23 Dec, head 055e87d3)
- Red (tests alone, on ce354a8e code): browser 34 failed / 125 passed, unit 1 failed / 20 passed (out/W10-E1b-red.txt).
- Closing run: tsc 0, tsc browser 0, lint 0, fmt 0, unit 152 files / 1499 passed, browser 339 passed / 1 FAILED (out/W10-E1b-green.txt).
- The failure: site-shell.browser.test.tsx asks for the one "group" right after widening to 1280 px; a <details> fold is a group too until the footer redraws. Unpatched 5 of 6 runs fail, patched 6 of 6 pass. Patch NOT applied: out/W10-E1b-site-shell-test.patch.
- Not proven: other browsers than Chromium, a real phone, a page without JS (no server rendering bundle in the repo).
