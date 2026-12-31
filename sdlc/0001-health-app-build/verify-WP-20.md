# Verify: WP-20a, our own AI service, the brief for the doctor, the page of the office

Reads `plan-WP-20.md`. Branch `wp/20a-ai-service`, 28 to 30 Dec 2026. PHP ran in one-off containers on test databases of this package alone. Nothing called a company outside; there is no key, and every word in the tests is made up.

| What | Result |
|---|---|
| Python tests of the service (150), ruff, mypy strict | green |
| Nine guards of the service broken on purpose, one by one (signature, age of a call, what is remembered after a start) | each is caught by a test |
| Walls of the container from inside (no way out, no right, nothing can be written, two secrets only, limits, no door) | 9 of 9 |
| Our server against the real container (`AiServiceContainerTest`) | 3 of 3 |
| Migration 020000: up, down, up again, the guards, the indexes with 500 rows | 146 of 146 |
| What the patient takes back, the brief, the page of the office, the health check | red first: 30 of 57; then 57 of 57 |
| Five main rules of the PHP side broken on purpose in six ways, one by one: an unsigned answer is believed (4 tests red), the DELETE goes out before the answer is stored (6), a 401 ends the task (2), the money of the day is not asked (1), the answer stands in the log (1), the message of the connection stands in the log (1) | 6 of 6 are caught |
| Races with two real connections, READ COMMITTED and REPEATABLE READ | 14 of 14 |
| The pages in a real browser (Chromium): the doctor's bookings with the brief, the office page of the AI also when it is away; 360 and 1440, bn and en, day and night, text of 130 %, axe with contrast | 40 of 40 |
| The job `ai` on GitHub (Linux), first run 52709818853: the Python tests, the image, the walls | green, 9 of 9 walls |
| Larastan over AI, Booking, Calls, Health, Crypto; Pint | no error |

## Not proven

- The first tests of the PHP client, the brief and the office page (commits d9e53434c to 2286d3139) were not seen red as a whole: `SignatureTest` cannot be loaded without the code, so that run stopped there.
- A real AI, real sound, a real doctor: none was tried. The practice AI hears nothing and answers from prepared scripts.
- The page in a real browser was not walked by a person.

# Verify: WP-20b, the AI that listens to the call and prepares the doctor's papers

Branch `wp/20b-listen`, 31 Dec 2026, with `wp/join-11` merged. Practice answers only: the reader of the sound stays shut while an AI company is outside. "Red" means the tests failed for the right reason on code without the thing they ask for; the runs are on GitHub.

| What | Red | Green |
|---|---|---|
| The text of a call and the three drafts on the server | run 52892788488, before the code | run 52924884352 |
| What the doctor said is proven by a line of the doctor's own track (`DoctorSaidTest`) | run 52924793199, `SaidWords` taken out | run 52924884352 |
| "Do not take X" is never a line of a prescription (`DoctorSaidTest`, `WorkAiTest`) | run 52924793199, `Forbidden` taken out: the medicine is proposed | run 52924884352 |
| A lead reads nothing about a consult of their own side: doctor, patient, family manager, caregiver (`AidsForOfficeTest`) | run 52924793199, the question taken out: 200 instead of 403, four times | run 52924884352 |
| The sentences of a call open for the office only by an open case that this reader works on (`AidsForOfficeTest`) | run 52903499663: eight wrong cases got 200 instead of 422 | run 52924884352 |
| An incident opens nothing for whoever wrote it down, with any login, also not the recording of 16b (`WatchTest`) | run 52924793199, before the repair | run 52924884352 |
| The proposals in the workspace, taken one by one by the doctor (`WorkAiTest`, page tests) | run 52900732736: 25 of 30, the routes were not there | run 52924884352 |
| The nightly end of old words goes in parts that fit its queue (`QueuesTest`, `EndOldAiWordsTest`) | run 52924793199: 900 seconds on a queue that waits 90 | run 52924884352, but for the name of a field |
| Large trial on 37b7a6095: AI, DoctorPortal, Schema, Calls, Admin, Architecture, Core/Settings and the five files of the CI rule | | 7,942 passed, 4 failed; the four are repaired, see the last trial |
| Page tests (504 files), Larastan, Pint, lint, types on 37b7a6095 | | green |
| The new pages in a real browser (Chromium), everything open: the proposals in the workspace, on a phone each part, and the two pages of the medical lead; 360 and 1440, bn and en, day and night, text of 130 %, axe with contrast | first look: a heading on the wrong level | 36 of 36 |
| Last trial on 00b599614, with `wp/14b-rewards` merged (run 52931378411): AI, DoctorPortal, Schema, Calls, Prescriptions, Core, Accounts, Architecture and the rest of the CI rule; page tests (504 files), Larastan, Pint, lint, types | | 11,529 passed, 1 failed: `NotificationTablesTest`, not of this package, see below; pages and checks green |

## Not proven of 20b

- A real AI, real sound, a real doctor: none was tried. How well the sentences are heard and how good the drafts are, nobody knows yet; the practice AI answers from prepared scripts.
- The rules about the words of the doctor were tried on made up sentences in Bangla, Banglish and English. Ways to say "do not take it" that are not on the list are not caught; the doctor reads every line before taking it.
- A medicine written in Bangla letters does not match its brand in Latin letters: it is shown as not on our list.
- A patient who is heard in the microphone of the doctor counts as the doctor.
- Whether the page says enough when a complaint or a review opens it: the pages of 15 and 16 have no link to it yet.
- The page in a real browser was looked at in pictures and by axe, not walked by a person against the running server.
- `NotificationTablesTest` "is in the scheduled partition run" expects that the table for April 2027 is not there yet. It was red with the same line on two branches of WP-21 the same day. Which test makes that table first was not found. From 1 January 2027 the migration itself makes it, so the test is red everywhere until it asks for a later month.
- The admin tests (`tests/Feature/Admin`) were not run again after the last merge; they were green on 37b7a6095.
