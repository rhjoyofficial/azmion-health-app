# Verify: a failed write never looks done, the error page always comes, and early answers speak the reader's language

Branch `wp/core-failed-writes`, start a2f16a34 (WP-12a). Orders of 26 and 27 Dec 2026, after walks of the videos (`WALK-W23A-2.md`, N1, and the words of a limit) and of booking (`WALK-W12A-3.md`, finding 4), and an independent review of this branch (`REVIEW-FAILED-WRITES.md`: may be merged, no HIGH). Every repair has a test that was red first, in a commit of its own.

## What was wrong

1. With debug off the server answered 403, 404, 500 and 503 with the error page, also to a write. For Inertia a page is a success, so the page said "Saved" or "The video is approved" about nothing, and what was typed was gone. With debug on nobody saw it, and the tests played plain answers only.
2. With the database down and somebody signed in the error page asked the database for their language and failed itself: 0 bytes, an empty white box.
3. The words of a used-up limit were in the default language of the server, not of the reader: the limit is counted before the language of the request was known.
4. Found by the review (M1): a write went through, and the page behind it was over a limit. The page heard one refusal and said "too many tries" about a payment that was made.
5. Found by the review (M2, L1, L2): a line that died under a write said nothing on most pages; a page that was open too long (419) came back as a success; a list that failed in the background spoke for a write on its way.

## What is there now

| Part | Where | Proof |
|---|---|---|
| A failed write of Inertia gets the plain status, always. The header `X-Dorodi-Keeps-Page` is gone on both sides | `app/Http/Errors/ErrorPages.php` | `FailedWritesTest`, `ErrorPagesTest` |
| One listener says every failed answer in the words of the app, in both languages, never with the white box of Inertia | `hooks/use-failed-answer-toast.ts` | `use-failed-answer-toast.browser.test.tsx`: the real client, 400, 403, 404, 405, 413, 500, 502, 503, 504, a limit, HTML in place of a page |
| An error page (5xx) after the redirect of a write, and any error page after a stale save (409), no longer runs `onSuccess`. Both were found here, not by a walk | the same listener | the same file, "is not done when ..." |
| `fetch()` gives the English words of the framework to nobody | `kit/admin/request-json.ts` | `request-json.test.ts` |
| The error page needs no database, no cache and no session | `SharedUiProps::fromRequestAlone()` | `ErrorPageAloneTest`: database refuses, valkey away, both; signed in and guest; patient, console, admin; full load and visit |
| The language is known on every web route before the sign-in check, the limits and the records of the route can refuse. Pictures have no session: the cookie, else the default, and nobody is asked for | the priority list in `bootstrap/app.php`, `RequestLocale` | `EarlyAnswerLanguageTest`: all 21 limiters, web and API, both languages, against the default of the surface; the limit of invitations; 419; a signed link; another number than the one of the sign-in; the database away; a walk over every web route |
| A limit without a name of ours (`throttle:30,1`, the change of language) says our words too, not "Too Many Attempts" | `ErrorPages` | the same file |
| Every failure names the request that failed: `X-Dorodi-Failed`, with the method. It stands outside everything that can refuse | `app/Http/Middleware/SayWhatFailed.php` | `WhatFailedTest`: the page behind a write with 401, 403, 404, 429, 500, 503; the write itself; before any route (413); and a payment that is made and whose page is over the limit |
| Whose failure it is: each visit marks its own answers. A refused page behind a write means "nobody knows", whatever its status is, for every write of the app | `lib/who-asked.ts`, `use-failed-answer-toast.ts`, `use-limit-toast.ts`, `keeps-page.ts` | the listener's file, `limit-line.test.tsx`, `keeps-page.test.ts`, `use-booking-visit.test.tsx`; a payment with 500, 429, 404 and 403 behind it in `server-fails.browser.test.tsx`; and in `pay-slow-line.browser.test.tsx` the booking that is opened again says that a payment may still be on its way |
| "Pay" on a page that was open too long: the press did nothing, and an earlier payment stays as unknown as it was. A limit on "Pay" itself has the focus | `kit/booking/use-send.ts`, `kit/accounts/limit-line.tsx` | `pay-wish.test.tsx`, `focus.browser.test.tsx` |
| A dead line is said once, for a write and for a page that is opened; a page with words of its own is the only voice | the listener; `useDeadLineToast` of the bookings in the office is gone | the same file |
| A write on a page that was open too long comes back with the error `expired`, so it is no success. Lists of errors leave out the empty one | `ErrorPages::expired()`, `kit/data/stale-write.ts`, twelve places that show errors | `FailedWritesTest`: all 302 routes with 419; a test for `sendAction` and for eight of the twelve places, the other four have the same line (days off, consent log, duties, shifts) |
| 400, 401, 405, 413, 422 and 429 of the framework, opened without Inertia, are the plain page in both languages | `ErrorPages::isBare()` | `ErrorPagesTest` |
| When that page fails too: one plain page in both languages with the same status, "try again", and 999 on the patient side | `PlainErrorPage` | the same file |

## The walk over the write routes

The list of routes has 373 routes that take a write. The walk covers **302**, all of the web group: admin 166, patient (`app`) 78, console 51, and 7 for everybody (sign out, session, second step, freeze, move of a number, language, broadcasting). It makes each of them fail in two places: before anything of the route ran (500), and in place of the controller (403, 404, 500, 503). And each of them is sent from a page that was open too long (419).

Left out are **71**, and a test fails when another kind joins them:

| Routes | How many | Why |
|---|---|---|
| `api/v1/*` | 66 | For the phone app: problem+json, never a page (`ApiErrorContractTest`) |
| `horizon/api/*` | 4 | The pages of Horizon call them, not Inertia |
| `PUT storage/{path}` | 1 | The file store of the framework on a developer PC, signed addresses |

## A fault put in on purpose

The old fault was put back for one run each, and taken out again. Without it all of them are green (8 and 33 in PHP, 23 in the browser at that time).

| The fault | Red | Log |
|---|---|---|
| `ErrorPages` makes the page for a failed write again | the walk, all 5 of its runs over the 302 routes, and 5 in `ErrorPagesTest` | `FW-mutphp` |
| The played server answers like that, and the browser as it was before (an error page after a write is shown) | 7 browser tests: 403, 404, 500, 503, after the redirect, after a stale save, and the next try | `FW-mut2` |
| The played server answers like that, the browser as it is now | 2 browser tests: 403 and 404. For 500 and 503 the browser holds the page back by itself, so nothing looks done even then | `FW-mut1` |
| The language is set late again, and not for a limit without a session | 6 of the new tests: the limit of pictures, the limit with the database away, the walk over the routes | `FW-mut4` |
| Somebody plays the failure of a write as a page in a new test | 6 browser tests, with the words "The real server never answers a failed write with a page" | `FW-mut3` |

The browser tests play the server, so a fault in PHP alone cannot turn them red. What ties the two together is the walk, and a test that compares the statuses on both sides.

## Every `onSuccess` and `onFinish` of the app was read

With a plain answer `onSuccess` is right everywhere. `onFinish` runs always; most only end the busy state. Repaired, because they counted something as done or threw away typed words:

| Place | What it did after a failure |
|---|---|
| The plan of a doctor: save, and remove days off (`kit/schedule/schedule-editor.tsx`) | closed the window, the typed reason was gone |
| The change a doctor asked for (`pages/admin/doctors/tabs/profile.tsx`) | the same |
| Remove a document (`kit/doctors/own-credentials.tsx`) | closed the question as if it were gone |
| Download my data (`pages/patient/account/data-rights.tsx`) | took a failure for "the browser has the file" |
| Upload of a doctor (`kit/doctors/own-upload.tsx`) | said "the file was not sent" also when nobody knows |

The review found six rules that no test held. They have one now: the form of an amount and the question before a price is taken back (`kit/fees/keeps-open.test.tsx`), the form of the roster, the question of a setting on a dead line, the ribbon of the page without a database, and `no-store` on the plain page.

Each `onHttpException` was read too. "Your answer did not reach us" (`booking_find.start.failed_server`) and "This did not reach us" (`booking_find.emergency.safe_failed`) were not true for a refusal; the words are changed.

## Checked

Four rounds: the whole PHP suite before the join of WP-12a (4d3613cf), everything the two touch after it, and the whole PHP suite once more for the order of the middleware (23fc192a), which every web route has; and what the review asked for (below). The first join changed no PHP code. The whole PHP suite did not run a third time, by decision of the lead: CI does it.

| Part | Result | Log |
|---|---|---|
| The whole PHP suite before the join, 675 files | 14,220 passed, 3 skipped, 0 failed | `FW-fw-r01` to `r61` |
| After the join: PHP `Ui` and `Architecture` | 251 passed | `FW-k1` |
| After the join: PHP Booking, all 56 files | 897 passed, 1 skipped | `FW-jfwb-b0` to `b5` |
| After the join: all unit tests | 3,975 passed | `FW-j1` to `j3` |
| After the join: all browser tests, with page weight | 1,349, all green in the end | `FW-w1` to `w7` |
| The whole PHP suite at the end, 676 files, on 23fc192a | 14,256 passed, 3 skipped, 1 failed: `RateLimitTest` expected the language of the process. It asks in English by cookie now (04b6ab12) and is green | `FW-fz-r01` to `r61` |
| **After the review and the join of booking 0fba6d9d:** PHP, 189 files: `Ui`, `Core/Http`, `Architecture`, all of Booking but the load test, and every file that expects a status from 400 to 429 | 3,738 passed, 0 failed | `FW-hz-r00` to `r07` |
| The same: all browser tests, on b40c5d19 | 1,363: 1,362 passed at once; one player of voices was red beside other work and passes alone (14 of 14) | `FW-k6`, `FW-k7`, `FW-k9` |
| The same: all unit tests, in four runs (the office pages of booking are in two of them) | 2,639 + 341 + 1,075 + 9 passed, 0 failed. Two files did not start in the third run, the PC was full; they are the fourth | `FW-k2`, `FW-k8`, `FW-k10`, `FW-k11` |
| The same: types, lint, format, build, Larastan, Pint | no error | `FW-types`, `FW-lint`, `FW-fmt`, `FW-k12`, `FW-s4` |
| Types, lint, format, build, Larastan, Pint | no error | `FW-types`, `FW-lint`, `FW-fmt`, `FW-build` |

In the browser run two were red, both new and wanted: after a stale save, a page that is gone (404) or not allowed any more (403) came with "it worked". That was found while the join was read, and is repaired in the commit after it; the listener, the booking failures and the page weight ran again after it. The other browser files did not.

The full browser run found one more fault of this branch: every write took away the message of a failure, also when there was none, and React drew at once in the middle of a double press on "Pay". It does so only when there is a message now (b40c5d19); `pay-double-press.browser.test.tsx` was red before and is green after.

A payment was looked at by itself: when the server fails, or the page behind the payment fails, the page says once that nobody knows, and the message for the whole app stays silent (`server-fails.browser.test.tsx`, `isSaidOnce`). In the office the failure stands in the window or beside the button, with no message beside it (`admin/bookings` tests).

## Not proven, and left as it is

- Nobody has walked it by hand with `artisan down`, with the database stopped or with garage stopped. The tests run the whole server in the test process and the real client against a played server, not both together.
- With the database away a limit is said only while its number is still in the cache (five minutes); after that the error page comes.
- A database that does not refuse but does not answer either: the page waits for the time limit of the connection once more before it comes. No time limit is set in `config/database.php`.
- When the second step is asked for, some windows close before it. When the write that follows fails, the reason typed there is gone. It said "saved" before; now it says that nobody knows. Closing later is a change of each window.
- A write that went through and leads to a page that is gone (404) or not allowed (403): the page stays and says that nobody knows. Before the review the error page was shown and it counted as done.
- The web server in front of the app does not name the request that failed. A 502 or 504 is "nobody knows" anyway. If it ever refuses with 429 or 403 by itself, a page behind a write is taken for the write.
- A page that was open too long: windows around a bare `router.visit` still close with the notice (withdraw an application, swap a shift, a name of the staff). They say nothing false. 18a keeps them open.
- A used-up limit for a form without Inertia is still problem+json, not a page.
- The error page that comes without the database shows the name and colours of the design, not a changed brand, and the ribbon for sample data.
- A page or a list that asks by itself and fails says so in a message; before it was the white box.

## New or changed Bangla, for the native reader

`feedback.failed_answer.unknown` began with "This did not work" ("কাজটি হয়নি") and then said that nobody knows; since the join with the vault it begins with "Something went wrong". `forms.file.unknown` is gone: a file of the doctor's own page has the words of the vault, `feedback.failed.file`.

| Key | Bangla | English |
|---|---|---|
| `feedback.failed_answer.refused` | কাজটি হয়নি। এটি হয়তো আর এখানে নেই, অথবা আপনার অ্যাকাউন্ট দিয়ে এটি করা যায় না। যা লিখেছেন তা পাতায় আছে। | This could not be done. It may no longer be here, or your account may not do it. What you typed is still on the page. |
| `feedback.failed_answer.unknown` | কোনো একটা সমস্যা হয়েছে। সংরক্ষণ হয়েছে কি না, আমরা জানি না। যা লিখেছেন তা পাতায় আছে। আবার চাপার আগে দেখে নিন, সংরক্ষণ হয়েছে কি না। | Something went wrong. We do not know whether it was saved. What you typed is still on the page. Look whether it was saved before you press again. |
| `feedback.failed_answer.not_opened` | এটি খোলা যায়নি। একটু পরে আবার চেষ্টা করুন। যা লিখেছেন তা পাতায় আছে। | This could not be opened. Please try again in a moment. What you typed is still on the page. |
| `booking_find.start.failed_server` | কাজটি হয়নি। আবার চেষ্টা করুন। | This did not work. Please try again. |
| `booking_find.emergency.safe_failed` | কাজটি হয়নি, তবে আপনি এই পাতা ছেড়ে যেতে পারেন। | This did not work, but you may leave the page. |
| the plain page (`PlainErrorPage`) | এই পাতাটি এখন দেখানো যাচ্ছে না। একটু পরে আবার চেষ্টা করুন। বিপদের লক্ষণ থাকলে এখনই 999 নম্বরে কল করুন বা কাছের হাসপাতালে যান। | This page cannot be shown right now. Please try again in a moment. Danger signs? Call 999 or go to the nearest hospital now. |
