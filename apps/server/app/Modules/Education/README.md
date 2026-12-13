# Education module (M16)

General health and lifestyle videos (spec/02 section 17, CR-11, FR-EDU-01 to 06): topics, videos, their two streams (renditions), viewer reports and view events. Not health records. WP-05 built the tables and plain models; upload, transcode, review, publish and the patient list come with WP-09 onward.

## What the database already refuses

- `health_videos` (plan-WP-05 decision 13 and R24):
    - a video born in any status but `draft`, and any move outside the machine: draft > processing > in_review | published | failed; in_review > published | rejected; published > unpublished; unpublished > in_review (or published, company videos only); rejected > draft; failed > processing. A company video never goes to `in_review`.
    - `published` unless both renditions (standard, low_data) are `ready`. A rendition change makes a no-op UPDATE of the video row, so a publish and a stream leaving `ready` never pass each other (two-connection test at READ COMMITTED and REPEATABLE READ).
    - the uploader as reviewer; leaving `in_review` without `reviewed_by` and a `reviewed_at` not before `submitted_at`; a new review round without a newer `submitted_at` (an old review never publishes a new upload).
    - a change of `publisher_type`, `doctor_id` or `uploaded_by`; a new `source_file_id` outside draft and failed; deleting a published video; TRUNCATE.
    - state fields: published needs `published_at`; unpublished needs `unpublished_at`, `unpublished_by` and a reason; rejected needs a review note; in_review needs `submitted_at`.
- `health_video_renditions`: one per kind per video; video and kind never change; while the video is published a rendition is never deleted, never leaves `ready` and keeps its playlist file; ready needs a file, failed needs an error.
- `health_video_reports`: one open report per person per video; born open; open > dismissed | actioned with `handled_by` and `handled_at`, final after that; video, reporter, reason and note never change.
- `health_video_events`: APPEND-ONLY and PARTITIONED monthly on `occurred_at` (`config/core.php`), no foreign keys by design.

## For the feature work packages

- `videos.doctor_needs_approval` decides in the Action whether a doctor video goes processing > in_review or straight to published; the database allows both for doctor videos.
- The Action sets `submitted_at` to now on every submission and `reviewed_at` on every review; it checks `duration_seconds` against `videos.max_minutes` and the upload size against `videos.max_upload_mb` (settings the database cannot read).
- The renditions guard locks the video row for each rendition write: two transcode jobs finishing at once for one video wait for each other (at REPEATABLE READ one gets a serialization error and must retry).
- `play_count` is a cache rebuilt nightly from `health_video_events`; daily totals go to `daily_metrics`.
- Sample topics are keyed `sample_...` (no is_sample column, plan-WP-05 decision 27).
