# Verify: WP-15c Reviews

- Reads `plan-WP-15.md`, decisions 35 to 39. Messages stand in `verify-WP-15a.md`, support and complaints in `verify-WP-15b.md`.
- Branch `wp/15c-reviews`, cut from 87da6af08, because it needs the code of 15b.
- Every run is named with the commit it ran on. A run that was cut off counts for nothing and is not listed.

## The runs

| Part | Where | Result | Commit |
|---|---|---|---|
| Support, Settings, Sample, Schema, Admin, Booking, Web, addresses, Architecture | GitHub, run 52820914073 | 9,644 passed, 1 skipped, **10 failed** | 0e71223fc |
| Unit tests: pages, kit, website | GitHub, the same run | 6,707 passed, **1 failed** | 0e71223fc |
| Pint, Larastan | GitHub, the same run | no error | 0e71223fc |
| Browser: every page of support and reviews, 390 px in Bangla and 1,440 px in English, light and night | this PC | 162 passed | 0e71223fc |
| Unit test of the reviews desk after its word was repaired | this PC | 15 passed | 7882857f1 |
| All tests of the reviews | this PC | 100 passed | content of 24ddf2b4f |
| Races of the reviews | this PC | 10 passed | content of 24ddf2b4f |
| Words of the website, page of a doctor | this PC | 69 passed | content of 24ddf2b4f |
| Types, Pint | this PC | no error | content of 24ddf2b4f |

"Content of" means: run just before the commit, with the same files. The eleven that failed on GitHub are repaired and green in the lines below them. **The large run was not repeated on the repaired commit yet.**

## Seen red first

- The rule that only the author takes a review back: 1 failed, 12 passed on e1853d470, with 303 where 404 was expected (run 52820908759); green after 0e71223fc.
- **The other tests were not proven red against a tree without the code.** Tests and code were saved in two commits marked "wip" at a stop, the tests first, before either had run.

## The threats of the plan and the tests that hold them

| # | What must not happen | Test |
|---|---|---|
| T18 | A review for a consult that never was; a second one; one by the doctor | `ReviewGuardTest` (the database itself refuses); `OwnReviewTest` "says why a consult cannot be reviewed", "never takes one of the doctor, also not from a patient login on the same number", "is not there for anybody but the own login and a manager of the family". Not stopped: a friend who really books and pays |
| T19 | A doctor works out who gave which stars; staff polish the picture | `RatingStepTest` "teaches a doctor who reads it every day for 60 days only sums of three or more", "waits until three have come", "shows nothing below five"; `ReviewModerationTest` "publishes the words that were kept, never words from a form", "knows no reason like few stars", "says in the numbers of the admins what waits and who refused what", "hides one from its author and from its doctor". Not stopped: three equal ones, all with one star or all with five, can be read from the sum |
| T20 | A patient publishes their own illness | `ReviewModerationTest` "shows what waits, the oldest first, with what to look at twice", "keeps the stars when the words are at fault, and says why"; `OwnReviewTest` "takes stars and words once, seals the words and shows them to nobody" |

Race N7, on two connections, at READ COMMITTED and at REPEATABLE READ, in `ReviewRaceTest`: publishing against taking back, both orders, and taken back wins; the monthly count against taking back, both orders, and none is counted twice. Beyond the plan: two reviews of one consult at once are one.

**The monthly count against publishing, which the plan names too, has no race test.** By reading the code: the count passes over a review that is not published yet, and takes it with the next step.

## Faults the checks found, all repaired

- A second manager of a child could take back a review they had not written. Only its author can now; for everybody else it is a 404.
- Names of doctors were read past the one place that knows who is erased. They come from `LoginNames` now.
- The monthly count was allowed to run as long as the queue waits before it hands a job to a second worker. It ends before that now.
- The title of the review texts was missing in the list of texts.
- In the pictures: "1 stars" on the reviews desk. In the Bangla line of the rating, a Bangla digit for readers who chose the other digits.
- In the tests: slots of one doctor that overlapped, a state of an account that does not exist, and a 60 day test that did not check the "three or more" of its own title.

## Open

| What | Who closes it |
|---|---|
| Ratings are switched off (`reviews.ratings_enabled`) until somebody decides to show them | The owner |
| A review about a doctor that only this doctor could approve waits; the admins hear of it after seven days | A second person with the right |
| The new Bangla was not read by a native reader | A person |
| No walk through the pages by somebody who built nothing here | The lead |

## Not run

- The whole set of tests; GitHub runs it with the pull request.
- No picture was taken of the page with the doctors' notes (`admin/reviews/notes`).
- No real SMS, no real mail.
