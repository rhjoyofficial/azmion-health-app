CLEAR
24 Dec 2026, sha256 of site-videos.d.ts: 35432580d33417c1fd1085511724691111663138204ad5d55a7c932317ab6898

# Privacy review of `site-videos.d.ts` (WP-10, decision 39)

24 Dec 2026, reviewer R4 (did not write the file, its pages or its reads), by reading only; no test was run for this review. Read: the type file, `VideoListController`, `VideoController`, `VideoListRequest`, `VideoCards`, `SeoJson::video`, `ReadPublicVideos`, `PublicVideoFileController`, `media.php`, `FileStore::keep()` and `playLink()`, `HealthVideo`, the pages and parts that print the props (`videos.tsx`, `video.tsx`, `video-card`, `video-filters`, `video-more`, `video-player`), `SiteVideosContractTest`, plan-WP-10 decisions 24, 24a, 24b, 39, T1, T4, T6. Branch wp/12-r4-site at 050f12ef. The file has not changed since its first commit, 881cafb5 (23 Dec).

**Result: 0 BLOCKER, 0 HIGH, 0 MEDIUM, 2 LOW.** No key publishes a visitor, a patient, a doctor or a member of staff. Nothing says that a private, taken off, planned or doctor's video exists: every read begins at the one rule `ReadPublicVideos::public()`, and private, taken off, unknown and other language are one 404. This answers for company videos, the only ones the rule lets through today. **A doctor's video goes through this review again (WP-23, see below).**

## LOW

- **L1. `SiteVideoPlay.expiresAt` is sent and no page reads it.** The player asks again when an address is refused. It tells nothing new: the same moment stands in both addresses as `expires`. Decision 39 says "no field a page does not show", so take it out at the next change of the file, or use it to ask in time. It does not hold the merge.
- **L2. `description` and `title` are free text of staff.** Up to a phone number or a patient's name, no type and no test can judge it; it is the publisher's act, audited. The same was accepted for the texts of the website (`site-pages-privacy.md`).

## The question left open by the first review (its P2)

May the id of a video or a file tell when somebody uploaded it? No. `HealthVideo::newUniqueId()` and `FileStore::keep()` (buckets public-media and health-videos) make random ids of version 4. The cover's address holds the id of the video, not of the file; the id of a stream stands only in the answer to a press.

## Weighed and accepted, no change

- **`filters.q`**: the only text of the visitor in any prop; it goes back to that visitor only, under `private, no-cache`.
- **`olderCursor`**: the public id of the last video SHOWN, never of the row read to see whether a page follows.
- **`topics`**: only active ones with a public video in this language; a topic that is switched off is null on the card, without its name.
- **`otherLanguageHref`, `empty`, `seo.alternates`**: say only whether a PUBLIC video exists in a language, which the list itself shows.
- **`play`**: an address can be passed on until it dies. It opens a public video only, and the rule is asked again for every piece, so a video that is taken off stops at once.
- **`publishedOn`** and the `uploadDate` of the structured data: one day, never the moment.
- **`bytes`, `seconds`**: facts of a public file.

## Verdict per key

| Type | Key > verdict |
|---|---|
| `SiteVideoPublisher` | `name` > OK, the brand · `bmdcNumber` > OK, always null today; WP-23 |
| `SiteVideoCard` | `title` > L2 · `href`, `seconds`, `publishedOn`, `publisher`, `topic`, `picture` > OK |
| `SiteVideosPageProps` | `site`, `seo`, `videos`, `topics`, `filters`, `listHref`, `olderCursor`, `laterPage`, `otherLanguageHref`, `blogHref`, `signedInHref` (null until its route exists), `healthNote`, `empty` > OK |
| `SiteVideoPlay` | `standard`, `lowData` > OK · `expiresAt` > L1 |
| `SiteVideoPageProps` | `title`, `description` > L2 · `site`, `seo`, `publisher`, `topic`, `publishedOn`, `seconds`, `healthNote`, `picture`, `bytes`, `more`, `listHref` > OK · `play` > OK, only in the answer to a press |

## Which test holds it

`SiteVideosContractTest`: the exact keys of both pages and of the answer to a press; days as days; no id but those of public videos, each where its address needs it; the marks of a private, a draft, a taken off and a planned video, of a switched off topic, of a review note and of a staff id on no page.

## What WP-23 owes before a doctor's video is public

1. `publisher.name` and `bmdcNumber` of a doctor vanish with a suspension, a lock or a credential that ran out, on the list, the page, the sitemap and the stream alike.
2. A stream made from an upload carries no metadata of the camera (place, device, moment). Today only the files of our own script exist, so nothing in this review proves it.
3. A new read of this file against the wider rule.
