# Verify: WP-15b Support, complaints, the contact page and the emergency page

- Reads `plan-WP-15.md`. The messages (15a) stand in `verify-WP-15a.md`; the reviews (15c) get a file of their own.
- Branch `wp/15b-support`, cut after 15a. PHP runs only in one-off containers on a copy of the branch, on test databases whose names begin with `dorodi_test_wp15b`.
- Every run is named with the commit it ran on. A run that was cut off by its time limit counts for nothing and is not listed as a result.

## Part 15b: the runs

What a part of the branch showed on the commit it stood on. The whole set of tests runs on GitHub with the pull request; its result stands there.

| Part | Result | Commit |
|---|---|---|
| Complaints and the rule of the own side, with the architecture rules of that day | 155 passed | c06e2a254 |
| Contact page, emergency page, races, the alarm at night, texts, menu, addresses | 294 passed | 577d452b3 |
| `tests/Feature/Web`, all of it | 1,424 passed | 577d452b3 |
| Support and the rights over one's data, settings read in the code | 51 passed | 577d452b3 |
| Office of one, one answer of the contact page, addresses of the website | 153 passed | bfd523db7 |
| Deletion and copy of an account, end of a deletion, answers for the app against the file of the API | 73 and 173 passed | fa396e3cd, 0261353cf |
| The door of the retention | 5 passed | fa396e3cd |
| `tests/Architecture` | 108 passed | 0261353cf |
| Contact page, its desk and its races after the last repair | 141 and 4 passed | 0261353cf |
| Sample data: the commands, and two of six parts of `SampleDataTest` | 7, 4 and 17 passed | c765ebfbc, 0261353cf |
| Unit tests: website, words, navigation, layouts, the desk | 1,357 passed | 577d452b3 |
| Unit tests: account pages, patient pages, words | 1,359 passed | bfd523db7 |
| Unit tests: chat, desk, complaints, contact, emergency | 127 passed | 34d2c45e7 |
| Browser: every page of this part, 390 px in Bangla and 1,440 px in English, light and night, 360 px with large text, 44 px for every target, no accessibility fault | 144 passed | 0cd792a51 |
| Browser: weight of the first pages, head of the app, phone widths, footer | 77 passed | 0cd792a51 |
| Build | no error | 0cd792a51 |
| Types, Larastan, lint, format, Pint | no error | 0261353cf |
| With `main` (b1ece9e42) in it: the tests of the files both sides changed, and the answers for the app | 71 passed | e865cd571 |
| With `main` in it: the browser test of every page of this part | 144 passed | e865cd571 |
| With `main` in it: types, Larastan, lint, format, Pint | no error | e865cd571 |

The other samples were too slow for this PC in one run and were cut off; they run on GitHub.

## Seen red first

Each group of tests was committed before its code and ran red against the tree without it: contact page and emergency page 26 failed, the app's answers 4, the copy of a person and the end of old messages 7, the office of one 6, the rule of the own side 17 of 18. The chat, the work list and the alarm at night were the exception: their code was saved in a commit marked "wip" at a stop, before its tests had run; tests and code were then repaired against each other, and the commits after it say what was wrong.

`RetentionDoorTest` was written after its class and was never red for a fault of the class.

## The threats of the plan and the tests that hold them

The plan names test files that were cut differently when they were written. This is where each one really stands.

| # | What must not happen | Test |
|---|---|---|
| T8 | Strangers make us pay for SMS through the contact page | `ContactPageTest`: "answers with a number and sends nothing to anybody outside" |
| T9 | Codes or links are read in the message log | `MessageLogTest` (15a) |
| T10 | Somebody reads other people's conversations, tasks or complaints | `ChatTest` "is closed to everybody else"; `OwnComplaintTest` "is a 404 for everybody whom it does not name"; `ComplaintReadersTest` "has no door for anybody else"; `ContactDeskTest` "is a 404 for whoever has the number of the writer"; `CallBackTest` and `TaskNumberTest` without the right |
| T11 | One of the office looks around | `ChatTest` (a line for each opening, masked number); `TaskNumberTest` (one number per press, a limit for chats and tasks together, a line each); `ComplaintReadersTest` "writes down each opening, and each look at the number"; `OwnSideTest` (their own side) |
| T12 | The doctor learns who complained | `DoctorQuestionTest` "shows the doctor the question, the date and nothing else"; `ComplaintReadersTest` "hides a case from its party a second after it was filed, also with another login on the same number". Not stopped: guessing on a quiet day |
| T13 | Somebody handles a complaint about themselves | `ComplaintStepsTest` "never makes somebody the one who handles what is about them"; `Wp15bSchemaTest` "lets nobody handle their own case, by login and by number", "lets no party ask" |
| T14 | A complaint disappears or is changed afterwards | `Wp15bSchemaTest` (what was filed never changes, a line for every step at the commit, rows leave only by the door of the retention, legal hold); `RetentionDoorTest`; `ContactDeskTest` "calls a complaint spam only by an admin, and every other admin hears of it" |
| T15 | A danger word at night waits for us | `NightAlarmTest` (phrases, both languages, red block in the same answer, five phones once each, one round in ten minutes, a second word after "seen", a night with a danger word every minute); `SeenByWhoReadItTest`; `DangerWordsCheckTest` (the health page is red when nobody would be woken) |
| T16 | An alarm number is a stranger's, or of somebody who has left | `AlarmPhonesTest` |
| T17 | Hostile text | Nothing in the pages writes text as HTML: `dangerouslySetInnerHTML` stands nowhere in `resources/js`. The list for the regulator holds numbers, topics and dates only (`ComplaintReadersTest`), so there is no cell with somebody's words. Links in our answers go only to our own pages (`ChatTest`, `ComplaintStepsTest`). **No test types a script into a chat and looks at the page** |
| T22 | The contact page is flooded | `ContactPageTest`: three a day of a number however it is typed, five an hour of an address, the hidden field, a sealed form that is not older than a day; `ContactRaceTest` for two at once |
| T24 | The emergency page is down when it is needed | `EmergencyPageTest` (kept an hour, usable for a week when our server is away, no cookie). Without a stored copy the plain error page still has 999 to press: `ErrorPageAloneTest`. **The page was not opened behind a real edge with the database switched off** |

Races, each on two connections, at READ COMMITTED and at REPEATABLE READ:

| # | Test |
|---|---|
| N8, N15 | `ComplaintRaceTest`: one of two takes a case; it ends or is reopened, never half of both; the doctor of a visit that is added in the same moment is refused |
| N9, N10, N14 | `SupportRaceTest`: one of two takes a task; two first messages make one conversation; two danger words ring one round. Also a danger word against "seen" and against closing |
| beyond the plan | `ContactRaceTest`: one form pressed twice is one message; two at once cannot both be the third of the day |

## Faults the checks found, all repaired

- A danger word that came after the page was opened counted as seen by an answer to the older one. "Seen" now names the word that was on the page.
- The whole number of an alarm phone stood in the settings and their history. It is sealed in a table of its own now, and everything else holds it masked.
- The two limits of the contact page answered differently, which told whether a number had written before. One answer for both now.
- A page of the admin panel carried the menu of the console, and the page of a patient loaded words of the desk.
- The contact page took a class of support that is not an action, and two actions asked themselves which doctors are erased; both are rules of the house.
- The texts about complaints had no area in the list of texts.
- Found by the whole set on GitHub: no young person could take over their own record any more. The messages of the contact page stood in the map of personal data as words of a person, and the move asks whether anything of the login is used elsewhere. Nobody has proved whose such a message is, so the map now names these five columns and the move passes over them, and over nothing else. The other red tests were lists that did not know the new routes, tables and pages.
- Three lists of WP-08 did not know the new tables and the new part of the copy.
- In the browser: tables in place of cards on a phone in the samples, two parts of a page with one name for a screen reader, and in Bangla a button "I take it" one letter away from "I have seen it".

## Where we depart from the plan

- One rule more, decision 21: nobody of the office reads or answers a conversation of themselves or of somebody near them, nor makes that call. Two exceptions, each with a line of its own in the audit log: an unseen danger word is open to anybody on duty, and the own side may make the call when everybody who works that day and may call is near that person.
- The five years of complaints and conversations are not run yet. The door that ends them stands and is tested; the nightly run that calls it is WP-25's, as the plan says. The end of contact messages after a year runs.

## Open

| What | Who closes it |
|---|---|
| A complaint about the only admin has no reader, and the health page is red then | The owner: a second admin before we open |
| The list of danger phrases is a sample | The medical lead signs it |
| The new Bangla was not read by a native reader | A person |
| No walk through the pages by somebody who built nothing here | The lead |
| Joined by others: share of the doctor (13c), recording (16), critical alert (18b), incident (24), alarm phones in the staff section and the five years (25) | Those packages |

## Not run

- The whole set of tests on this PC: GitHub runs it with the pull request.
- No real SMS, no real mail.
