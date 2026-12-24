# Plan: WP-23 Health videos (topics, upload by doctors, two versions of each film, approval, reports, player)

- Change id: 0001-health-app-build, WP-23 (reads build-readiness.md section 5; requirements.md FR-EDU-01 to 06 and CR-11, CR-19, CR-31; spec/01 to 06, 08, 09; plan-WP-10.md, the lines WP-23 must carry; plan-WP-11.md; plan-WP-18.md; `app/Modules/Education/README.md`; the repo CLAUDE.md)
- Status: WRITTEN 24 Dec 2026, not reviewed yet. Next: a fresh reviewer, then Joy's answers and "accept plan".
- Code read: branch `wp/12-r4-join` at e73b3c96. Paths below are under `apps/server` unless they begin with another folder. Line numbers are of that commit.
- Branch for the build: `wp/23-videos`, cut from `main` after WP-10 and WP-11 are merged (both are named as needed: WP-11 in build-readiness.md line 113, WP-10 because the player, the play route and the public list are its work).
- Size: build-readiness says M. Measured here it is **L**: 6 migrations, 6 new tables, 1 new small container, 3 surfaces.
- **Two pull requests.** **23a, making a video:** topics, upload, the two versions, the doctor's pages, the company's upload, the approval. **23b, watching a video:** the pages for signed-in patients, doctors' videos on the public website, captions, reports, numbers, clean-up, data rights. 23a shows no new video to any patient, so it can be merged alone.

## What you get at the end (plain words)

**For a doctor.** "My videos" in the doctor console. The doctor picks a film from the phone or computer, gives it a title, a topic, a language and a short text. The film goes up in small pieces. If the internet breaks, it goes on from where it stopped. The page then says "we are preparing your video". Our server makes two versions: a clear one and a small one for people with little data. The doctor watches the result, ticks three promises (it is my own work; everybody in it agreed; it is general information) and presses "Send for approval".

**For the medical lead and the admin.** A list "Waiting for approval", oldest first. They watch the video, see the doctor's name, BMDC number and whether the registration is in date, go through a short checklist, and press "Approve" or "Send back" with a reason. Nobody can approve a video of their own. The doctor gets a message.

**For the company.** An admin, the medical lead or a content editor uploads a company video in the same way. It needs no approval.

**For a patient.** "Health videos" after signing in: pictures with the length, the title, the topic and who made it, a search and a topic filter, laid out like the public page you already saw. The same player, with the choice "less data" or "clear". Under every video stand the publisher and the line "General information, not personal medical advice". A button "Report this video". A button "Book this doctor" once booking exists.

**On the public website.** A content editor can switch single videos to "everybody may watch", as you decided (CR-19, CR-31). Doctors' videos can be public too, and only while that doctor may be booked.

**What happens by itself.**
- A doctor is suspended, hidden or leaves, or the registration runs out: all videos of that doctor disappear at once, for everybody. They come back when it is put right, but not after the doctor has left.
- The place, the phone model and the time stored inside a phone film are removed. Nobody can ever download the original.
- A report reaches the staff at once. A report never takes a video off by itself, so nobody can silence a doctor with it.
- Views are counted for the doctor and the staff. Patients see no view numbers, no likes and no comments, as you decided.

**What you do not get here:** live streaming, videos in the phone apps (they come with the apps), subtitles written by a computer, a list of "videos you watched".

**One number needs your eye.** Today a film may have 500 MB and 15 minutes. These two do not fit together: a film of 15 minutes from an ordinary Android phone has about 1,900 MB. See question 1.

## Requirements and layers

| Requirement (requirements.md) | What of it is built here |
|---|---|
| FR-EDU-01 (line 255) | the patient area on the web: topics, language, search, low-data version |
| FR-EDU-02 (line 256) | upload, details, sending, change, withdrawal by the doctor, in the console |
| FR-EDU-03 (line 257) | company upload; approval of doctors' videos |
| FR-EDU-04 (line 258) | publisher line with BMDC number, and the note, on every signed-in page and for doctors' videos in public |
| FR-EDU-05 (line 259) | taking a video off; reports |
| FR-EDU-06 (line 260) | our own storage, size and length limits from settings, two versions, streaming only |
| CR-19, CR-31 (requirements.md) | the switch "public", and doctors' videos in the public list WP-10 built |
| FR-WEB-06, FR-WEB-07 | low data, and plain words with few steps, on the new pages |

Screens: DC-33, DC-34, WB-30, WB-31, AD-67 to AD-71 (spec/06 lines 344, 345, 302, 303, 461 to 465). Flows: FL-55, FL-56 (spec/04). The Actions are written so that the phone apps call the same ones.

### Not in WP-23, each with its owner

| What | Owner |
|---|---|
| The phone screens PA-105 to 108 with "continue watching" (kept on the phone, never on our server), and DA-58, DA-59 | WP-31 (patient app), WP-35 (doctor app). The API they need is listed under Routes |
| The booking page behind "Book this doctor" | WP-12; until then the button leads to the doctor's public page |
| Push messages and the notice centre | WP-15, WP-27 and after; here a notice stands inside the app |
| A contact form for somebody who is no patient and sees themselves in a video | WP-15 (support); its page must offer this reason |
| The site policy (`media-src 'self'`), the web server in front with its size limit and buffering, watching the outgoing traffic, removing old month tables | WP-25 and the deploy work |
| Playing on a real Android phone and a real iPhone | WP-26, and the merge condition of WP-10 for the player |
| Subtitles written by a computer, live streaming, playlists, several sound tracks | nobody; not asked for |

## What stands today (read in the code, 24 Dec 2026)

| Piece | Where | What it means for this plan |
|---|---|---|
| The five video tables | `database/migrations/2026_12_14_001800_create_web_and_video_tables.php` lines 79 to 231 | topics, videos, versions ("renditions"), reports, watch events |
| The order of states, held by the database | same file, `health_videos_guard`, lines 241 to 310 | a video is born `draft`; from `processing` it goes straight to `in_review`. There is no state "ready, not sent yet", so FL-55 step 4 (look at it, then send it) is not possible today |
| `source_file_id uuid NOT NULL` | same file line 102 | a video cannot exist before its film has arrived whole |
| A published video keeps its files | `health_video_renditions_guard`, lines 327 to 363 | "the old version stays live while a new one is checked" (FL-55 step 7) cannot be done by changing the row |
| The switch `is_public` and its rule | `2026_12_22_010010_add_health_videos_is_public.php` lines 21 to 27 | public only when published, and a doctor's video only when reviewed |
| The one rule of who sees a public video | `app/Modules/Education/Actions/ReadPublicVideos.php` lines 197 to 225; line 203 lets only company videos through; line 268 prints the company as publisher | this one place is widened, no second query is written |
| Playing in pieces | `app/Core/Files/FileStore.php` `playLink()` line 381, `play()` line 429, 1 MB a piece line 63 | the rule is asked again for every piece, so a video that is taken off stops within seconds |
| Storing a file the server made | `FileStore::storeGenerated()` line 179; a random id for videos and public pictures, lines 560 to 562 | used for the pieces, the film and the versions |
| Storing an upload | `FileStore::store()` line 96: picture, PDF and sound types only; `ContentType::sniff()` takes a phone film for `audio/mp4` (`app/Core/Files/ContentType.php` line 79) | not usable for films; films get a check of their own |
| Request size | `infra/local/php/php.ini` lines 3 and 4: 64 MB | a film must come in pieces |
| Covers | `Actions/StoreVideoCover.php`; the old files stay when a cover is replaced (its class comment) | this work removes them |
| The player | `resources/js/kit/media/video-player.tsx`; it already takes `captions` | used unchanged on the new pages |
| The queues | `app/Core/Queues/QueueName.php` lines 17 to 21: `default`, `maintenance`, `reports`; `config/horizon.php` lines 200 to 243 | there is no queue for films; the worker of `reports` with its own connection (`config/queue.php` lines 78 to 85) is the pattern |
| The server image | `infra/local/php/Dockerfile` lines 3 to 12 | no ffmpeg in it. "Versions are pinned; change them only through a CR" (line 2) |
| Who may do what | `database/data/permission-matrix.php` lines 813 to 816 and 1057 to 1105 | the nine keys exist and are seeded; none is new |
| The seven settings `videos.*` | `database/data/settings-catalogue.php` lines 1925 to 1981 | exist; new ones are added beside them |
| "This doctor may be seen now" | `app/Modules/Doctors/Support/ListedDoctors.php` `rule()`: bookable, the registration still in date today, and (repair on `wp/11-r3-proof`, read at fcf10bc3) the login of the doctor active | the one rule for doctors' videos; no second one is written |
| What makes a doctor bookable | `app/Modules/Doctors/Actions/Review/RecomputeBookability.php` line 52: approved, not hidden, not erased, and what follows there | suspended, hidden and left doctors fall out by themselves |
| "Nobody decides about themselves" | `app/Modules/Doctors/Support/NotSelfRule.php` lines 29 to 43: same login, same phone number, same BMDC number | stronger than the database rule "reviewer is not the uploader"; used here |
| Notices | `app/Core/Notify/Notifier.php` line 47; `app/Modules/Doctors/Support/ReviewerNotices.php` lines 28 to 40 (one notice to each person who may decide) | the pattern for "a video waits" |
| The map of personal data | `database/data/person-data-map.php` lines 146, 147, 168, 169: two rows wait for WP-23 (`implemented` false) | closed in 23b |
| The link "Sign in to see all health videos" | `app/Modules/Web/Support/SiteLinks.php` line 31 (`app.videos.index`); pending in `tests/Feature/Web/SiteLinksTest.php` line 22 | appears when the route exists |
| Sample videos | `database/sample/VideoSample.php`: 14 public in Bangla, 3 public in English, 2 that must not show; no person, no sound (its class comment) | a sample doctor's video is added |
| Privacy read of the public pages | `H:/WORK/AZMION/wp10-scratch/site-videos-privacy.md`: clear for company videos only | a doctor's video needs a new read (Order of work, step 23b-3) |
| No virus scanner | none in `infra/local/compose.yaml` | see decision 9: no original is ever given to a person, so none is needed for films |

## Database first

Migration names are `2026_12_2x_0230xx`, dated after the newest file on `main` on the day of the build (today the newest is `2026_12_24_010020`). Every migration has a way back that is run with data in the tables.

### What exists and stays

`health_video_topics`, `health_video_renditions`, `health_video_events` keep their columns. All indexes of `001800` stay (lines 140 to 154, 178, 203 to 210, 226) and so does `health_videos_public_index`.

### What is added

**023000, the states (23a).** `health_videos_guard()` is written new; the table keeps its rows.
- NEW state `ready`: both versions exist and the doctor has not sent the video yet. The CHECK list `health_videos_status_check` gets the word.
- `source_file_id` may be empty while the status is `draft`, `processing` or `failed` (CHECK `health_videos_source_check`). In `processing` it may change once, from empty to the film; never otherwise.
- NEW columns on `health_videos`:

| Column | Why |
|---|---|
| `fail_code text NULL`, CHECK in a fixed list, and set exactly when the status is `failed` | the doctor reads a reason in plain words, not an error of a machine |
| `has_speech boolean NOT NULL DEFAULT true` | WP-10's line (e). The migration first sets it to false on the sample videos, which have no sound |
| `caption_file_id uuid NULL` with foreign key and index | the subtitles |
| `public_allowed boolean NOT NULL DEFAULT false` | the doctor's yes or no to the public website (question 4) |
| `source_removed_at`, `files_removed_at timestamptz(6) NULL` | when the original, and when everything, was deleted. CHECK: `files_removed_at` only in `rejected` and `unpublished`; once it is set the video can never leave that state |

- CHECKs on the switch: `NOT is_public OR NOT has_speech OR caption_file_id IS NOT NULL`, and `NOT is_public OR publisher_type = 'company' OR public_allowed`.
- **A review counts for one film only.** Entering `draft`, `processing` or `ready` is refused while `reviewed_at` or `reviewed_by` still holds a value. So a published doctor's video with `reviewed_at` was reviewed with exactly this film, and the old warning in the module's README ("`reviewed_at` may be left from an older round") is closed by the database, not by care.
- `RowVersion::guard('health_videos')` and the same for topics, so that a save from an old page is refused (`app/Core/Database/RowVersion.php`). `play_count` is left out of the version: a nightly count must not refuse a doctor's save.

**023010, the upload (23a).**
- `health_video_uploads`: `video_id` (foreign key, cascade), `user_id`, `size_bytes`, `piece_bytes`, `pieces`, `status` (`open`, `complete`, `used`, `ended`), `expires_at`. One open upload per video (partial UNIQUE). CHECK `pieces = ceil(size_bytes / piece_bytes)`.
- `health_video_upload_pieces`: `upload_id` (cascade), `number`, `file_id` (UNIQUE, foreign key), `size_bytes`, `sha256 bytea`. Primary key (`upload_id`, `number`), so the same piece sent twice is one piece.
- `health_video_runs`: one row per try to make the two versions: `video_id`, `status` (`waiting`, `fetching`, `cutting`, `checking`, `done`, `failed`), `tries`, `started_at`, `ended_at`, `fail_code`, `seconds`. One unfinished run per video (partial UNIQUE). A restart of the server continues from this row (decision 7).

**023020, the approval (23a).**
- `health_video_statements` (never changed, never deleted): `video_id`, `user_id`, `source_file_id`, `wording_version`, `accepted_at`. What the doctor promised, for which film. UNIQUE (`video_id`, `source_file_id`, `wording_version`).
- `health_video_reviews` (never changed, never deleted): `video_id`, `change_id` or empty, `source_file_id`, `reviewer_id`, `decision` (`approved`, `sent_back`), `checks jsonb`, `note`, `decided_at`. Today the row of the video keeps only the last answer; here every round stays. CHECK: a note is needed to send back; all checks true to approve.
- `health_video_changes`: a change of the text or the cover of a published doctor's video that waits: `video_id`, `title`, `description`, `topic_id`, `cover_file_id`, `status` (`open`, `approved`, `sent_back`, `taken_back`), `submitted_by`, `submitted_at`, `decided_by`, `decided_at`, `note`. One open change per video (partial UNIQUE). CHECK `decided_by <> submitted_by`.

**023100, reports (23b).** The CHECK of `health_video_reports.reason` gets three words more: `person_shown` (somebody is shown who did not agree), `copyright`, `advertising`. NEW index `(video_id, reporter_user_id, created_at DESC)`, which also serves the foreign key; the old `health_video_reports_video_id_index` goes.

**023110, numbers (23b).** `health_video_events` gets `viewer_key bytea NULL` (decision 21) and a CHECK `user_id IS NULL OR viewer_key IS NULL`.

**023120, daily numbers (23b).** NEW partial index on `daily_metrics (dimension) WHERE metric = 'video_plays'` (the table: `2026_12_14_001400_create_admin_tables.php` lines 218 to 226).

The new settings (decision 25) are rows of the catalogue and need no migration.

### The real queries and the index that serves each (each gets an `IndexUseTest` case)

| Query | Index |
|---|---|
| Patient list: published, one language, all topics, newest first, a page | NEW `health_videos_list_index (language, published_at DESC, id DESC) WHERE status = 'published'` (023000). The old one begins with status and topic, so without a topic it would have to sort |
| The same with one topic | `health_videos_status_topic_language_published_index` (line 141) |
| Search in titles | `health_videos_title_trgm_index` (line 148), in the normal form of `ReadPublicVideos` line 71. That line wraps the column in `normalize(...)`, which a plain index on `title` cannot serve: NEW index on the expression `normalize(title, NFC)`, and the old one goes |
| Public list, with doctors now | `health_videos_public_index`, and the primary key of `doctors` for each doctor of the page |
| My videos | `health_videos_doctor_created_index` (line 144) |
| Waiting for approval, oldest first | `health_videos_review_queue_index` (line 146); changes: NEW partial index on (`submitted_at`) WHERE `status = 'open'` |
| Library of the staff: filter by status, publisher, topic, language, newest first | NEW `health_videos_library_index (created_at DESC, id DESC)`; the filters read along it, and the table holds thousands of rows, not millions |
| Reports, most serious first, one line per video | `health_video_reports_status_created_index` (line 206), only open ones are read |
| May this person report this video again | the new report index |
| Old uploads, drafts, taken off videos (night job) | NEW partial indexes on `health_video_uploads (expires_at) WHERE status = 'open'` and `health_videos (updated_at) WHERE status NOT IN ('published','in_review')` |
| Views of one day (night job) | `health_video_events_occurred_at_brin` (line 226) |
| "Is this doctor's video allowed now", asked for every piece that is played | rendition by `file_id` (line 178), video and doctor by primary key |

### Growth: what breaks at 10 times and at 100 times

Start: 300 videos, 1,000 views a day. A video of 5 minutes has at most about 94 MB in the clear version and 11 MB in the small one (2,500 and 300 kbps, `LowDataBelowStandard.php` line 22 and the setting).

| | Start | 10 times | 100 times |
|---|---|---|---|
| Videos | 300 | 3,000 | 30,000 |
| Files of the two versions | about 32 GB | about 320 GB | about 3.2 TB |
| Data sent for 1,000 / 10,000 / 100,000 views a day, half small, all watched to the end | about 53 GB a day | about 530 GB a day | about 5.3 TB a day |
| Rows of watch events in a year (a start, and an end when it was watched to the end) | up to 0.7 million | up to 7 million | up to 73 million |
| What breaks | nothing | **the disk and the traffic of one server.** Way out: the file store moves to a disk of its own; a cache in front for public videos | **sending every piece through PHP.** At 100 times that is about 60 pieces a second. Way out, named in spec/01 line 412: a delivery network in front, with the same signed addresses |

The database is not what breaks. The lists read one page along an index at every size.

## Decisions taken in this plan (each with its reason and source)

### The upload

1. **The film goes through our own server, in pieces of 8 MB.** The browser cuts the file and sends one piece per request; each piece is stored as a file in the bucket `staging` with `FileStore::storeGenerated()` (`ObjectPath::staging()`, line 78). After a break the page asks which pieces have arrived and sends the rest, also on another day, within `videos.upload_hours` (new setting, 48). Reasons: PHP takes at most 64 MB a request (`php.ini` lines 3, 4); a mobile line loses one piece and not the whole film; Joy accepted "through our own server" for health records (CR-34).
   - Other ways looked at: (a) a direct signed address to the file store, as spec/05 1.9 says: Garage can do it (its S3 page lists all multipart calls and signed addresses as implemented), but it opens the store to the internet and no check of ours stands in front; (b) the tus protocol: one more library on both sides for what two routes do.
   - Price: a PHP worker is held while a piece arrives. The web server in front must take in the whole request first (deploy work) and cap this route at 9 MB. Every stored and every deleted piece writes one audit row (`FileStore.php` lines 478 and 613): 500 rows for the largest film. The deviation from spec/05 1.9 is change request 1.
2. **What is checked at which moment.**
   - Before the first byte: the size the browser names, against `videos.max_upload_mb`; the free places of this person (decision 4).
   - The first piece: it must begin like an MP4, MOV or 3GP film. NEW `App\Core\Files\FilmType::sniff()` reads the `ftyp` box; the shared `ContentType` stays as it is, because it answers `audio/mp4` for the same bytes and the vault depends on that.
   - Every piece: its exact size (all but the last have 8 MB) and its SHA-256, which the browser sends. A piece that arrived already gives the same answer again.
   - At the end: all pieces are there and the sum is the size that was named. Then the film is only a pile of bytes nobody has believed yet: decisions 5 to 9.
3. **The video row exists first, as a draft.** The doctor can write the title while the film goes up. Therefore `source_file_id` may be empty at the start (023000).
4. **Limits per person, as settings:** one upload at a time, `videos.unfinished_per_person` (3) videos that are not sent yet, `videos.uploads_per_month` (20) for a doctor; staff have no monthly limit. Without these one account could fill the disk: 600 pieces an hour are 4.8 GB.

### Making the two versions

5. **ffmpeg 7.1.6 from Debian 13, in a small container of its own that can do nothing else.** NEW service `film-cutter`, image `infra/local/film-cutter/Dockerfile`: Debian 13 (trixie), package `ffmpeg`, one script. It has **no network, no password, no database, no file store**. It sees one shared folder. It runs as an ordinary user, with a read-only system, no extra rights, limits on memory (1.5 GB), processors (2, at the lowest share), processes (64) and time.
   - Why at all: spec/03 already asks for it (threat T58, line 478: "transcode in the isolated media worker, only renditions are served").
   - Why not in the PHP image: ffmpeg reads hostile files in C, and errors that let a file take over the program are found every year (ffmpeg.org/security.html lists several for each release of 2026). In the PHP worker such a file would sit beside the keys of the database and of all health files.
   - Why Debian's package and not the newest 9.1 (20 Nov 2026): Debian ships 7.1.6 through its security channel, and ffmpeg.org lists 7.1.6 as released on 1 Dec 2026. We get repairs by building the image again. Debian's tracker still shows many open smaller findings for it (at least 62 on 24 Dec 2026), which is one more reason for the locked container and against trusting the program. Building the image again every month is a line for WP-25.
   - Licence: Debian's build is under the GPL (version 2 or later), because it holds libx264 and libx265. We run it as a program of its own on our server and give it to nobody, so our code is not touched. It must never be packed into the phone apps. H.264 is patented in some countries; videos that are free to watch are the harmless case as far as we know, but nobody here is a lawyer: question for the lawyer, does not hold the build.
   - A change of the pinned images is change request 2 ("change them only through a CR", Dockerfile line 2).
6. **How PHP and the cutter talk: a folder.** `runs/{run}/film`, `runs/{run}/order` (two numbers: height and kbps of each version), then an empty file `go`. The cutter takes the oldest folder with `go`, works, writes the results and at last `done` or `failed`. It accepts only digits in `order`, builds every command itself, and ends after each film, so Docker starts it fresh: nothing of one film is in its memory at the next.
7. **Nothing waits for hours.** No PHP worker stands beside a running ffmpeg.
   - `StartFilmRunsJob` (every minute): takes waiting runs, at most two folders at a time (one that is cut, one that is next).
   - `FetchFilmJob` (queue `media`): puts the pieces together in the folder, checks the size, writes `go`.
   - `CollectFilmJob` (queue `media`), sent when `done` stands there: checks the results (decision 9), stores the film and the two versions, moves the state, deletes pieces and folder.
   - NEW queue `media` with one worker, its own connection `redis-media` (at most 900 seconds a job, `retry_after` 960) and its own supervisor, as `reports` has it (`config/queue.php` lines 78 to 85). `tests/Architecture/QueuesTest.php` holds this.
   - After a crash, a restart or a release the row in `health_video_runs` and the folder are still there, and the next minute goes on. Three tries, then `failed` with a reason.
8. **What the two versions are** (plan-WP-10 line (a), exact): MP4, H.264 High, `yuv420p`, a key picture every 2 seconds, AAC-LC sound or none, the index in front. Clear: the short side at most `videos.standard_max_height`, at most the kbps of the ladder in `LowDataBelowStandard` (720 gives 2,500, sound included). Small: short side 360, `videos.low_data_kbps` (300) in all, 48 of it for one sound track. At most 30 pictures a second. Never made larger than the film. A film held upright stays upright. A film with bright "HDR" colours is brought to normal colours, or it looks grey on most phones.
   - `-map_metadata -1 -map_chapters -1 -sn -dn` and one picture and one sound track only: place, phone model, time, subtitles and data tracks are gone. This answers point 2 of the privacy read.
   - Speed preset `veryfast`, two threads (see "Measured").
9. **Every film is an enemy until the end.** Four walls, each with a test:
   - *Before:* only the readers for MP4 and MOV are switched on (`-format_whitelist`), only files may be opened (`-protocol_whitelist file`), only the listed decoders (`-codec_whitelist`: h264, hevc, aac, mp3, amrnb, amrwb, pcm_s16le, pcm_s16be), at most 8.9 million points a picture (`-max_pixels`), at most 8 tracks. The mov reader's options for outside tracks stay off, which is ffmpeg's default ("poses a security risk", ffmpeg-formats). The length is read before anything is cut: over `videos.max_minutes`, or under 5 seconds, ends it.
   - *During:* memory, processors, time (10 minutes and 8 times the length of the film) and the size of each result are limited. Too much of any = `failed`.
   - *After:* the cutter measures its own results with ffprobe. But a cutter that was taken over could lie, so PHP looks too, without ffmpeg: NEW `FilmBoxes` reads the boxes of the MP4 (`ftyp`, then `moov` before `mdat`, nothing unknown, one picture track with `avc1`, at most one sound track, length within 1 second, size under the ceiling). Only then the version is stored and `ready`.
   - *For people:* nobody ever gets the original. There is no route to it: `play()` serves only versions (`ReadPublicVideos::playable()`, lines 167 to 172), and the bucket is stream only (`Bucket.php` lines 40 to 43). The person who approves watches the version, not the original. That is why no virus scanner is needed for films.
10. **The cover:** the doctor chooses a picture, or takes the one the cutter took at one tenth of the film. Both go through `StoreVideoCover`, which draws the picture anew. This work also deletes the old cover and its copies when one is replaced, after the commit.
11. **The original is kept only for a time.** spec/02 keeps it until 90 days after the video was taken off for good. That can mean years, and an original is about 6 times as big as both versions together (measured clip: 17,127 kbps against 2,533 and 309), more for a 4K film. Plan: deleted `videos.source_keep_days` (new setting, 90) after the publication. Question 2. What is lost: making a better version later from the original.

### The states and the approval

12. **NEW state `ready`.** See the table "States of a video". It gives the doctor the look at the finished video that FL-55 step 4 promises.
13. **A change of a published video never changes the film.** New title, text, topic or cover of a doctor's video: the old ones stay, the new ones wait in `health_video_changes`, a reviewer approves, one transaction puts them in. A new film is a new video, as on YouTube, which Joy named as the picture (CR-31); the doctor then takes the old one off. Reason: the address, the reports and the numbers of a video belong to one film, and the database holds the files of a published video fast (lines 353 to 356). This departs from FL-55 step 7 for the film only (change request 3). Company videos change at once.
14. **The approval has a checklist.** The reviewer ticks: watched to the end; no wrong or dangerous advice; no promise of a cure; no advertising (question 6); nobody is shown who may not be (question 7); language and topic fit. "Approve" needs every tick, and the server asks for them, not only the page. "Send back" needs a note. The wording is the medical lead's.
15. **Nobody approves themselves.** `NotSelfRule` compares login, phone number and BMDC number. It lives in the Doctors module; WP-23 asks it through a NEW contract in Core, `App\Core\Directory\DoctorIdentityCheck`, bound by the Doctors module. The database keeps its own rule on top. A doctor who may not be booked at this moment can still be approved; the video then shows as soon as the doctor may be booked, and the reviewer's page says so.
16. **The three promises** (decision of this plan, wording for the medical lead and the lawyer): the film and its music are mine or I may use them; every person who can be seen or heard agreed; it is general information, no advice for one person. They are asked for every film again, and the row names film and wording. A company upload asks the same.
17. **Taking off.** A doctor withdraws an own video at once, with a reason. Staff take off any video (a content editor only company videos), with a reason. A doctor may send a video again that staff took off, but it goes through approval, and the reviewer sees in red who took it off and why.
18. **Approval switched off** (`videos.doctor_needs_approval` false): `ready` goes straight to `published`. Such a video can never be made public, because nobody reviewed it (`health_videos_public_check`). The setting's page says so.

### Who sees what

19. **A doctor's video is there only while the doctor may be booked.** The rule is `ListedDoctors::rule()`, asked and not copied: bookable, registration in date, login active. The last part (a login that was locked because the phone was stolen, which the privacy read asks for by name) came with the repair on `wp/11-r3-proof`; `is_bookable` itself does not carry it, so nobody may ask that column alone. NEW contract in Core, `App\Core\Directory\VideoDoctors`: `visible()` gives that same rule as a condition for a query, `named(ids)` gives title, name, BMDC number and photo for a whole page in one read. The Doctors module binds it; without the binding no doctor's video is shown.
    - The same condition stands in the public list, the public page, the site map, the signed-in list and page, and in the question asked for each piece that is played. So a playing video stops too.
20. **One class per audience, one rule inside.** `ReadPublicVideos` stays the only reader for guests; its `where publisher_type = 'company'` (line 203) becomes "company, or `VideoDoctors::visible()`". NEW `ReadVideos` for signed-in people: published, day reached, both versions ready, company or visible doctor; not `is_public`. Both build on one shared piece, `Support\ShowableVideo`, so that no condition is written twice. "Published but the doctor is away" is not a state in the table: it is asked each time, and is never wrong because a job did not run.
21. **We count views, not people.** The spec has a column for the person in each watch event. A list of who watched the video about HIV or pregnancy says something about that person's health. Plan: `user_id` stays empty; `viewer_key` is a one-way code of person, video and day, made with a secret key that is new every day and gone after the night's count. The key lives only in the cache (Valkey), never in the database or a backup; if it is lost in the middle of a day, some people count twice that day, and that is all. It lets us count a person once a day and tells nobody anything later. Question 5; change request 4. "Continue watching" of the phone app lives on the phone.
22. **Numbers.** A view is written when the player asks for the addresses, and "watched to the end" when the player says so. The night job counts each person once per video and day, writes the day to `daily_metrics`, and sets `play_count` to the sum of the days. Not from the events, as spec/02 says: they are deleted after `retention.video_events.days`, and the number would shrink. Seen by the doctor (own videos) and staff; never by patients (CR-31).
23. **Reports.** Eight reasons, a note of at most 500 letters. One open report per person and video (the database), and not again within `videos.report_again_days` (30) after an answer. Staff see one line per video with the number of different people and the reasons; `person_shown` and `unsafe_advice` stand on top and send a notice at once. The doctor hears only that a video was taken off and why, never who reported or how many. Nothing comes off by itself (question 3). A person who closes reports cannot be the doctor of the video.
24. **Public on the website.** The switch belongs to whoever has `admin.web_pages.edit` (content editor and admin; there is no separate publish right for the website, `permission-matrix.php` lines 851 to 853). Off by default, a line in the audit each way, refused without subtitles when somebody speaks, refused for a doctor who said no. Every Action that takes a video out of `published` clears it in the same UPDATE. Subtitles are a WebVTT file: the server reads it and writes a new one with times and plain text only. A video without speech needs a text that says what is seen.

### Cross-cutting

25. **New settings** (every default can be changed by Joy; bounds in brackets): `videos.upload_hours` 48 (1 to 168); `videos.unfinished_per_person` 3 (1 to 20); `videos.uploads_per_month` 20 (1 to 500); `videos.source_keep_days` 90 (7 to 3650); `videos.unused_keep_days` 90 (30 to 3650): after so many days without a change a video that was never sent is deleted whole, and of a returned or taken off one the files go and the row stays; `videos.report_again_days` 30 (0 to 365); `retention.video_reports.years` 2 (1 to 10; spec/02 names the 2 years); limiters `rate_limits.video_upload` [600, 60] and `rate_limits.video_play` [240, 1], both per person, and `rate_limits.video_reports` [10, 60]. Changed: `videos.max_upload_mb` 500 becomes 2,000 (question 1).
    - Fixed in the code, with reason: 8 MB a piece (fits every limit in between), 2 seconds between key pictures (the player jumps by them), 30 pictures a second, 48 kbps sound in the small version, 3 tries, the lists of decision 9.
26. **Files are deleted after the commit, never inside it** (the way of `VideoSample.php` lines 77 to 83), and the row says so afterwards. An original or a taken off video is not deleted while a report on it is open. **A video that was ever sent keeps its row for good,** because the promises and the reviews point at it (foreign keys RESTRICT) and are the proof of who said and approved what. Only a video that was never sent can be deleted, by its doctor or by the clean-up.
27. **When a doctor leaves,** a listener on `DoctorStatusChanged` to `left` takes every published video of that doctor off, with the system as the person and "the doctor has left" as the reason. From then on the 90 days run. This is needed on top of decision 19: without it the files would stay for ever. A night job does the same for any it missed.
28. **Notices** stand in the app only, with general words and never the note (`DoctorNotices.php` lines 13 to 17): `doctor.video_ready`, `doctor.video_failed`, `doctor.video_approved`, `doctor.video_sent_back`, `doctor.video_taken_off`, `staff.video_waiting`, `staff.video_reported`.
29. **Privacy of the patient's request.** Signed-in pages send `no-store`; covers for signed-in people are sent `private`; no title and no search word goes to any other server.
30. **Data rights** (closes the two open rows of `person-data-map.php`, lines 146 and 147). `VideoDataSection` exports to a doctor the own videos (titles, texts, states, dates, promises) and to everybody the own reports. A deleted patient account: reports stay and point at the emptied login, as the map says; watch events hold no person (21), and the map's row says so. If Joy answers question 5 with (b), export and deletion of the watch events are built here too.

## States of a video

| State | Who sees it | How it gets there | What can happen next |
|---|---|---|---|
| `draft` | the uploader | created; or a new film is chosen after `ready`, `rejected` or `failed` | the film is whole: `processing` |
| `processing` | the uploader ("we are preparing it") | the upload is complete | `ready` (doctor); `published` (company); `failed` |
| `failed` | the uploader, with a plain reason | not a film, too long, damaged, too heavy, three tries | the same film again: `processing`; another film: `draft` |
| `ready` (NEW) | the uploader | both versions checked; or taken back from `in_review`; or the text changed after `rejected` | sent: `in_review`; approval off: `published`; another film: `draft` |
| `in_review` | the uploader and the reviewers | sent, with the three promises | approved: `published`; `rejected`; taken back by the doctor: `ready` |
| `rejected` ("sent back") | the uploader, with the note | a reviewer | text changed: `ready`; another film: `draft` |
| `published` | patients, while the doctor may be booked; everybody, when `is_public` | approved, or a company video is ready | taken off: `unpublished` |
| `unpublished` | the uploader and staff, with the reason | doctor, staff, or the system when the doctor left | doctor: `in_review` again; company: `published` again; after `videos.unused_keep_days` the files go and it stays here for good (the same holds for `rejected`) |

A move that is not in this table is refused by the database. The move `processing` to `in_review` of today goes: nothing uses it yet (no code sends a video there; the schema tests that do are changed in the same commit).

## Measured (24 Dec 2026, on this PC)

How: Debian's ffmpeg 7.1.6-0+deb13u1 with libx264 0.164, in a container of its own with 2 of the 12 processors, started through a light slot while other work ran on the PC. So the times are more on the slow side; the processor seconds are the better number. The first clip was made by us to be hard: 60 seconds, 1920x1080, 30 pictures a second, moving everywhere, with grain, with sound, 128.5 MB (17,127 kbps). Scripts and raw output: `H:/WORK/AZMION/wp08-scratch/p23/`.

| What | Time | Processor time | Most memory | Result |
|---|---|---|---|---|
| clear version (720), fast preset `veryfast` | 55 s | 99 s | 225 MB | 19.0 MB, 2,533 kbps |
| the same, `medium` | 85 s | 162 s | 320 MB | 19.0 MB, 2,533 kbps |
| small version (360), `veryfast` | 26 s | 48 s | 136 MB | 2.3 MB, 309 kbps |
| the same, `medium` | 31 s | 59 s | 163 MB | 2.3 MB, 308 kbps |
| both in one go, `medium` | 101 s | 185 s | 382 MB | the same two files |
| clear version, `veryfast`, **in the locked container** (no network, read-only, ordinary user, no rights, 1 GB, 64 processes) | 41 s | 79 s | 223 MB | 19.0 MB |
| 10 seconds of an iPhone-like film: 4K, HEVC 10 bit, HDR, held upright, 40,248 kbps, colours brought to normal, clear version only | 24 s | 44 s | 506 MB | 720x1280, normal colours, upright |
| the same without the step for the colours | 17 s | 33 s | 307 MB | |

**`veryfast` is chosen for both versions.** The likeness to the film (SSIM over 20 seconds, 1 = the same) is 0.957 against 0.958 for `medium` in the clear version and 0.963 against 0.965 in the small one, at the same size and about 60 percent of the processor time (clear version; 81 percent for the small one). One clip of our own proves this only roughly: step 3 of 23a looks at a real face with both.

**Also tried, with the result seen:**
- Lists of decision 9: a film with another picture format is refused ("Codec (mjpeg) not on whitelist"), another container is refused ("Format not on whitelist"). A playlist, noise and a film cut in the middle, each named `.mp4`, are refused in under half a second.
- `-max_pixels` refuses a picture above the limit ("exceeds specified max pixel count"). A 4K picture has 8.3 million points, so the limit of 8.9 million lets it pass.
- A place and a phone model written into the film are gone after the cut; the bytes were searched, not only the listing.
- From inside the locked container the network is "unreachable" and the system "read-only".
- A run stopped by `timeout` ends with 124, so "too long" can be told from "damaged".
- **Two traps for the builder.** With 64 processes allowed, ffmpeg fails when it chooses its number of threads itself (it saw 12 processors): give `-threads 2` on both sides. A limit with `ulimit -v` stops ffmpeg from starting at all: the limit of memory belongs to the container.

**What follows:**
- One minute of ordinary film needs at most about 81 seconds of cutting with two processors (`veryfast`, both versions one after the other). **15 minutes of film need about 20 minutes,** 15 minutes of 4K HDR about 45 (35 for the clear version; the small one was not measured from 4K, 10 is an estimate). The time limit of decision 9 (10 minutes and 8 times the length: 130 minutes) leaves room for a slow server.
- Memory for the cutter: **1.5 GB**. Three times the most we saw. More is never given.
- Room on disk while one film of 2,000 MB is cut: about 7 GB (two folders, and PHP's own copy while it stores).
- The program with everything it needs adds about 400 MB. It sits in the cutter's image only; the PHP image stays as it is.

**This PC** carries one cutter easily: 2 of 12 processors. **The later server:** requirements.md CR-17 names the server but not its size; ASSUMPTION: 4 processors and 16 GB, to be looked at before the deploy. One cutter with 2 processors at the lowest share is then the most it should get, and none during calls if WP-16's tests show that calls suffer. At 20 minutes a film that is about 70 films of 15 minutes a day: just enough for 100 doctors who all send the most they may (20 a month each, about 67 a day), and far more than we expect at the start.

## Threat model

| Danger | What could happen | What this plan does | What is left |
|---|---|---|---|
| **A film built to take over the program that reads it** | code of a stranger runs on our server | the cutter has no network, no password, no other file than this film, no rights, and ends after each film (decision 5); short lists of readers and decoders (9) | inside the cutter it could spoil its own result; decision 9 "after" looks at every result without ffmpeg |
| **A film that eats memory or time** (huge pictures, a thousand tracks, an endless length) | the server stands still for patients in a call | limits on points, tracks, memory, processors, time and result size; one film at a time; a failed film touches no other | one processor pair is busy for the length of the limit |
| **A file that only looks like a film** (a playlist that names our own files, a web page, a zip) | our own files leak into a video | only files, only MP4 and MOV readers, no outside tracks; the first piece is looked at; a playlist called `.mp4` is a test case | none known |
| **Filling the disk** | nothing can be stored any more, not even a prescription | the limits of decision 4, the end of uploads after 48 hours, clean-up of what nobody uses, `StorageRoomCheck` on the health page with a warning at 80 percent | the size of the disk is a deploy decision |
| **Somebody else's upload** (guessing numbers of videos, pieces, uploads) | a doctor sees or changes a video of another one | every read begins at the doctor of the signed-in login; a foreign id gives 404; no doctor id in any address (`OwnDoctor.php` lines 13 to 16 is the pattern) | none |
| **A stolen login of a doctor** | false advice under a real name | approval by a person; a locked login hides the doctor's videos at once (19) | with approval switched off this wall is gone; the setting says so |
| **A false health claim** | a patient follows it | approval with a checklist by the medical lead or an admin; the note under every video; reports with "unsafe advice" on top; taking off works within seconds, also in a running player | a reviewer can be wrong; the audit shows who approved and what was ticked |
| **Copyright** (music, a film from the internet) | a claim against the company | the promise with name, film and wording; the report reason `copyright`; every version stays as proof until the clean-up, which waits while a report is open | we have no automatic music check |
| **A person shown without consent, a patient, a child** | harm to that person; a claim | the second promise; the checklist; the report reason that goes to the top; question 7: at first no patients at all; place and time are removed from the file | somebody without a login needs the contact page of WP-15 |
| **A doctor who left, is suspended, or whose registration ended** | patients trust a doctor who may not work | hidden by the question asked each time, not by a job (19, 20); leaving takes the videos off (27) | none |
| **Reports as a weapon** (a group reports one doctor) | a good doctor disappears | no report takes anything off (23); different people are counted, not reports; ten reports an hour a person; 30 days before the same person can report the same video again; the reporter's name is seen by staff only | staff must read the reports; see question 3 |
| **A reviewer who favours** | own or a friend's video passes | never the own one (15); every approval with its ticks in a record that cannot be changed | friends are not known to a machine |
| **Text as a trap** (title, description, subtitles, file name) | a script runs in the page of a reviewer or patient | plain text everywhere; subtitles are written new (24); the name of the file on the doctor's phone is never stored or shown | none known |
| **Copying a video** | a patient films the screen or keeps the pieces | addresses live for minutes and are bound to one file; no download button | whoever can watch can copy; that is true for every video site |
| **Learning what a patient watched** | a hint at an illness | decision 21; no title in a log, a notice or an address; no other company sees the request | the web server's log shows the id of a video and the network address for as long as logs are kept (WP-25) |

## Words used on the pages (binding; keys in `lang/json/videos*`; a Bangla reader checks them before the gate)

| Meant | English | Bangla |
|---|---|---|
| the area | Health videos | স্বাস্থ্য ভিডিও (as `admin_nav.videos` has it) |
| `draft` | Not sent yet | এখনো পাঠানো হয়নি |
| `processing` | We are preparing it | প্রস্তুত করা হচ্ছে |
| `ready` | Ready: watch it and send it | তৈরি: দেখে পাঠিয়ে দিন |
| `in_review` | Waiting for approval | অনুমোদনের অপেক্ষায় |
| `rejected` | Sent back | ফেরত এসেছে |
| `published` | Patients can see it | রোগীরা দেখতে পারেন |
| `unpublished` | Taken off | সরানো হয়েছে |
| `failed` | We could not prepare this film | ভিডিওটি প্রস্তুত করা যায়নি |
| two versions | Clear / Less data | the words WP-10 has (`site_videos.standard`, `site_videos.low_data`) |

## Routes: who may call each one (deny by default)

Every id carries `whereUuid`; a foreign or unknown id is 404. No route asks for a fresh step-up: nothing here moves money, rights or health data, and everything can be undone (spec/03 lists no step-up for these actions; settings keep their own).

**Doctor**, `/console/videos`, name `console.videos.*`. Middleware `auth`, `device-session`, `surface:console`, `idle`, `auth-page`, `can:education.videos.manage_own`, and the doctor row of the login (`OwnDoctor::isPractising`: approved or suspended; a suspended doctor may read and withdraw, but not upload or send).

| Route | Input | Limiter | Writes and audit |
|---|---|---|---|
| GET `/` ; GET `/{video}` | state, cursor | `api` | none |
| POST `/` | title 3 to 120, topic (active), language, description up to 2,000, has speech | `api`, `Idempotency` | draft; audit |
| PATCH `/{video}` | the same, version of the row | `api` | text of a draft; on a published one a waiting change; audit |
| POST `/{video}/upload` | size, name ending | `upload` | opens the upload; 413 `video_too_large`; 409 `upload_running`, `too_many_unfinished`, `monthly_limit` |
| GET `/{video}/upload` | none | `api` | which pieces are there |
| PUT `/{video}/upload/{number}` | raw bytes, `Content-SHA256` | `video_upload` | the piece; no audit row of its own beyond `file.stored` |
| POST `/{video}/upload/complete` | none | `api` | `processing`, a waiting run; 409 `pieces_missing` with their numbers |
| POST `/{video}/cover`, `/{video}/captions` | a picture; a WebVTT file up to 512 KB | `upload` | files; audit |
| POST `/{video}/play` | none | `video_play` | two addresses for the own preview; no view is counted |
| POST `/{video}/submit` | the three promises, wording version, public yes or no | `api`, `Idempotency` | statement, `in_review` (or `published`); audit; notice to reviewers |
| POST `/{video}/take-back`, `/{video}/withdraw` | withdraw: reason 5 to 500 | `api` | `ready`; `unpublished`; audit |
| DELETE `/{video}` | version | `api` | only a video that was never sent (26); 409 `video_was_sent`; audit |
| GET `/console/media/videos/{file}` | signed | `video_play` | the pieces of the own preview |

**Staff**, `/admin/videos`, name `admin.videos.*`. Middleware `auth`, `device-session`, `surface:admin`, `idle`.

| Route | Key and rule | Limiter | Writes and audit |
|---|---|---|---|
| GET `/`, GET `/{video}`, history | `education.reports.read` | `api` | none |
| POST `/`, PATCH `/{video}`, the upload routes, cover, captions, play | `education.company_videos.upload`; company videos only | as above | audit |
| GET `/review`; POST `/{video}/play` for a doctor's video | `education.doctor_videos.decide` | `api`, `video_play` | none |
| POST `/{video}/review` | the same key; not oneself (15) | `api`, `Idempotency` | review row, `published` or `rejected`; audit; notice; 409 `already_decided` |
| POST `/changes/{change}/review` | the same | the same | the change is put in or sent back |
| POST `/{video}/unpublish`; POST `/{video}/publish-again` (company) | `education.videos.moderate`; a content editor only company videos | `api` | audit; notice to the doctor |
| PUT `/{video}/public` | `admin.web_pages.edit` | `api` | `is_public`; audit each way; 422 names what is missing |
| GET `/reports`; POST `/{video}/reports/answer` | read: `education.reports.read`; answer: `education.videos.moderate`, not oneself, a content editor only company videos | `api` | answers all open reports of this video at once: `dismissed`, or `actioned` with taking off, in one transaction |
| GET, POST, PATCH `/topics` | `education.topics.manage` | `api` | audit. No delete: a topic is switched off |

**Patient web**, `/app/videos`, name `app.videos.*`. Middleware `auth`, `device-session`, `surface:app`, `idle`, `consent-current`, `auth-page`, `can:education.videos.watch`; 404 while `videos.enabled` is off.

| Route | Input | Limiter | Writes |
|---|---|---|---|
| GET `/` (`app.videos.index`) ; GET `/{video}` | topic, language, q 2 to 60, cursor | `api` | none |
| POST `/{video}/play` | none | `video_play` | two addresses; one watch event |
| POST `/{video}/complete` | which version | `api` | one watch event |
| POST `/{video}/reports` | `can:education.videos.report`; reason, note up to 500 | `video_reports`, `Idempotency` | a report; 409 `already_reported` |
| GET `/app/media/videos/{file}` (signed); `/app/media/video-covers/{video}/{width}`; `/app/media/video-captions/{video}` | signature, or the rule of 20 | `video_play`; `media` | none |

**Guests:** the routes of WP-10 stay. NEW `GET /media/video-captions/{video}`, beside the cover route in `app/Modules/Education/routes/media.php`, asks `ReadPublicVideos`.

**API `/api/v1`** (same Actions, requests and limits): the patient's six of spec/05 lines 549 to 554 in 23b. The doctor's (lines 417 to 421) in 23a, with the upload in pieces instead of "upload id", because WP-35 needs them and they cost only the thin layer.

## Files that change (all NEW unless marked)

- `database/migrations/2026_12_2x_023000_add_video_ready_state.php`, `023010_create_video_upload_tables.php`, `023020_create_video_review_tables.php`, `023100_widen_video_reports.php`, `023110_add_video_viewer_key.php`, `023120_add_video_metrics_index.php`.
- `app/Core/Files/FilmType.php`, `FilmBoxes.php`; `app/Core/Directory/VideoDoctors.php`, `DoctorIdentityCheck.php`, with their empty defaults; MODIFIED `ObjectPath` (pieces, subtitles), `FileStore` (`servePublic` gets a private twin for signed-in people), `QueueName` (`media`).
- `app/Modules/Doctors/Support/VideoDoctorsAdapter.php`, `DoctorIdentityAdapter.php`; MODIFIED `DoctorsServiceProvider`.
- `app/Modules/Education/`: `Models/{HealthVideoUpload,HealthVideoUploadPiece,HealthVideoRun,HealthVideoStatement,HealthVideoReview,HealthVideoChange}.php`; `Actions/Upload/*`, `Actions/Films/*`, `Actions/Own/*`, `Actions/Review/*`, `Actions/Staff/*`, `Actions/Watch/*`, `Actions/Reports/*`, `Actions/Topics/*`; `Jobs/{StartFilmRunsJob,FetchFilmJob,CollectFilmJob,CountViewsJob,CleanVideoFilesJob,EndOldUploadsJob}.php`; `Listeners/TakeOffVideosOfLeftDoctor.php`; `Support/{ShowableVideo,FilmFolder,FilmOrder,VideoStates,Subtitles,VideoProblem,VideoNotices,VideoDataSection,StorageRoomCheck}.php`; `Policies/HealthVideoPolicy.php`; controllers, requests, `routes/{console,admin,app,api}.php`; MODIFIED `ReadPublicVideos`, `StoreVideoCover`, `routes/media.php`, `EducationServiceProvider`, `README.md`.
- `infra/local/film-cutter/{Dockerfile,cut.sh}`; MODIFIED `infra/local/compose.yaml` (the service, one shared folder for it and Horizon).
- Pages: `resources/js/pages/console/videos/{index,edit}.tsx`; `pages/admin/videos/{index,show,review,reports,topics}.tsx`; `pages/patient/videos/{index,show}.tsx`; `kit/media/{film-upload.tsx,film-upload.ts}`; `types/{console-videos,admin-videos,patient-videos}.d.ts`; `lang/json/{videos,console_videos,admin_videos}/{bn,en}.json`.
- MODIFIED `resources/js/types/site-videos.d.ts`: only `expiresAt` goes (L1 of the privacy read); the publisher type already carries the number.

### Shared files and their one owner

The lead alone edits these, in step 1 of each pull request, so that no two builders touch one file: `settings-catalogue.php`, `RateLimits.php` and its list of names, `QueueName.php`, `config/horizon.php`, `config/queue.php`, `config/core.php`, `routes/console.php`, `NotificationTemplateSeeder.php`, `person-data-map.php`, `admin-nav.ts` and the console menu, `SiteLinksTest.php`, `compose.yaml`, the schema test files (`EducationSchemaTest`, `IndexUseTest`, `SpecColumnsTest`, `RowVersionTest`), `openapi`, `EducationServiceProvider`, every `routes/*.php` of the module (with empty controllers), `HealthVideo.php`, `HealthVideoPolicy.php`, `database/sample/VideoSample.php`. A builder who needs a line in one of them asks the lead.

## Order of work

**23a, making a video**

| Step | Who | Files | Needs | Test database |
|---|---|---|---|---|
| 0 | lead | reads the merged names of WP-10, WP-11, WP-18 (its piece upload of pages is a sister of ours); writes the baselines | "accept plan"; WP-10 and WP-11 on `main` | none |
| 1 | lead | the three migrations with their schema tests first; states, policy, contracts, shared files, props types, `VideoFixtures` | 0 | `dorodi_test_wp23` |
| 1b | fresh reviewer | the props of console and admin | 1 | none |
| 2 A `upload` | builder | `Actions/Upload`, `FilmType`, `EndOldUploadsJob`, `film-upload.ts(x)` | 1 | `dorodi_test_wp23a` |
| 2 B `cutter` | builder | `infra/local/film-cutter`, `Actions/Films`, `FilmFolder`, `FilmOrder`, `FilmBoxes`, the three film jobs | 1 | `dorodi_test_wp23b` |
| 2 C `own and review` | builder | `Actions/Own`, `Actions/Review`, `Actions/Staff`, `Actions/Topics`, `VideoNotices`, the two adapters in Doctors | 1 | `dorodi_test_wp23c`, `dorodi_test_wp23c_race` |
| 2 D `pages` | builder | `pages/console/videos`, `pages/admin/videos` but `reports`, their words | 1b clear | `dorodi_test_wp23d` |
| 3 | lead | joins; whole module; a real phone film through the real cutter; screens in both languages | A to D | `dorodi_test_wp23` |
| 4 | fresh verifier | `verify-WP-23a.md` | 3 | `dorodi_test_wp23v` |

**23b, watching a video** (cut from `main` after 23a)

| Step | Who | Files | Needs | Test database |
|---|---|---|---|---|
| 1 | lead | the migrations 0231xx, shared files, props types | 23a merged | `dorodi_test_wp23` |
| 2 E `watch` | builder | `ShowableVideo`, `ReadPublicVideos`, `Actions/Watch`, `CountViewsJob`, `Subtitles`, media routes, the public switch | 1 | `dorodi_test_wp23e` |
| 2 F `reports and end` | builder | `Actions/Reports`, `CleanVideoFilesJob`, the listener, `VideoDataSection`, `pages/admin/videos/reports.tsx` | 1 | `dorodi_test_wp23f`, `dorodi_test_wp23f_race` |
| 2 G `patient pages` | builder | `pages/patient/videos`, the doctor's name on the public pages | 1 | `dorodi_test_wp23g` |
| 3 | fresh reviewer | **the new privacy read** of `site-videos.d.ts` and `patient-videos.d.ts` against doctors' videos; must be clear before the merge | E | none |
| 4 | lead, then a fresh verifier | two browsers; low data; a doctor suspended while a video plays; `verify-WP-23b.md` | all | `dorodi_test_wp23v` |

A to D and E to G share no file. Lessons that bind every builder: Risks 13 to 18 of plan-WP-18.md.

## Proof (the failing test first; one command per check)

Command for all: `sh H:/WORK/AZMION/wp08-scratch/slot.sh light sh H:/WORK/AZMION/wp08-scratch/dcw.sh <worktree> <database> php artisan test --compact tests/Feature/<file>`. Browser and unit tests of the pages with `npx vp test run`.

| Check | Test file | First red because |
|---|---|---|
| Every move of the state table is allowed, every other refused, by raw SQL; a review of an older film never counts; the CHECKs of the switch | `Schema/Wp23VideoSchemaTest` | there is no `ready` |
| The way back of each migration with data in the tables (a `ready` video goes back to `draft`) | the same | no migration |
| Each query uses its index | `Schema/IndexUseTest` | no index |
| Pieces: a break and going on, the same piece twice, wrong size, wrong code, a piece too many, somebody else's upload, 48 hours over, limits of decision 4 | `Education/FilmUploadTest` | no route |
| Only MP4, MOV, 3GP; a PDF, a playlist, a sound file and a WebM refused with words | `Education/FilmTypeTest` | no class |
| The real cutter: good, upright, HDR, without sound, damaged, too long, a playlist, noise, pictures too large, 9 tracks. Each ends in `ready` or in the named `fail_code`, and none leaves a file behind | `Education/FilmCutterTest` (group `cutter`, needs the container) | no container |
| The cutter has no network, no rights, no secret: looked at from inside | `scripts/check-film-cutter.ps1` | no container |
| A lying cutter: a web page, a cut file, two picture tracks, a wrong length named `done` are refused by PHP alone | `Education/FilmBoxesTest` | no class |
| No place, phone or time in a version | `Education/FilmMetadataTest` | no container |
| A run goes on after a worker was killed between any two steps; two runs of one video at once | `Education/FilmRunTest` (with `CommittedChild`) | no job |
| Nobody approves themselves: same login, same phone, same BMDC number; two reviewers at once, one wins | `Education/VideoReviewTest`, `VideoReviewRaceTest` | no Action |
| A change waits, the old text stays, one transaction puts it in | `Education/VideoChangeTest` | no table |
| Suspended, hidden, left, registration over, login locked: gone from list, page, search, site map, cover, subtitles **and the next piece of a running film**, for guests and for patients; back again when put right | `Education/VideoDoctorRuleTest` | the rule lets companies through only |
| Taking off clears the public switch in the same statement; the switch needs subtitles, the doctor's yes, and a review | `Education/PublicSwitchTest` | no Action |
| A report never takes off; counting of people; the 30 days; the doctor learns no name | `Education/VideoReportTest` | no Action |
| One person counts once a day; no person's id in the table; the second count of a day gives the same number; a deleted month does not shrink the number | `Education/CountViewsTest` | no job |
| Clean-up: 48 hours, 90 days, an open report waits, a left doctor, a video that was sent keeps its row | `Education/CleanVideoFilesTest` | no job |
| Every route has its key, limiter and middleware; every foreign id is 404 | `Education/VideoRoutesTest`, `VideoIdorTest` | no route |
| The exact props; no private mark on any page | `Web/SiteVideosContractTest`, `Education/PatientVideosContractTest` | no type |
| No queue without a worker; a job shorter than its `retry_after` | `tests/Architecture/QueuesTest.php` | no supervisor |
| Upload with a break, preview, promises, sending; the player with "less data"; keyboard only; 360 px wide; Bangla and English | browser tests beside the pages | no page |

By hand, once, with pasted results: a film from a real Android phone and one from a real iPhone (4K, HDR, held upright), sent over a mobile line that is cut twice.

## Rollback

- **Before 23b goes out** no patient sees anything of it: revert the merge, `migrate:rollback --step=3`, remove the container and the shared folder.
- **After it:** the switch `videos.enabled` hides the whole area at once, without a release. That is the first thing to press.
- The way back of 023000 puts `ready` videos to `draft` and refuses while a video without a film exists; the script of the release lists those first. Tables with statements and reviews are written to a file before they are dropped.
- The cutter can be stopped alone: uploads still arrive and wait in `processing`; the page says "this takes longer than usual" after 60 minutes, and a red line stands on the health page.
- Files are the one thing no rollback brings back. The clean-up job therefore runs only from the second week after the release, behind a setting of its own day count, and writes its list first.

## Risks

1. **The size was planned as M and is L.** Two pull requests, each with its own review. What can be cut without losing safety, in this order: the doctor's API, the change of a published video (a doctor would take the video off and send a new one), the cover from the film.
2. **The cutter has only been tried with clips we made.** The first real films from cheap Android phones will bring surprises (changing picture rates, odd sound). Guard: each refusal has a reason in plain words and leaves the original until the clean-up, so we can look; the hand test with two real phones stands before the merge of 23a.
3. **One film at a time.** Ten doctors who send 15 minutes each on one evening wait hours for the last one (see "Measured"). The page shows the place in the queue. A second cutter is one number in the compose file, when the server has the processors.
4. **Calls are more important than films.** On one server the cutter gets the lowest share of the processors. If calls still suffer, the cutter moves to a machine of its own: it needs only the shared folder and its worker.
5. **The approval becomes the bottleneck.** If nobody has time, doctors lose interest. The menu shows the number that waits; the staff home tile shows the age of the oldest.
6. **WP-10, WP-11 and WP-18 are not merged on the day this is written.** Names may still move. Step 0 reads them again; the contracts in Core keep the change in two small classes.
7. **The iPhone.** The way of playing (one file, in pieces) stands only when WP-10's try on a real iPhone has passed (plan-WP-10 decision 24a). If it fails, the cutter has to write HLS as well; that would change decisions 7 to 9 and the play route, and this plan comes back.
8. **Subtitles cost work by hand.** Without them no video with speech becomes public. Somebody has to write them; see "For the medical lead and for operations".
9. **Old events carry a person.** Rows written before 23b do not exist on a real server. Should WP-31 or another package write `user_id`, the CHECK of 023110 does not forbid it alone; `CountViewsTest` does.

## Where the documents disagree, and what this plan does

| Place | Says | This plan |
|---|---|---|
| spec/01 line 318, spec/02 (renditions), spec/05 line 552 | HLS | one MP4 for each version, as plan-WP-10 decision 24a settled |
| spec/05 1.9 | direct signed upload | pieces through our server (decision 1) |
| spec/04 FL-55 step 4 and the state machine of WP-05 | the doctor sends after the preparation; the database knows no such state | NEW state `ready` (12) |
| spec/04 FL-55 step 7 | the old version stays while the changed one is checked | for the text yes, for the film no (13) |
| spec/02 `play_count` | "rebuilt nightly from events" | the sum of the daily numbers (22) |
| spec/02 `health_video_events.user_id` | the person | empty, with a one-way code (21) |
| spec/02 `source_file_id` | original deleted 90 days after the final taking off | 90 days after the publication (11), if Joy agrees |
| spec/06 WB-30, FL-56, spec/09 AS-06 | signed-in people only | public ones too, CR-19 and CR-31 |
| spec/01 line 318 | the transcoding job sets `in_review` | `ready`; the doctor sends it |
| spec/02 | hidden when suspended or out of date | also while the doctor's login is locked, as `ListedDoctors::rule()` has it (19) |

## Change requests this plan carries (numbers given by the lead at the gate)

1. The film goes through our own server in pieces (spec/05 1.9, as CR-34 for health records).
2. A new container with ffmpeg 7.1.6 from Debian 13 on the list of pinned software (build-readiness section 2).
3. The film of a published video is never exchanged; only its text and cover (FL-55 step 7).
4. We count views without keeping who watched (spec/02 section 17), after question 5.
5. The default of `videos.max_upload_mb` becomes 2,000, and originals are deleted after 90 days, after questions 1 and 2.
6. Three more report reasons (spec/02, spec/06 PA-108).

## Interfaces with other packages

- **WP-10:** its reader is widened in one line; its player, play routes and covers are used as they are. Its lines (a) to (g) for WP-23 (plan-WP-10.md, "Interfaces") are answered here: (a) 8, 9; (b) 24; (c) 19, 20; (d) 10; (e) 023000, 24; (f) 21 and Routes; (g) `app.videos.index`, `SiteLinksTest`.
- **WP-11:** two adapters in the Doctors module, one listener on `DoctorStatusChanged`. Nothing of its tables changes.
- **WP-12:** the button "Book this doctor" appears when `app.book.doctor` exists.
- **WP-15:** the contact page offers "I am shown in a video and do not want it". An answer there leads to `/admin/videos/{video}`.
- **WP-25:** `media-src 'self'`; the web server caps `PUT .../upload/*` at 9 MB and takes it in whole before PHP starts; builds the cutter's image again every month; deletes month tables of `health_video_events` that are older than `retention.video_events.days` (rows cannot be deleted one by one, line 227). No package does that today.
- **WP-31, WP-35:** the API of this plan; "continue watching" stays on the phone.

## For the medical lead and for operations

1. The wording of the three promises and of the checklist (decisions 14, 16). The build starts with our draft; it can be changed without a release.
2. May an admin who is no doctor approve a medical video alone? The permission table allows the medical lead and the admin (`permission-matrix.php` lines 1083 to 1087). Our advice: the admin approves only what the medical lead has seen, and the checklist names who judged the advice.
3. The words a patient sees when a video was taken off after unsafe advice. Our draft: "This video is no longer available." Should people who watched it be told? We keep no names (question 5), so that would not be possible.
4. The first list of topics in Bangla and English. The sample topics must not reach real patients.
5. Who writes the subtitles for public videos.

For the lawyer, before real patients: the text about rights and consent; the law on advertising by doctors; the H.264 patent question of decision 5.

## Questions for Joy

Seven questions. Each has our recommendation; "default" is a full answer. Nothing here was asked before: public videos (CR-19), their look, no view numbers, no comments (CR-31) and the approval stand as you decided.

1. **How big may a film be?** Today: 500 MB and 15 minutes. A film of 15 minutes from an ordinary Android phone has about 1,900 MB, so most doctors would be refused after 4 minutes of film.
   - (a) 2,000 MB and 15 minutes. **Recommended.** Sending such a film takes about 50 minutes on a 5 Mbit line; it goes on after a break.
   - (b) Stay at 500 MB: doctors must film short pieces or make the film smaller themselves.
   - Both numbers stay settings.
2. **How long do we keep the original film after the video is published?** We always keep the two versions people watch.
   - (a) 90 days. **Recommended.** 100 films a month of 1,000 MB then never need more than about 300 GB.
   - (b) For ever: about 100 GB more every month, and it is paid every month. Good only for making a better version years later.
3. **Many people report the same video. Should it disappear by itself until we have looked?**
   - (a) No. It goes to the top of the list and the staff get a message at once. **Recommended,** because a group could otherwise silence a doctor.
   - (b) Yes, from a number you choose. Safer against bad advice at night, when nobody looks.
4. **May a doctor say no to showing the video on the public website?**
   - (a) Yes. The doctor ticks it when sending; without the tick only signed-in patients see it. **Recommended:** name and BMDC number would be open to the whole internet.
   - (b) No, every approved video may be made public.
5. **Do we keep who watched which video?**
   - (a) No, only how many. **Recommended.** A list of who watched a video about an illness tells something about that person, and you wanted no tracking on the public ones.
   - (b) Yes, for 365 days. Then the list also belongs into "download my data" and into the deletion, which is more work.
6. **May a doctor advertise in a video:** the own chamber, a clinic, a medicine, a product?
   - (a) No. The name and the button "Book this doctor" are the only advertising. **Recommended.**
   - (b) The own chamber yes, products no.
7. **May real patients be shown in videos?**
   - (a) Not at the beginning, not even with consent. **Recommended,** until a lawyer has written the consent paper.
   - (b) Yes, with a signed paper that the doctor uploads. That adds a place for the paper, who may read it and how long it is kept.

**Told to you, nothing to answer.** Fixed on purpose, not settings: pieces of 8 MB, 30 pictures a second, 5 seconds as the shortest film, three tries, which kinds of film we take (MP4, MOV, 3GP, which is what phones make). They are technical limits. Everything else in decision 25 is yours to change.

## Gate

- [ ] A fresh reviewer has read this plan; findings folded
- [ ] Joy has answered questions 1 to 7
- [ ] Joy has accepted the change requests and said "accept plan"
- [ ] WP-10 and WP-11 are on `main`, WP-11 with the active login in `ListedDoctors::rule()` (`wp/11-r3-proof`); WP-10's try on a real iPhone has passed
- [ ] The names in "What stands today" were read again on that `main`
