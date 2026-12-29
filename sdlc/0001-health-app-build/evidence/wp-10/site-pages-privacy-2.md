CLEAR
24 Dec 2026, second read, sha256 of site-pages.d.ts: e22aa3a565f07fddaf63417b73e9efa961b15f18fca3a6795edb32e8d1d3972d

# Second privacy read of `site-pages.d.ts` (WP-10, decision 39)

24 Dec 2026, reviewer R4 (wrote neither the file nor the changes), by reading only; no test was run for this read. The first review (`site-pages-privacy.md`, 22 Dec) cleared sha256 469a637a, commit 0d5f1093. This read covers the difference since then, commits a212abfb and 56927086, and nothing else: three keys. Read with them: `SiteBlocks`, `content-blocks.tsx`, `BuildHomePage`, `SiteLinks::seeDoctorNow()`, `home.tsx`. Branch wp/12-r4-site at 050f12ef.

**Result: 0 BLOCKER, 0 HIGH, 0 MEDIUM, 0 LOW.**

| Type | Key > verdict |
|---|---|
| `SiteImageBlock` | `width`, `height` (new) > OK: whole pixels of a public picture, which anybody can measure on the picture itself. Null without a picture, so a picture taken back does not tell its shape. The page uses both, for the place the picture takes |
| `SiteHomePageProps` | `actions.seeDoctorNow` (was a text, now a text or null) > OK: null until the queue's route exists, the same for everybody; it says nothing about a visitor |

Every other line of the file is as the first review cleared it. The next change of the file goes through the same read.
