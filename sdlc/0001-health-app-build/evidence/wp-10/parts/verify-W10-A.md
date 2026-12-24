# W10-A: the website pages from the CMS (group A, cms), branch wp/10-a-content

Red 5e705666 (all but the sample), 9dbea847 (sample), 651e41f7 (light original in low data, lead's rule of 23 Dec), 3b2274b6
(copies of the sample photo) > code 9661c1f7, merge of wp/10-join 355b31dc, f8ec2738 (copies of the sample photo).

## Runs (outputs in wp08-scratch/out)
| Run | Result | File |
|---|---|---|
| red, 12 files | 167 failed, 84 passed; placeholders, missing props, 405/400/200 where 404 belongs | W10-A-red1.txt |
| red, sample | the seven tests of WebsiteSampleTest, 3 of SampleDataTest, 1 of SampleCommandsTest (+ 44 of SiteNotFoundTest) | W10-A-red2.txt |
| red, light original | 1 failed (null where the original belongs) | W10-A-red3.txt |
| red, copies of the photo | 2 failed (one is my wrong test, see below) | W10-A-red4.txt |
| merge 355b31dc: tests/Feature/Web without my eight files | 540 passed | W10-A-last-web2.txt |
| merge 355b31dc: neighbours (menu, picture copies, schedule, legal draft, public API, journey, routes, words, sample) | 188 passed, 3 failed: SettingsReadInCodeTest (until the lead's patch), 2 photo tests (my wrong tests) | W10-A-last-near.txt |
| merge 355b31dc: tests/Architecture | 61 passed | W10-A-last-arch.txt |
| merge 5f74aec5 (page head) + f8ec2738: my eight files and SiteFrameTest | 248 passed | W10-A-last2-web.txt |
| the same: Larastan, Pint, sample, settings list, Architecture, with both patches applied | 118 passed, no Larastan or Pint finding | W10-A-last2-sample.txt |

Cut or not counted: W10-A-last-web.txt (exit 124, the whole folder in one batch while Docker was paused).
Found by the last runs: SiteBlocks kept the sizes of originals in the object, and the router keeps the controller, so they
lived on into the next request. Now the lookup is in copies()/copiesOf() and nothing is kept.

## Existing tests changed in the red commits, each because the plan says so
- CmsPublicApiTest: T1 (cursor), T3 + T8 (`changed_at` gone, `live_at` a day). Wp09JourneyServerTest:89: T8.
- SampleCommandsTest, SampleDataTest: decision 25 (seed version wp10-1, eight parts, two tables, the pinned WP-09 list looks
  at its own entries, stored photo removed after each test).
- SiteCmsPagesTest (mine): the case "no copy in low data" split into light and heavy, by the lead's rule.

## My wrong tests, not edited: out/W10-A-own-test.patch (WebsiteSampleTest, two tests)
- New helper websiteSamplePictures() + its import: only the pictures of the website; the sample stores 20 other files.
- "takes its photo and the copies of it away": the helper imageCopy gives nothing back, and the photo has its own copy now;
  the expectation compares object keys, in any order.
- "stores the small copies of its photo once": the three counts look at the pictures only.
Without the patch exactly these two fail.

## Query ceilings (decision 35), measured by the tests
Home 9 with pictures in all sections; FAQ and legal 4; blog 5, with a topic 6. Services, a CMS page, a legal page 4 and a
post 5 WITHOUT a picture; one more WITH pictures (the one lookup of all copies). The plan's four numbers forget that lookup.
In low data a page with a picture that has no copy makes one more read (sizes of all such originals together).

## Not proven
A browser on these pages (no JS here). A picture over the real /media route from these pages. The words of the sample in
Bangla by a reader of Bangla. The ceilings count the CMS, files and consent reads; settings and brand come from their caches.
