# WP-09 screens beside Figma (plan-WP-09 step 5)

Made by `apps/server/resources/js/pages/admin.browser.test.tsx` (`KIT_RECORD_EVIDENCE=1 pnpm test:browser`), the WP-07 method: each page rendered in headless Chromium with props that satisfy `types/admin-pages.d.ts` (fixtures in `kit/test/admin-fixtures.ts`), full-page PNG. Every shot first asserts the page fits its width (no sideways scroll; a wide table may scroll inside its own region, `kit/test/browser-shots.ts`).

- Main state of each page: bn and en, Light and Night, and text at 130 %, all at 1440.
- Extra states (empty, error, refused, stale, step-up, editor, history, read-only, compare, contrast): bn and en, Light, 1440.
- AD-03 also at 360 (CR-15): the home and the open menu drawer, bn and en.
- Figma PNGs: `figma/` (index and the Figma-vs-spec list: `figma/frames.md`). Name: `<FRAME>-<width>-<locale>[-state].png`; `HISTORY-*` (record history page of step 4) has no frame.
- 242 shots each round. Round 1 (24b9185) = the first green run of the test (09975dd). Round 2 (940499d) = after the fixes below; 201 of 242 PNGs changed (the heading size alone touches every page with a card). Owner's round re-shoot (f07a10a) = after D3 to D5 below; 74 of 242 PNGs changed.
- Where Figma and the plan differ, the plan wins (`figma/frames.md`, "Figma vs spec", items 1 to 13). Figma has no 360 frame, no Night frame and no bn frame: those shots were read for fit, reading order and words only.

## Round 1 findings (R1-n)

| # | Where | Found | Outcome |
|---|---|---|---|
| R1-1 | every admin card (AD-03 "Your menu", AD-07 permission set, compare parts, settings cards) | card headings used the 36 px page title style; Figma card titles are small | Fixed (8acce56): h2 size; CMS block headings at the strong body size |
| R1-2 | sidebar user card, every page | under the name it says "Staff" / "স্টাফ"; Figma shows the role name ("Admin", "Operations staff") | Kept: the shared props carry only the active role code (SharedUiProps); a role name needs a server prop. Owner's round D1: after merge, on main |
| R1-3 | rule import, area import, brand logo, CMS picture | native file inputs show the browser's own "Choose File / No file chosen" (English on bn pages); the schedule field shows the browser's "mm/dd/yyyy" | Done (owner's round D3): kit FilePicker with Bangla words on the four file fields (red 6f1c99a, a6b7c25, look 2e7aa73); the date field stays native (his word) |
| R1-4 | AD-07 roles list | holders said "40 staff" for Patient and "12 staff" for Doctor | Fixed (8acce56): "1 person / 3 people" (bn "{count} জন"), plural words `admin_roles.holders.one/.other` |
| R1-5 | AD-08 staff list | last sign-in wrapped "am" to a second line | Fixed (8acce56): one line |
| R1-6 | 7 sheet forms (invite, rule entry, area edit, CMS new entry, duplicate role, rule data draft, staff detail) | the form touched the left and right edges of the sheet | Fixed (8acce56): 16 px inside the sheet |
| R1-7 | AD-08 bn | the status chip "লক করা" wrapped inside the badge | Fixed (8acce56): one line |
| R1-8 | AD-25 import, AD-26 entry, AD-33 refused | server refusal words are English only on bn pages, some with a raw key ("payments.platform_fee_bp must be ...", "The label bn field is required.") and basis points while the field shows percent | Kept: Core words (SettingType problems, CSV import, Laravel attribute names) shared by every WP; proposed to the lead (S5-1). Owner's round D2: one pass on main before launch |
| R1-9 | AD-26, AD-27, AD-35 entry rows | the four action buttons stacked in one column, rows very tall | Fixed (8acce56): two by two |
| R1-10 | AD-39 order field | help text said "slug" | Fixed (8acce56): "web address" |
| R1-11 | all 11 reason dialogs (minimum 1 character) | "Write at least 1 characters." and "1 more character needed." | Fixed (red 547158f, fix c0b7655): Figma AD-33 words "Type a reason. Changes without a reason are not saved." and "Type a reason first." (`feedback.confirm.reason_hint_any`, `reason_missing`, bn and en); a minimum above 1 keeps the count |
| R1-12 | CMS editor (AD-40 editor, AD-39 editor) | the menu marked Home, not Blog or Website pages | Fixed (red 547158f, fix c0b7655) |
| R1-13 | AD-38 preview | the preview kept the old colours after a change (tokens set on a child do not re-resolve the derived scale), and the logo petals vanished on the primary bar | Fixed (red 547158f, fix c0b7655): `[data-brand-scope]` block in `app.css` repaints the preview from the answered scale, Light and Night; the logo sits on a small light tile there |
| R1-14 | AD-32 FIN, bn with Bangla digits | percent stays Latin ("20.00 %") while taka turns to Bangla digits | Done (owner's round D4): a percent follows the digit mode taka uses (red b568baa, 04b7756) |
| R1-15 | AD-25 and AD-32 at 130 % | the entries table scrolls inside its own box; the Actions column needs a sideways scroll inside the table | Kept: the page itself fits; accepted by the fit rule. Owner's round D5e: no change |
| R1-16 | AD-38 stale | warning tone Alert; the settings stale Alert is danger tone (same words) | Done (owner's round D5a): danger tone, announced (red 42231a3, 71bee84) |
| R1-17 | AD-32 FIN editor | the catalogue line still says "in basis points (2000 = 20%)" while the value shows 20.00 % | Done (owner's round D5d): the page shows percent words for each percent key (`admin_settings.percent_help.<key>`); the catalogue text is unchanged (red 42231a3, c078f97) |
| R1-18 | AD-34 empty | the empty state sits on the page with no card (other pages put it in a card) | Done (owner's round D5b): inside a card (red 42231a3, db56db0) |
| R1-19 | record history page (HISTORY) | the menu marks Home | Done (owner's round D5c): the page marks the subject's own menu item, or none; never Home (red 42231a3, 939a12f) |

Round 1: 19 findings, 10 fixed (R1-1, 4, 5, 6, 7, 9, 10, 11, 12, 13), 9 kept with the reason above; the owner's round then did 6 of the 9 (R1-3, 14, 16, 17, 18, 19), and R1-2, R1-8 and R1-15 stay as he decided. Also seen and not findings: AD-38 token and pair names show as codes on bn too (Figma shows codes); record history action names as words of the code (F-4, known).

## Fixed in round 2

- Every R1 fix above was re-shot (940499d) and read again beside Figma, all pages, both languages, Night and 130 %: no new defect in the shots, so the rounds stop at 2.
- R2-1 (words, found reading the round 2 bn words against the binding glossary): the server words of `admin_access` (refusals and toasts of roles and staff) said "ভূমিকা" for role, "কর্মী" for staff, "সেভ" for save, "বন্ধ / খোলা" for lock / unlock, and Bangla digits ("২ থেকে ৮"). The plan glossary says দায়িত্ব, স্টাফ, সংরক্ষণ, লক / আনলক, and the word rule says Latin digits. 27 words changed (26 in `admin_access/bn.json`, 1 in `admin_staff/bn.json`); no test asserts them; LangPlaceholdersTest green.
- S5-D1 (behaviour, found by journey 18): after a stale save the form kept the stale ticks or typing, because Inertia 3.11 repeats the refused write's options (preserveState true) on the 409 redirect visit. Proven in Chromium with the real Inertia client (red 33f61f6, 1 failed) and in jsdom for the other write paths (red b2fca56, 3 failed). Fixed (6e00c04): `kit/data/stale-write.ts` `keepUnlessStale`, used by the shared write path (every useAdminRun write: roles, settings, brand, staff, rules publish, invites, areas), the staff name and title, and the area edit. The CMS editor draft and order keep the typing on purpose (kit README allows a long-typing form to keep its copy; plan line 89).

## One line per page

Bangla words: the main words of each page for Joy to read (all words of the page are in its shots).

| Page | Shots | Figma | Round 1 found | Fixed (round 2, owner's round) | For Joy's eye |
|---|---|---|---|---|---|
| admin/home | AD-03-1440-{bn,en}-{adm,ops,ce,ml}, night, text130; AD-03-360-{bn,en}-{adm,drawer} | AD-03 (4 frames) | R1-1, R1-2 | R1-1 | no stat tiles (F-3: no data or prop yet); menu = the role's permissions; sidebar says "Staff" (R1-2). Bangla: স্বাগতম, {name}; আপনার মেনু |
| admin/roles (index, show) | AD-07-1440-*, role, fixed, no-health, refused, stale, step-up | AD-07 | R1-1, R1-4 | R1-1, R1-4, S5-D1 | Figma two-pane list drawn as table + role page (F-A6); no letter chips, health badge instead (F-A3, S4-UI-2 "O, own record only"). Bangla: দায়িত্ব ও অনুমতি; অনুমতির সেট; দায়িত্বের কপি তৈরি করুন; অনুমতির ছক অনুযায়ী নির্দিষ্ট; কখনো স্বাস্থ্য তথ্য নয়; {count} জন |
| admin/staff (index, show, approvals, invite sheet) | AD-08-1440-*, detail, approvals, approvals-empty, empty, error, invite, ops | AD-08 | R1-5, R1-6, R1-7 | R1-5, R1-6, R1-7, R2-1 | no Export, no bulk tick (F-A5, S4-UI-1); invite is a sheet (F-A1); roles one at a time (F-A4); approver picker (F-A2); "Waiting approvals" menu item (S4-2); phone masked. Bangla: স্টাফ ব্যবহারকারী; স্টাফকে আমন্ত্রণ জানান; বাধ্যতামূলক (দায়িত্ব); অ্যাকাউন্ট লক করুন; দ্বিতীয় অ্যাডমিনের অপেক্ষায় থাকা পরিবর্তন |
| admin/rules medicine (AD-25 list, editor, compare) | AD-25-1440-*, editor, compare, empty, error, refused, review, step-up | AD-25 | R1-1, R1-3, R1-8, R1-15 | R1-1 | publisher column added (plan decision 12, Figma item 2); flag name `system.sample_mode` (Figma item 1); CSV line words from the server stay English (R1-8); kit file picker (D3). Bangla: নিয়মের তথ্য; নমুনা নিয়ম: আসল রোগীর জন্য নয়; ফাইল থেকে আনুন; চালু সংস্করণের সাথে তুলনা করুন; প্রকাশ করুন |
| admin/rules danger signs (AD-26) | AD-26-1440-*, editor, refused | AD-26 | R1-8, R1-9 | R1-9 | same version list and editor as AD-25 (F-R3, Figma item 3); refused field uses the raw column name (R1-8). Bangla: বিপদের লক্ষণ; এন্ট্রি সংরক্ষণ করুন |
| admin/rules critical values (AD-27) | AD-27-1440-*, editor | AD-27 | R1-9 | R1-9 | same editor as AD-25 (F-R3). Bangla: বিপজ্জনক মাত্রা |
| admin/rules helplines and hospitals (AD-35) | AD-35-1440-*-{helplines,hospitals}, editor, empty | AD-35 | R1-9 | R1-9 | two pages, one per kind (F-R3); under Settings in the menu (S4-3); the table fits 1440 (Figma clips it, item 4). Bangla: হেল্পলাইন; হাসপাতাল |
| admin/settings (AD-32 list, editor, history) | AD-32-1440-*, editor, history, ce, fin, fin-editor | AD-32 | R1-1, R1-14, R1-15, R1-17 | R1-1, D4, D5d | search, scope filter and overrides added (Figma item 5); fee edited as percent (item 7); brand rows read-only with a link (item 6); percent in the digit mode (D4) and percent help words (D5d). Bangla: সেটিংস; মান বদলান; আলাদা মান; নির্ধারিত পরিবর্তন; এই মানটি আবার ব্যবহার করুন; পরে কার্যকর করার সময় ঠিক করুন |
| setting change confirm (AD-33) | AD-33-1440-*, refused, no-reason, stale, step-up | AD-33 | R1-8, R1-11 | R1-11, S5-D1 | schedule field and PIN step added (Figma item 8); server problem words English (R1-8). Bangla: {name} বদলাবেন?; পরিবর্তনের কারণ; কারণ লিখুন। কারণ ছাড়া কোনো পরিবর্তন সংরক্ষণ হয় না।; আগে কারণ লিখুন।; অন্য কেউ এটি পরিবর্তন করেছেন। আবার লোড করে চেষ্টা করুন |
| admin/areas (AD-34) | AD-34-1440-*, districts, empty | AD-34 | R1-1, R1-3, R1-18 | R1-1, R1-6, S5-D1, D3, D5b | tree of division, district, upazila over the flat Figma table (Figma vs spec 14 of frames.md); "All divisions" link (F-C3); empty in a card (D5b); kit file picker (D3). Bangla: সেবার এলাকা; সেবা আছে / আংশিক সেবা / সেবা নেই; সেবার এলাকা সংরক্ষণ করুন |
| admin/brand (AD-38, history) | AD-38-1440-*, history, contrast, stale | AD-38 | R1-3, R1-13, R1-16 | R1-13, S5-D1, D3, D5a | logo PNG only (Figma item 9); link token pairs (item 10); stale danger (D5a); kit file picker (D3); token codes on bn. Bangla: ব্র্যান্ড; পণ্যের নাম / বাংলা নাম; লোগো / রং; প্রিভিউ; রঙের পার্থক্য কম: পড়া কঠিন |
| admin/cms pages (AD-39 list, editor, legal) | AD-39-1440-*, editor, empty, refused | AD-39 | R1-3, R1-10, R1-12 | R1-10, R1-12, D3 | order read-only on the list, set in the editor (F-C1); no approval step (Figma item 12); no image delete (F-C2); list items plain lines (F-C4). Bangla: কনটেন্ট; পেজ / প্রশ্নোত্তর / আইনি / ব্লগ; খসড়া সংরক্ষণ; এখনই প্রকাশ; নির্দিষ্ট সময়ে প্রকাশ; আইনি খসড়া; ওয়েবসাইটে ক্রম |
| admin/cms blog (AD-40 list, editor) | AD-40-1440-*, editor, empty | AD-40 | R1-3, R1-12 | R1-12, D3 | no "Checked by" column or medical check step (Figma item 12); newest 20 versions in the editor (E-9). Bangla: ব্লগ; সংস্করণ; প্রকাশ বন্ধ |
| record history (step 4) | HISTORY-1440-*, empty | none | R1-19 | D5c | action names as words of the code (F-4); the menu marks the subject's own item, never Home (D5c). Bangla: {name}-এর ইতিহাস |

## For Joy's eye (decisions that are his, in short)

He decided all of these on 21 Dec: see "Owner's round (21 Dec)" below.

1. Sidebar shows "Staff" instead of the role name (R1-2): give the shell a role name prop?
2. Server words on bn pages are English (R1-8, S5-1): translate the Core problem words (settings, CSV import, field names) in one pass.
3. Native file inputs and the date field show browser words (R1-3, S5-3): a kit file picker?
4. Bangla digit mode: percent Latin, taka Bangla (R1-14).
5. Small looks: AD-38 stale tone (R1-16), AD-34 empty with no card (R1-18), history page marks Home (R1-19), tables at 130 % scroll inside (R1-15), FIN line says basis points (R1-17).
6. The word "role": pages and now server words say দায়িত্ব (plan glossary), but older words outside WP-09 still say ভূমিকা (`permissions.foundation.roles.manage`, `nav.demo.finance`, settings catalogue role lines) and কর্মী for staff (S5-4).
7. Known departures, not re-opened: F-1 to F-4, F-A1 to F-A6, F-C1 to F-C4, F-R1 to F-R6, F-S1, F-S2, E-1 to E-9, S4-1 to S4-10, S4-UI-1, S4-UI-2, and `figma/frames.md` Figma vs spec items 1 to 13.

## Owner's round (21 Dec)

His word on the list above: "follow recommendations". Each change was test first (red commit alone, then the code); the shots were then re-recorded (f07a10a, 74 PNGs) and read again, bn and en.

| # | Item | His decision | Commits |
|---|---|---|---|
| D1 | sidebar role name (R1-2) | not now: a small change on main after WP-08 and WP-09 both merge | none (carried) |
| D2 | Core server words into Bangla (R1-8, S5-1) | not now: one pass on main before launch | none (carried) |
| D3 | native file inputs (R1-3, S5-3) | a kit file picker with Bangla words for the four WP-09 file fields; the date field stays native | red 6f1c99a (8 failed), a6b7c25, look 2e7aa73 |
| D4 | percent digits (R1-14) | a percent follows the digit mode taka uses | red b568baa (1 failed), 04b7756 |
| D5a | AD-38 stale tone (R1-16) | danger tone, like the settings one | red 42231a3 (D5 file set, 11 failed), 71bee84 |
| D5b | AD-34 empty (R1-18) | inside a card | red 42231a3, db56db0 |
| D5c | history page marks Home (R1-19) | never Home: the subject's own menu item, or none | red 42231a3, 939a12f |
| D5d | FIN help line in basis points (R1-17) | percent words for a percent key; the settings catalogue text unchanged | red 42231a3, c078f97 |
| D5e | tables at 130 % scroll inside (R1-15) | no change | none |
| D6 | old words ভূমিকা / কর্মী outside WP-09 (S5-4) | not now: done with the D2 pass | none (carried) |

- D5a carried by the lead to the CMS editor (AD-40): its stale Alert had the same warning tone and now takes the danger tone, announced, like settings and brand (red 0baa262, 2 failed, en and bn; d036a74). No shot shows it (the screenshot test has no AD-40 stale state); the jsdom test is the proof (`pages/admin/cms/stale-tone.test.tsx`).
- The file picker keeps each field's accept list and size rule as before (the input is the real file input, see-through over the kit button; keyboard and screen readers reach the input itself).
- The HISTORY shots did not change: their subject is a role, and Roles was marked before and after. The CMS entry case (no item marked) is proven in jsdom (`pages/admin/history-menu.test.tsx`).
- The re-shoot also caught up AD-07-1440-bn-refused with the R2-1 word (দায়িত্ব); six shots that differed by under 30 pixels of rendering noise were left as they were.

## Journeys (plan-WP-09 Proof "Screens")

Browser file A = `apps/server/resources/js/pages/admin-journeys.browser.test.tsx` (Chromium, real pages, the kit's Inertia router stubbed: each write is recorded and answered as the server answers, PIN prompt included). Browser file B = `apps/server/resources/js/pages/admin-stale-save.browser.test.tsx` (the real Inertia client and a fake HTTP server). Server file S = `apps/server/tests/Feature/Admin/Wp09JourneyServerTest.php` (written in step 5 where no route test proved the server side). Time is the TestClock in the PHP tests; the browser harness has no server time, so the "before its minute and after" half of journey 14 is proven in S.

| # | Journey | Browser (file, test) | Server (file, test) |
|---|---|---|---|
| 1 | ADM changes a money setting, is asked for the PIN, sees it in history, uses an old value again | A, "1. ADM changes a money setting and is asked for the PIN, sees the change in the history, and uses an old value again" | AdminSettingsRoutesTest "saves a value with a fresh step-up and goes back to the editor with a toast", "asks for a step-up first on a key that needs one, and saves nothing", "starts the editor with an old value from the history ("Use this value again")", "shows the history newest first, with cancels marked ..."; SettingsStepUpEnforcementTest |
| 2 | ADM schedules a change, cancels it, makes another; the cancelled value never returns | A, "2. ADM schedules a change, cancels it, makes another change; the history marks the cancelled one" | SettingsCancelTest "never brings a cancelled value back: schedule, cancel, set now, read after the instant (review R3)"; AdminSettingsRoutesTest "schedules a value from a Dhaka wall-clock time", "cancels a scheduled change, and answers 404 for a change of another key" |
| 3 | ADM adds an area override and removes it | A, "3. ADM adds an area override and removes it" | S "journey 3: ADM adds an area override through the editor and removes it again"; SettingScopeTargetsTest "finds areas by either name ..." |
| 4 | ADM changes a PIN limit and is asked for the PIN | A, "4. ADM changes a PIN limit and is asked for the PIN" | SettingsStepUpEnforcementTest "asks a fresh step-up, class role, for each of the 13 sign-in limits ..."; AdminSettingsRoutesTest "asks for a step-up first ..." |
| 5 | FIN sees money settings read-only, no Save | A, "5. FIN sees the money settings read-only, with no Save" | AdminSettingsRoutesTest "refuses every write of a reader who may see the value but not edit it (FIN on a money key)"; SettingsVisibilityTest "lists on AD-32 exactly what the table lets each settings reader see, with the right flags" |
| 6 | CE sees only coverage.outside_text among settings, and the CMS menu | A, "6. CE sees only coverage.outside_text among the settings, and the content menu" | SettingsVisibilityTest (same test); SampleDataTest "shows each of the 14 logins exactly its admin menu ..."; CmsVersionsTest "opens the CMS to CE and ADM only" |
| 7 | ML drafts, imports a medicine CSV with two bad lines and sees both, fixes, confirms the replace, compares, publishes with the PIN, sees "Sample rules" | A, "7. ML drafts a version, imports a medicine CSV with two bad lines, fixes it, confirms the replace, compares, and publishes with the PIN; the Sample rules badge shows" | RuleSetImportTest "lists every bad line with its number and messages, and writes nothing", "asks to confirm the replace when the draft holds entries, then replaces them", "sends the line problems back to the page, each under its line"; RuleSetDiffTest "lists added, removed and changed entries ...", "sends the diff page of the contract ..."; RuleSetAuthorisationTest "lets the medical lead draft, write entries, submit, send back and publish with a fresh step-up", "asks the step-up on the publish route before anything runs, and publishes with it" |
| 8 | ADM saves a brand colour and the support phone; the next page load uses them; the brand history shows the save | A, "8. ADM saves a brand colour and the support phone; the next page load uses them, and the brand history shows the save" | S "journey 8: ADM saves a brand colour and the support phone; the next page load and the app config use them, and the history shows the save"; BrandSaveTest "saves the changed keys in one transaction with one reason, moving brand_version by the number of keys"; BrandStyleTest "shows an admin colour in the style of the next page load, with no rebuild" |
| 9 | A low-contrast colour cannot be saved | A, "9. a low-contrast colour cannot be saved" | BrandSaveTest "refuses a save whose colours fail a contrast pair, even one check 14 does not list" |
| 10 | ADM invites a staff member, who appears with the name and "Required (role)"; no admin role offered | A, "10. ADM invites a staff member, who appears in the list with the name and "Required (role)"; the invite offers no admin role" | InviteStaffTest "invites through POST /admin/staff, refuses a number typed differently twice, and is ADM only", "never gives ADM, or a role that holds foundation.roles.manage, at invite"; S "journey 10: the invite route never gives the admin role, whatever the form sends" |
| 11 | ADM ticks a permission for OPS with the PIN; a health permission outside the ceiling cannot be ticked | A, "11. ADM ticks a permission for OPS with the PIN; a health permission outside the role ceiling cannot be ticked" | RolePermissionsTest "saves through PUT /admin/roles/{role}/permissions, and refuses an old page, a missing step-up and a non-admin"; RoleCeilingTest "refuses a health key whose matrix cell does not grant the role, and writes nothing"; S "journey 11: the role route refuses a health key outside the ceiling and writes nothing" |
| 12 | The ADM role shows its set read-only | A, "12. the ADM role shows its set read-only" | RolePermissionsTest "never edits the admin role (fixed by the matrix) and writes nothing", "shows a role: ADM read-only, ..."; S "journey 12: the role route never changes the admin role" |
| 13 | The CE role shows health permissions greyed out | A, "13. the CE role shows the health permissions greyed out" | RoleCeilingTest "answers the ceiling per role and key in RoleCeiling (the page marks the same keys)"; RolePermissionsTest "shows a role: ADM read-only, health keys outside the ceiling marked, sign-in keys protected" |
| 14 | CE writes a post with a link and an image, schedules it; not on /api/v1/cms/posts before its minute, on it after | A, "14. CE writes a post with a link and a picture and schedules it" | S "journey 14: a scheduled post is not on /api/v1/cms/posts before its minute and is from it"; CmsScheduleTest "puts a never-published post live at its minute"; CmsBlocksTest "stores the rebuilt link and the normal form through the route ..."; CmsImageTest "lets CE and ADM upload with no step-up, and nobody else" |
| 15 | CE publishes new terms; the page shows "Legal draft" again | A, "15. CE publishes new terms and the page shows "Legal draft" again" | CmsLegalDraftTest "sets the flag again when CE publishes a new version after an ADM clear" |
| 16 | CE gives two FAQ entries an order number; both language rows show it | A, "16. CE gives two FAQ entries an order number and both language rows show it" | CmsEntryOrderTest "writes the number on both language rows with one audit row, for CE and ADM", "writes only the rows of the same kind and slug" |
| 17 | OPS turns a district off; its upazilas show off | A, "17. OPS turns a district off and its upazilas show off" | AreasCoverageTest "switches a district off over every upazila below it, keeps the division on, one audit row per area changed", "serves the new coverage through the bound reader ..." |
| 18 | Two admins open one role; the first saves; the second save comes back on the same page with the fresh values and the words | B, "a stale role save comes back on the same page with the fresh ticks, the words, and the fresh version for the next save"; jsdom `pages/admin/stale-save-fresh-values.test.tsx` (the other write paths) | S "journey 18: a stale role save from the page goes back to the role page, which then has the fresh ticks, the fresh version and the words"; RolePermissionsTest "stale case 1: ..."; Wp09RaceTest "Access: two saves of one role from the same page: the second is stale_write"; StaleWriteTest "sends an Inertia form back to its page with 409, and the page then has the words" |

All 18 journeys are proven in Chromium and on the server. Journey 18 found S5-D1 (fixed). Limits: the browser journeys 1 to 17 answer writes the way the server does but do not call it (the server half is the right-hand column); the FAQ order of journey 16 is proven on the server with the service kind (same code path per kind and slug).
