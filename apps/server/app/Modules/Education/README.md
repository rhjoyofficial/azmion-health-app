# Education module (M16)

General health and lifestyle videos (spec/02 section 17, CR-11, FR-EDU-01 to 06): topics, videos, their two streams (renditions), viewer reports and view events. Not health records. WP-05 built the tables and plain models, WP-10 the public pages' reader, the play route and the covers. WP-23a adds how a film is made: upload in pieces, the two versions, approval, library and topics. The patient list, reports and the public switch come with WP-23b.

## What the database already refuses

- `health_videos` (plan-WP-05 decision 13 and R24):
    - a video born in any status but `draft`, and any move outside the machine (migration 023000; `Support\VideoStates` holds the same table for PHP): draft > processing > ready (doctor) | published (company) | failed; ready > in_review | published | draft; in_review > published | rejected | ready; rejected > ready | draft; published > unpublished; unpublished > ready (doctor) | published (company) | draft; failed > processing | draft.
    - a state after `processing` without a film; a film that arrives anywhere but once in `processing`; a film left behind but on the way to `draft` ("another film"), which empties film, length, cover and subtitles.
    - `ready`, `in_review` and `published` unless both renditions (standard, low_data) are `ready`. A rendition change makes a no-op UPDATE of the video row, so a publish and a stream leaving `ready` never pass each other (two-connection test at READ COMMITTED and REPEATABLE READ).
    - a change of title, text, topic, language, cover, subtitles or speech of a doctor's video in `in_review` or `published`: it is taken off or back first, so patients see only what a person approved.
    - the uploader as reviewer; leaving `in_review` without `reviewed_by` and a `reviewed_at` not before `submitted_at`; `published` without a review for a video that staff took off or sent back last, whatever the setting says.
    - a change of `publisher_type`, `doctor_id` or `uploaded_by`; deleting a published video or one with a promise or a review; TRUNCATE.
    - state fields: failed needs `fail_code`; published needs `published_at`; unpublished needs `unpublished_at`, `unpublished_by` and a reason; rejected needs a review note; in_review needs `submitted_at`.
- `health_video_renditions`: one per kind per video; video and kind never change; while the video is published a rendition is never deleted, never leaves `ready` and keeps its file; ready needs a file, failed needs an error.
- `health_video_reports`: one open report per person per video; born open; open > dismissed | actioned with `handled_by` and `handled_at`, final after that; video, reporter, reason and note never change.
- `health_video_events`: APPEND-ONLY and PARTITIONED monthly on `occurred_at` (`config/core.php`), no foreign keys by design.

- `is_public` (plan-WP-10 decision 24, CR-19): false by default. `health_videos_public_check` refuses it on a video that is not published now, on a doctor's video that nobody reviewed or whose doctor said no (`public_allowed`), and on a video with speech and no subtitles. So whoever takes a video off clears the flag in the same UPDATE.

## How a film arrives and is made (WP-23a)

- `health_video_uploads` and `health_video_upload_pieces`: a film comes in pieces of 8 MB. One upload under way for each video; the same piece sent twice is one piece. A company upload carries the promises, because its film is published as soon as it is ready. When a video is deleted its uploads stay without it until the month in Dhaka is over, because they count for the monthly number.
- `health_video_runs`: one row for each making of the versions, up to three tries. A partial UNIQUE index allows ONE active run in the whole table, because there is one folder and one cutter. A restart goes on from this row.
- `health_video_statements` and `health_video_reviews`: who promised what for which film, and who answered. APPEND-ONLY; only the sample reset may empty them.
- The film is cut in the container `film-cutter`, which has no network and no secret (`infra/local/README.md`). PHP and the cutter talk through three folders (`core.films.folder`): `in`, `out`, `signs`. PHP trusts nothing that comes out of `out`.
- The original has no address anywhere: people get the two versions only.
- `Support\FilmRoom` keeps `videos.min_free_gb` free for everything else in the same store, and refuses films when nobody knows how much is free. At REPEATABLE READ two people who open an upload at the same moment may not see each other there; the app runs at READ COMMITTED, and the floor is a big reserve.
- Waiting for room stops the clock of an upload, for at most `videos.upload_hours` in one go (`Actions\Upload\UploadTime`, the one place that decides). Then it is over, so films that wait never keep the disk full.
- Pieces and "it is whole" are taken only from the person the upload belongs to. A colleague opens it anew with the own promises and goes on from what is there.
- "Cancel" is `Actions\Upload\StopUpload`: the upload ends, its pieces go with `EndOldUploadsJob`. The page tells it only after its call to open has come to an end, because a stop that overtakes the opening finds nothing. It says how many bytes the person was asked about; when more is there, nothing is thrown away and the answer (`more_has_arrived`) says how much. An upload without a piece is deleted, so it does not count for the month.

**Words of the promises.** `Support\VideoPromises::VERSION` and `WORDS_SHA256` belong to the six texts `videos_common.promise.*`. Changing one needs a new version and a new sum, and the old words are kept here:

- `2026-12-3` (25 Dec 2026): the words in the tree now. The Bangla text of the second promise says too that no name of a patient is spoken or shown; the English one is as before.
- `2026-12-2` (25 Dec 2026, never on a page): the second promise says that no patient is in the film (plan-WP-23 decision 33). The Bangla one: "ভিডিওতে কোনো রোগীকে দেখা বা শোনা যায় না, কোনো রোগীর নামও বলা হয়নি। আর যাঁদের দেখা বা শোনা যায়, তাঁরা সবাই রাজি হয়েছেন।"
- `2026-12-1` (24 Dec 2026, never on a page): the first and the third promise as now. The second one: "Everybody who can be seen or heard in it has agreed." / "ভিডিওতে যাদের দেখা বা শোনা যায়, তাঁরা সবাই রাজি হয়েছেন।"

**A person who may not be shown** (plan-WP-23 decision 31). Staff tick it when they send a video back or take it off (`Support\ShownPerson::mark()`), or say it later about a video that is off already, or that its doctor has back with a film that was sent before (`Actions\Staff\MarkShownPerson`, which keeps its reason in `person_shown_reason`). From then on `HealthVideo::isFilmGone()` is true and the policy lets nobody play the film; the database keeps the video in its state for good. `Jobs\RemoveShownFilmsJob` removes the files through `Support\FilmRemoval` after the commit and every hour, unless a legal hold stands on a person behind the uploader's phone number. The row, the promises, the reviews and the SHA-256 stay.

**A film that staff know** (`Support\KnownFilm`): while approval is switched off, a film that staff took off or sent back goes to a person again, also under another title.

A film with the mark "a person is shown" is closed: nobody publishes it again, under any title (decision 18). The database refuses it (`health_video_film_is_closed()`); `EndFilmRun::done()`, `AnswerReview`, `PublishAgain` and `SubmitVideo` ask `KnownFilm::isClosedNow()` first, to say why. **Whoever writes another way to `published` asks it too, inside the transaction.** A film that was only sent back or taken off is published for the company, with `known_film` and `known_film_video_id` in the audit row and a warning on the page of the video. After a mark the page lists the videos with the same film that can still be watched (`KnownFilm::stillLive()`); staff decide about each one. `KnownFilm::stopped()` speaks of OTHER videos only. What staff did with the same film in this very video stands in `takenOffHere()` (the promise keeps it when the video has forgotten it) and `roundsOfFilm()`.

**The doctor's answer about the public website** (`public_allowed`) has one writer, `Actions\Own\AllowWebsite`. No other form carries it: a value that has a switch of its own is never written back from a page that was loaded earlier. `is_public` is only ever taken away here, with a no, a taking off, or speech without subtitles.

**A name of a topic** stands once in each language, without looking at case and spaces (two unique indexes, 023000). `Support\TopicNames` says afterwards which name it was and compares as the indexes do: change both together.

**Who may change topics:** whoever holds both keys of `Support\VideoKeys::TOPICS`. The medical lead holds only the first one, for the safety text under the videos.

**What staff see of a doctor's video** (decision 32) is asked in `Policies\HealthVideoPolicy` and nowhere else: `view` (it is there), `readContent` (title, text, topic, language), `seeCover`, `watch`, `readHistory`. A list that filters by something inside a video uses the scope `openToStaff()`.

## The public videos (WP-10)

- **`Actions\ReadPublicVideos` is the one rule** for what anybody may see: `videos.enabled`, `is_public`, a day of publishing that has come, a company video, a known length, both streams `ready` with a live `video/mp4` file in `health-videos`. The website, the play route, the covers and the sitemap all ask it. Do not write a second query for public videos.
- **A stream is ONE MP4 file, not an HLS playlist** (departure from spec/01, 02 and 05, decision 24a): H.264 High or Main, `yuv420p`, a key frame at least every 2 seconds, AAC-LC or no sound track, the index in front (faststart). The transcoder of WP-23 checks each of these with ffprobe before a stream becomes `ready`; `scripts/make-sample-videos.ps1` shows how. A file of another type is hidden, never broken. Keys: `ObjectPath::healthVideoRendition()`.
- **Playing:** the video page signs an address with `FileStore::playLink()` when a visitor presses play; `GET /media/videos/{file}` answers with `FileStore::play()`, at most 1 MB a request, and asks the rule again every time. Limit: `rate_limits.site_video`, per IP, counted only for signed addresses (`SignedPlayAddress`). A storage that does not answer in time is a 503 (`core.files.public_read`).
- **Covers:** `Actions\StoreVideoCover` draws the picture anew and stores small copies; `GET /media/video-covers/{video}/{width}` sends a copy while the video is public. It gives the id back; the Action that called it writes `cover_file_id` and deletes the old files after the commit (`Support\VideoFiles`, `StoreVideoCover::fileIds()`).
- The id of a video is its public address, so it is random and tells no time: never order videos by id to get the newest.
- `reviewed_at` is emptied when a video goes on its way again (023000), so on a published doctor's video it always means this very film.

## Watching a video (WP-23b)

- **`Support\ShowableVideo` holds the one rule** for who sees what. `Actions\ReadPublicVideos` (anybody) adds `is_public`; `Actions\Watch\ReadVideos` (a signed-in person, on the website and in the app) adds nothing. Both ask at every page, every press of Play, every piece of a film, every cover and every subtitle file. So a film stops at its next piece when its doctor may not be booked any more.
- **Addresses:** `/app/videos` (web), `/api/v1/videos` (app, `openapi.yaml`), and their media doors. An address of a film is signed, lives for the length of the film and some minutes, and is asked for at every press.
- **Views never say who watched.** `Support\ViewCount` keeps one mark a day for a person and a video in the cache, under a keyed code (`Core\Crypto\WatchMac`), and writes a `health_video_events` row with an empty `user_id`. `Jobs\CountViewsJob` writes the days to `daily_metrics` (`video_plays`) and the sum to `play_count`, every night, and may run twice.
- **Reports:** `Actions\Reports\ReportVideo` (one open report of a person about a video) and `AnswerReports` (one answer for all open reports of a video). When the office agrees, `Support\KnownFilm::remember()` marks the film the reports were about, whatever its doctor did with the video meanwhile, so the same film always waits for a person. The version of the page holds the reports, the state and the film: an old page answers nothing.
- **The switch for the public website** (`Actions\Staff\SwitchWebsite`) asks for the yes of the doctor and for subtitles when somebody speaks; taking the subtitles away takes the video off the website.
- **The nights** (`Jobs\CleanVideoFilesJob`, one run a kind): the videos of a doctor who left come off; what was never sent and long not touched goes; the files of what is off go; the original goes `videos.source_keep_days` after the publication; answered reports go after `retention.video_reports.years`. A video with an open report keeps its files.

## For the feature work packages

- `videos.doctor_needs_approval` decides in the Action whether a doctor's video goes ready > in_review or straight to published. A video that staff took off or sent back last always waits for a person.
- The Action sets `submitted_at` to now on every submission and `reviewed_at` on every review; it checks `duration_seconds` against `videos.max_minutes` and the upload size against `videos.max_upload_mb` (settings the database cannot read).
- The renditions guard locks the video row for each rendition write: two transcode jobs finishing at once for one video wait for each other (at REPEATABLE READ one gets a serialization error and must retry).
- `play_count` is a cache; daily totals go to `daily_metrics` (WP-23b). Write `play_count`, `public_allowed` and `is_public` with the query builder and leave `updated_at` alone: they are not part of the version a page sends back.
- Sample topics are keyed `sample_...` (no is_sample column, plan-WP-05 decision 27).

## What goes after its time (plan-WP-25)

`Retention\OldVideoViews` takes the views of a video after `retention.video_events.days` and drops the empty months. They lead to nobody, so the run says how many went and `deletion_logs` gets no line for each.
