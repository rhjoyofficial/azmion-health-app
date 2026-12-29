# W10-C: seo (group C), branch wp/10-c-seo
Red 3dcb0bd3 > tests for the doctor pages 44f13cf9 > code 4df3d44f. wp/10-join 8777ea71 is in.

## Runs (outputs in wp08-scratch/out/W10-C)
| Run | Result | File |
|---|---|---|
| red, four files | 38 failed, 222 passed. 30 for the right reason (stub 404, stub robots, no structured data, no picture, no max-age). 8 were my mistake: the 404 of a picture has no head of a website page; corrected BEFORE the red commit | red1.txt |
| SiteSeoTest with the code | 136 passed (void by NO-RUNS rule 2, asked again) | red2.txt |
| website tests, Architecture (23 Dec 19:11) | 1215 passed, 1 failed (settings list, closed by the lead patch, which is in wp/10-public-website) | green-web.txt |
| Pint, Larastan | no finding | stan.txt |
| 16 planted faults | all 16 caught | mutants-1.txt, mutants-2.txt |

SiteInputTest was green at once in the red run: group A had built the behaviour. Two of the planted faults are for it.

## For the lead: out/W10-C-lead.patch
- SettingsReadInCodeTest: site.feeds_max_age_seconds is read now, 179 to 178. Red until applied.
- Three descriptions (FAQ, blog, legal), bn and en, with their controller lines. Today these pages repeat their title as description. Joy or a Bangla reader should read the words. The patch has not been run.
- Web README, one line. design/assets/CREDITS.md: where og-default.png comes from.

## Choices
- og-default.png is drawn from design/brand/svg/dorodi-mark-white.svg, not from the full-colour mark the plan names: two of its four leaves are the brand colour itself and vanish on it.
- The home page says Organization and WebSite as a list of two objects (no @graph: a key the plan does not name).
- The closed sitemap 404 and the closed robots file carry the max-age too: a switch is seen after that many seconds at most.
- Doctor heads of group B: read, nothing changed. Structured data there is null by test.
- Videos: BuildSitemap::addresses() is the place for one more `yield`. VideoController (group V) has its own encoder with the same flags; it could call SeoJson::encode().

## Attack first
Four cells x every kind of answer in SiteSeoTest; a new public route without SiteRobotsHeader; the hosts in SitemapTest.

## Known limits, not proven
- Files the web server hands out itself (/brand/og-default.png, the bundled mark, /build) never pass PHP, so they carry no X-Robots-Tag while the website is closed. Only robots.txt keeps them out.
- No measurement of a sitemap with thousands of addresses; no real crawler or preview tool has read a page.
