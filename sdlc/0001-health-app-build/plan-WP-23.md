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

**One number needs your eye.** Today a film may have 500 MB and 15 minutes. These two do not fit together: a normal phone film of 15 minutes has about 1,900 MB. See question 1.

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
| FR-NTF-01, FR-WEB-04, FR-WEB-06, FR-WEB-07 | the notices of this module; low data and plain words on its pages |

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
| "This doctor may be seen now" | `app/Modules/Doctors/Support/ListedDoctors.php` lines 20 to 23: bookable, and the registration still in date today | the rule for doctors' videos |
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
| `source_removed_at`, `files_removed_at timestamptz(6) NULL` | when the original, and when everything, was deleted. With `files_removed_at` set the video can never leave `unpublished` |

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

**023110, numbers (23b).** `health_video_events` gets `viewer_key bytea NULL` (decision 21) and a CHECK `user_id IS NULL OR viewer_key IS NULL`. NEW partial index on `daily_metrics (dimension) WHERE metric = 'video_plays'`.

**023120, settings (23b and 23a, each its own rows).** See decision 25. No table changes.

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
   - Price: a PHP worker is held while a piece arrives. The web server in front must take in the whole request first (deploy work) and cap this route at 9 MB. The deviation from spec/05 1.9 is change request 1.
2. **What is checked at which moment.**
   - Before the first byte: the size the browser names, against `videos.max_upload_mb`; the free places of this person (decision 4).
   - The first piece: it must begin like an MP4, MOV or 3GP film. NEW `App\Core\Files\FilmType::sniff()` reads the `ftyp` box; the shared `ContentType` stays as it is, because it answers `audio/mp4` for the same bytes and the vault depends on that.
   - Every piece: its exact size (all but the last have 8 MB) and its SHA-256, which the browser sends. A piece that arrived already gives the same answer again.
   - At the end: all pieces are there and the sum is the size that was named. Then the film is only a pile of bytes nobody has believed yet: decisions 5 to 9.
3. **The video row exists first, as a draft.** The doctor can write the title while the film goes up. Therefore `source_file_id` may be empty at the start (023000).
4. **Limits per person, as settings:** one upload at a time, `videos.unfinished_per_person` (3) videos that are not sent yet, `videos.uploads_per_month` (20) for a doctor; staff have no monthly limit. Without these one account could fill the disk: 600 pieces an hour are 4.8 GB.

### Making the two versions

5. **ffmpeg 7.1.6 from Debian 13, in a small container of its own that can do nothing else.** NEW service `film-cutter`, image `infra/local/film-cutter/Dockerfile`: Debian 13 (trixie), package `ffmpeg`, one script. It has **no network, no password, no database, no file store**. It sees one shared folder. It runs as an ordinary user, with a read-only system, no extra rights, a limit on memory, processors, processes and time.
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
   - Speed preset: see "Measured".
9. **Every film is an enemy until the end.** Four walls, each with a test:
   - *Before:* only the readers for MP4 and MOV are switched on (`-format_whitelist`), only files may be opened (`-protocol_whitelist file`), only the listed decoders (`-codec_whitelist`: h264, hevc, aac, mp3, amrnb, amrwb, pcm_s16le, pcm_s16be), at most 8.9 million points a picture (`-max_pixels`), at most 8 tracks. The mov reader's options for outside tracks stay off, which is ffmpeg's default ("poses a security risk", ffmpeg-formats). The length is read before anything is cut: over `videos.max_minutes`, or under 5 seconds, ends it.
   - *During:* memory, processors, time (10 minutes and 8 times the length of the film) and the size of each result are limited. Too much of any = `failed`.
   - *After:* the cutter measures its own results with ffprobe. But a cutter that was taken over could lie, so PHP looks too, without ffmpeg: NEW `FilmBoxes` reads the boxes of the MP4 (`ftyp`, then `moov` before `mdat`, nothing unknown, one picture track with `avc1`, at most one sound track, length within 1 second, size under the ceiling). Only then the version is stored and `ready`.
   - *For people:* nobody ever gets the original. There is no route to it: `play()` serves only versions (`ReadPublicVideos::playable()`, lines 167 to 172), and the bucket is stream only (`Bucket.php` lines 40 to 43). The person who approves watches the version, not the original. That is why no virus scanner is needed for films.
10. **The cover:** the doctor chooses a picture, or takes the one the cutter took at one tenth of the film. Both go through `StoreVideoCover`, which draws the picture anew. This work also deletes the old cover and its copies when one is replaced, after the commit.
11. **The original is kept only for a time.** spec/02 keeps it until 90 days after the video was taken off for good. That can mean years, and originals are 10 to 20 times as big as both versions together. Plan: deleted `videos.source_keep_days` (new setting, 90) after the publication. Question 2. What is lost: making a better version later from the original.

### The states and the approval

12. **NEW state `ready`.** See the table "States of a video". It gives the doctor the look at the finished video that FL-55 step 4 promises.
13. **A change of a published video never changes the film.** New title, text, topic or cover of a doctor's video: the old ones stay, the new ones wait in `health_video_changes`, a reviewer approves, one transaction puts them in. A new film is a new video, as on YouTube, which Joy named as the picture (CR-31); the doctor then takes the old one off. Reason: the address, the reports and the numbers of a video belong to one film, and the database holds the files of a published video fast (lines 353 to 356). This departs from FL-55 step 7 for the film only (change request 3). Company videos change at once.
14. **The approval has a checklist.** The reviewer ticks: watched to the end; no wrong or dangerous advice; no promise of a cure; no advertising (question 6); nobody is shown who may not be (question 7); language and topic fit. "Approve" needs every tick, and the server asks for them, not only the page. "Send back" needs a note. The wording is the medical lead's.
15. **Nobody approves themselves.** `NotSelfRule` compares login, phone number and BMDC number. It lives in the Doctors module; WP-23 asks it through a NEW contract in Core, `App\Core\Directory\DoctorIdentityCheck`, bound by the Doctors module. The database keeps its own rule on top. A doctor who may not be booked at this moment can still be approved; the video then shows as soon as the doctor may be booked, and the reviewer's page says so.
16. **The three promises** (decision of this plan, wording for the medical lead and the lawyer): the film and its music are mine or I may use them; every person who can be seen or heard agreed; it is general information, no advice for one person. They are asked for every film again, and the row names film and wording. A company upload asks the same.
17. **Taking off.** A doctor withdraws an own video at once, with a reason. Staff take off any video (a content editor only company videos), with a reason. A doctor may send a video again that staff took off, but it goes through approval, and the reviewer sees in red who took it off and why.
18. **Approval switched off** (`videos.doctor_needs_approval` false): `ready` goes straight to `published`. Such a video can never be made public, because nobody reviewed it (`health_videos_public_check`). The setting's page says so.

### Who sees what

19. **A doctor's video is there only while the doctor may be booked.** The rule is `ListedDoctors` plus one condition it does not have: the login of the doctor must be active. A login that was locked because the phone was stolen does not change `is_bookable` today (`RecomputeBookability.php` lines 51 to 58 do not read `users`), and the privacy read asks for it by name ("a lock"). NEW contract in Core, `App\Core\Directory\VideoDoctors`: `visible()` gives the condition for a query, `named(ids)` gives title, name, BMDC number and photo for a whole page in one read. The Doctors module binds it; without the binding no doctor's video is shown.
    - The same condition stands in the public list, the public page, the site map, the signed-in list and page, and in the question asked for each piece that is played. So a playing video stops too.
    - Whether a locked login should also take the doctor out of the booking list is a question for the owner of WP-11, not decided here.
20. **One class per audience, one rule inside.** `ReadPublicVideos` stays the only reader for guests; its `where publisher_type = 'company'` (line 203) becomes "company, or `VideoDoctors::visible()`". NEW `ReadVideos` for signed-in people: published, day reached, both versions ready, company or visible doctor; not `is_public`. Both build on one shared piece, `Support\ShowableVideo`, so that no condition is written twice. "Published but the doctor is away" is not a state in the table: it is asked each time, and is never wrong because a job did not run.
21. **We count views, not people.** The spec has a column for the person in each watch event. A list of who watched the video about HIV or pregnancy says something about that person's health. Plan: `user_id` stays empty; `viewer_key` is a one-way code of person, video and day, made with a secret key that is new every day and gone after the night's count. It lets us count a person once a day and tells nobody anything later. Question 5; change request 4. "Continue watching" of the phone app lives on the phone.
22. **Numbers.** A view is written when the player asks for the addresses, and "watched to the end" when the player says so. The night job counts each person once per video and day, writes the day to `daily_metrics`, and sets `play_count` to the sum of the days. Not from the events, as spec/02 says: they are deleted after `retention.video_events.days`, and the number would shrink. Seen by the doctor (own videos) and staff; never by patients (CR-31).
23. **Reports.** Seven or eight reasons, a note of at most 500 letters. One open report per person and video (the database), and not again within `videos.report_again_days` (30) after an answer. Staff see one line per video with the number of different people and the reasons; `person_shown` and `unsafe_advice` stand on top and send a notice at once. The doctor hears only that a video was taken off and why, never who reported or how many. Nothing comes off by itself (question 3). A person who closes reports cannot be the doctor of the video.
24. **Public on the website.** The switch belongs to whoever has `admin.web_pages.edit` (content editor and admin; there is no separate publish right for the website, `permission-matrix.php` lines 851 to 853). Off by default, a line in the audit each way, refused without subtitles when somebody speaks, refused for a doctor who said no. Every Action that takes a video out of `published` clears it in the same UPDATE. Subtitles are a WebVTT file: the server reads it and writes a new one with times and plain text only. A video without speech needs a text that says what is seen.

### Cross-cutting

25. **New settings** (every default can be changed by Joy; bounds in brackets): `videos.upload_hours` 48 (1 to 168); `videos.unfinished_per_person` 3 (1 to 20); `videos.uploads_per_month` 20 (1 to 500); `videos.source_keep_days` 90 (7 to 3650); `videos.unused_keep_days` 90 (30 to 3650): after so many days an untouched draft, failed or returned video, and the files of one that was taken off, are deleted; `videos.report_again_days` 30 (0 to 365); `retention.video_reports.years` 2 (1 to 10; spec/02 names the 2 years); limiters `rate_limits.video_upload` [600, 60] and `rate_limits.video_play` [240, 1], both per person, and `rate_limits.video_reports` [10, 60]. Changed: `videos.max_upload_mb` 500 becomes 2,000 (question 1).
    - Fixed in the code, with reason: 8 MB a piece (fits every limit in between), 2 seconds between key pictures (the player jumps by them), 30 pictures a second, 48 kbps sound in the small version, 3 tries, the lists of decision 9.
26. **Files are deleted after the commit, never inside it** (the way of `VideoSample.php` lines 74 to 83), and the row says so afterwards. An original or a taken off video is not deleted while a report on it is open.
27. **When a doctor leaves,** a listener on `DoctorStatusChanged` to `left` takes every published video of that doctor off, with the system as the person and "the doctor has left" as the reason. From then on the 90 days run. This is needed on top of decision 19: without it the files would stay for ever. A night job does the same for any it missed.
28. **Notices** stand in the app only, with general words and never the note (`DoctorNotices.php` lines 13 to 17): `doctor.video_ready`, `doctor.video_failed`, `doctor.video_approved`, `doctor.video_sent_back`, `doctor.video_taken_off`, `staff.video_waiting`, `staff.video_reported`.
29. **Privacy of the patient's request.** Signed-in pages send `no-store`; covers for signed-in people are sent `private`; no title and no search word goes to any other server.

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
| `unpublished` | the uploader and staff, with the reason | doctor, staff, or the system when the doctor left | doctor: `in_review` again; company: `published` again; after `videos.unused_keep_days` the files go and it stays here for good |

A move that is not in this table is refused by the database. The move `processing` to `in_review` of today goes: nothing uses it yet (no code sends a video there; the schema tests that do are changed in the same commit).
