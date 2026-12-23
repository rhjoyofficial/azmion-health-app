# Education module (M16)

General health and lifestyle videos (spec/02 section 17, CR-11, FR-EDU-01 to 06): topics, videos, their two streams (renditions), viewer reports and view events. Not health records. WP-05 built the tables and plain models, WP-10 the public pages' reader, the play route and the covers; upload, transcode, review, publish and the patient list come with WP-23.

## What the database already refuses

- `health_videos` (plan-WP-05 decision 13 and R24):
    - a video born in any status but `draft`, and any move outside the machine: draft > processing > in_review | published | failed; in_review > published | rejected; published > unpublished; unpublished > in_review (or published, company videos only); rejected > draft; failed > processing. A company video never goes to `in_review`.
    - `published` unless both renditions (standard, low_data) are `ready`. A rendition change makes a no-op UPDATE of the video row, so a publish and a stream leaving `ready` never pass each other (two-connection test at READ COMMITTED and REPEATABLE READ).
    - the uploader as reviewer; leaving `in_review` without `reviewed_by` and a `reviewed_at` not before `submitted_at`; a new review round without a newer `submitted_at` (an old review never publishes a new upload).
    - a change of `publisher_type`, `doctor_id` or `uploaded_by`; a new `source_file_id` outside draft and failed; deleting a published video; TRUNCATE.
    - state fields: published needs `published_at`; unpublished needs `unpublished_at`, `unpublished_by` and a reason; rejected needs a review note; in_review needs `submitted_at`.
- `health_video_renditions`: one per kind per video; video and kind never change; while the video is published a rendition is never deleted, never leaves `ready` and keeps its file; ready needs a file, failed needs an error.
- `health_video_reports`: one open report per person per video; born open; open > dismissed | actioned with `handled_by` and `handled_at`, final after that; video, reporter, reason and note never change.
- `health_video_events`: APPEND-ONLY and PARTITIONED monthly on `occurred_at` (`config/core.php`), no foreign keys by design.

- `is_public` (plan-WP-10 decision 24, CR-19): false by default. `health_videos_public_check` refuses it on a video that is not published now and on a doctor's video without `reviewed_at`. So whoever takes a video off clears the flag in the same UPDATE.

## The public videos (WP-10)

- **`Actions\ReadPublicVideos` is the one rule** for what anybody may see: `videos.enabled`, `is_public`, a day of publishing that has come, a company video, a known length, both streams `ready` with a live `video/mp4` file in `health-videos`. The website, the play route, the covers and the sitemap all ask it. Do not write a second query for public videos.
- **A stream is ONE MP4 file, not an HLS playlist** (departure from spec/01, 02 and 05, decision 24a): H.264 High or Main, `yuv420p`, a key frame at least every 2 seconds, AAC-LC or no sound track, the index in front (faststart). The transcoder of WP-23 checks each of these with ffprobe before a stream becomes `ready`; `scripts/make-sample-videos.ps1` shows how. A file of another type is hidden, never broken. Keys: `ObjectPath::healthVideoRendition()`.
- **Playing:** the video page signs an address with `FileStore::playLink()` when a visitor presses play; `GET /media/videos/{file}` answers with `FileStore::play()`, at most 1 MB a request, and asks the rule again every time. Limit: `rate_limits.site_video`, per IP, counted only for signed addresses (`SignedPlayAddress`). A storage that does not answer in time is a 503 (`core.files.public_read`).
- **Covers:** `Actions\StoreVideoCover` draws the picture anew and stores small copies; `GET /media/video-covers/{video}/{width}` sends a copy while the video is public. Replacing a cover leaves the old files in storage: WP-23 removes them.
- The id of a video is its public address, so it is random and tells no time: never order videos by id to get the newest.
- For WP-23: `reviewed_at` may be left from an OLDER round (rejected, new source, published without approval), so check the review of this very source before setting `is_public` on a doctor's video. Captions need a file, a column and a CHECK before the first real video with speech is public; the player already takes them.

## For the feature work packages

- `videos.doctor_needs_approval` decides in the Action whether a doctor video goes processing > in_review or straight to published; the database allows both for doctor videos.
- The Action sets `submitted_at` to now on every submission and `reviewed_at` on every review; it checks `duration_seconds` against `videos.max_minutes` and the upload size against `videos.max_upload_mb` (settings the database cannot read).
- The renditions guard locks the video row for each rendition write: two transcode jobs finishing at once for one video wait for each other (at REPEATABLE READ one gets a serialization error and must retry).
- `play_count` is a cache rebuilt nightly from `health_video_events`; daily totals go to `daily_metrics`.
- Sample topics are keyed `sample_...` (no is_sample column, plan-WP-05 decision 27).
