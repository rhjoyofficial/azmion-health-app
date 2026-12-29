# W10-D verify text (branch wp/10-d-images): small copies of website pictures, plan-WP-10 decision 31

## Rule of the route (lead, 23 Dec)
GET /media/{file}/{width} answers exactly when GET /media/{file} does (LiveCmsImage::find on the original), and only for a width with a live copy row. Test: "answers for a copy exactly when it answers for the original", nine cases, each with a copy really stored under the id.

## Pair
code 24221cbe, test files unchanged between the two.
red 79894e12: 53 of 53 failed, each for a missing method, command, copy or the 404 stub (out/W10-D-red.txt).

## Test correction (not committed by the builder)
out/W10-D-race-test.patch, one hunk of code and its import. CmsImageVariantRaceTest "makes each copy once" read the two objects through the public route; the race has only two setting rows, so the limiter had no rate_limits.media and answered 429 (out/W10-D-green.txt, 2 of 82). The corrected test reads the same two objects through FileStore: same claim (the object is still there), no limiter.

## Mutants (out/W10-D-mut.txt)
M0 corrected race test, no mutant: 6 passed.
M1 the row of the original locked but not written: 2 of 6 red, both at REPEATABLE READ (a deleted picture keeps two live copies; the second run hits the unique key).
M2 no lock: 6 of 6 red.
M3 the copy route does not ask about the original: 8 of 9 parity cases red (all but the live picture).

## Neighbours (out/W10-D-near.txt)
Larastan level 7 on ObjectPath and Modules/Admin: no errors. Pint: pass.
tests/Architecture, RouteCoverage, PublicFile, LiveCmsImage, SiteRateLimit, SiteGroup, ObjectPath, SettingsReadInCode: 241 passed, 5 failed.
- SettingsReadInCodeTest (1): expected, the two keys are read now; lines in out/W10-D-lead.patch.
- SiteRateLimitTest "shows a page over the limit" (4): not from this branch. The test lists the props of the error page without `seo` and `site`, which SiteProps::error() of 1S-b (ground 47c0c935) sends. No file of this group takes part.
Main run (out/W10-D-green.txt): 80 of 82, with CmsImageTest and ReadLiveCmsMenuTest unchanged and green; the 2 red are the test correction above.

## Not tested
A picture of 4096 px uploaded through the route (memory and time of the two extra encodes); CI's PHP; the command on more than 200 pictures; the served run.
