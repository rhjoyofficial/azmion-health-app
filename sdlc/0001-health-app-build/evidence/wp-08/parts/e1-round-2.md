# W8E1R, second round of the patient screens (branch wp/08-e1-round2, base 95bc6b5f)

## Pairs (red commit > code commit)
| What | Red | Code | Red seen |
|---|---|---|---|
| `noted`, lost number words, `phone_move_unavailable` | 2a827c4b | 3a9bcf54 | 10 cases, words or h1 not found (out/W8E1R-red-js.clean.txt) |
| row without a name, request support opened, two dead words | 4347f83a | 3a9bcf54 | 6 cases |
| `own` flag (types, 2 PHP keys, page) | 33aa3740 | c5778529 | 4 page cases + 3 PHP cases "Undefined array key own" (out/W8E1R-red-php.txt) |
| one line of a used-up limit at the form (H6) | e20adbd0 | fb9b057a | 44 of 44 (out/W8E1R-red-limit.txt) |

## How it works
- `kit/accounts/limit-line.tsx`: `LimitLine sending={...}` stands in every form and every confirm dialog of the patient Account pages, lost number, renew consent, the objection page and the freeze page. It takes the words of a 429 only while ITS write is on the way; the next send takes them away. A 429 no line claims (write sent again after the second step, download, "Restore member") goes to the top of the page (AccountPage) and is brought into view.
- Found by the red: removing an allergy or a condition closed its dialog on `onFinish`, so a used-up limit left nothing. Now it closes on success, refusal or second step only (`kit/accounts/health-lists.tsx`).

## Old tests that are wrong now (patches, not applied)
- out/W8E1R-consent-renew-person.test.patch: "nobody is acted for" ran for a dependant; with `own` that is only true for the viewer. Correct case beside it: consent-own.test.tsx. This one case is RED on the head until the patch is applied.
- out/W8E1R-limit-answer.test.patch: the helper `toastOf` expected the words once on the page; they now stand at the form too. Correct case beside it: limit-line.test.tsx "stands beside the toast, once". RED on the head until applied.

## Words for the native read (Bangla)
- number_move.noted_title: আমরা সাপোর্ট টিমকে জানিয়েছি
- number_move.noted_body: অনুরোধটি এখনো বন্ধ হয়নি। আরেকজনও বলছেন, অ্যাকাউন্টটি তাঁর। কিছু বদলানোর আগে আমরা দুই নম্বরেই ফোন করব।
- number_move.noted_next: এই ফোনটি চালু রাখুন এবং আমাদের ফোন ধরুন।
- lost_number.done_silence (L-8): 3 দিনের মধ্যে কোনো খবর না পেলে নম্বরগুলো মিলিয়ে দেখে আবার অনুরোধ পাঠান, অথবা সাপোর্টে ফোন করুন।
- lost_number.done_pin: অ্যাকাউন্টটি নতুন নম্বরে এলে সেই নম্বর দিয়ে সাইন ইন করুন। তখন নতুন একটি পিন সেট করতে বলা হবে।
- accounts_errors.phone_move_unavailable: এই নতুন নম্বরে আগে থেকেই একটি অ্যাকাউন্ট আছে, তাই অন্য অ্যাকাউন্ট এই নম্বরে আনা যাবে না। অন্য একটি নতুন নম্বর দিন, অথবা সাপোর্টে যোগাযোগ করুন।
- consent_person.optional_intro_own: এটি আপনার নিজের বিষয়ে। সম্মতি দেওয়া বা না দেওয়া আপনার ইচ্ছা। আপনার সেবা আগের মতোই থাকবে।
- access_log.no_name: যিনি খুলেছেন তাঁর নাম এখানে দেখানো যাচ্ছে না।
- data_rights.no_cancel: এই অনুরোধ এখান থেকে বাতিল করা যাবে না। কোনো প্রশ্ন থাকলে সাপোর্টে যোগাযোগ করুন।

## Findings for others
1. SERVER PROP MISSING: the objection page in state `confirm` is not told that the request is a way back. Its words "The request is stopped. Your account stays on this number." are then false; the press leads to `noted`. Needs one flag (for example `returns: boolean`), then the words.
2. The Bangla L-8 sentence is NOT in verify-W8D2.md (searched all of wp08-scratch); verify-W8D2.md and verify-C.md have no block "E1". The Bangla above is mine.
3. "3 days" is fixed in the words; the setting phone_move_wait_hours can be 72 h.
4. The notice texts say "আমার তথ্য" / "My data"; the tab is called "আমার ডেটা অধিকার" / "My data rights".
5. kit/auth (shared, not touched): a 429 on the step-up dialog's own POST has only the toast; useStepUp sends the write again without a busy signal.
6. kit/navigation/website-footer.tsx (shared, not touched): at 390 px the link columns overlap and leave the screen on every website page; 360 px is fine, so the 360 test does not see it. The branches of healthcare-app-wp10-e1 and -e2 have a rebuilt footer; not checked there.
7. Base, not from this round: tests/Architecture/PolicyScopeTest (PhoneChangeRequestPolicy not in the list) and QueuesTest (queue `reports`); 10 type errors in staff test files (accounts-admin.ts, lookup, phone-move, phone-moves), which are E2's.

## Checks
- node_modules: lockfile equal to pnpm-lock.yaml, no install run.
- vitest: pages/patient, pages/website, kit/accounts, hooks 913 of 917 (out/W8E1R-green-js.txt); the 4 were the two list dialogs (fixed), one fault of my own test (fixed before its push) and the old test above. After the fixes kit/accounts, pages/patient/account, limit-answer, use-limit: 748 of 750 (out/W8E1R-green-js2.txt), the 2 are the old tests above. With both patches applied for the run: 69 of 69 (out/W8E1R-patched.txt).
- axe (jsdom) in bn/en, Light/Night on every new state; in Chromium with real colours in account.browser.test.tsx (all its cases green, 360 px, bn large text and en; out/W8E1R-browser.txt, run before the last change of health-lists.tsx).
- PHP: OptionalConsent, DependantReConsent, AccountsPagesContract, LangPlaceholders, tests/Architecture 102 of 104 (out/W8E1R-green-php.txt), the 2 are point 7; the three SupportNumberMove files: out/W8E1R-php-move.txt.
- Lint 0, fmt clean, types: browser project 0, first project only the 10 errors of point 7. Pint clean.
- Pictures at 390 (bn, en) and 1440 (bn) looked at: node_modules/.cache/dorodi-evidence/wp-09/W8E1R-*.png, sheets out/W8E1R-sheet1..3.png. Not at 1440 in English.
- Not proven: pages against the real server, a real 429, a reload after a download in a real browser.

## W8E1R2: the way back on the objection page (finding 1 above, closed)
Red f826cb77 (PHP 16 failed: no prop `returns`; vitest 6 failed: no words) > code 01ba8550. Base: merge bf3332e7 of wp/08-accounts (ba44785e). The two old tests above were patched by the lead in 5238364b.
- `returns` = ObjectToNumberMove::isWayBack: in confirm the MARK decides (ReturnMark::stands), not the column, because without the mark the press does stop the request; in moved the column; always true in noted, false in done and invalid.
- Gives nothing away: the text with the link (accounts.phone_return_requested) already says it. The page does not say that the account is locked.
- PHP: out/W8E1R2-php-a.txt 79 of 79, -b 56 of 56, -c 183 of 184 (QueuesTest, queue `reports`, base). vitest pages/website + limit-line 103 of 103. Browser (360 px, axe, real colours) 121 of 121 with the 12 pictures. Pint, Larastan (2 files), lint 0; types only E2's 10.
- Pictures looked at: out/W8E1R2-sheet1.png (390), -sheet2.png (1440).
- Not run: AccountsD2RaceTest (byLink is unchanged). Not proven: the page against the real server.
- Words for the native read: the 10 keys accounts.number_move.return_* in bn.json.
