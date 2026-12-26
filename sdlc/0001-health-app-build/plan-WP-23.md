# Plan: WP-23 Health videos (topics, upload by doctors, two versions of each film, approval, reports, player)

- Change id: 0001-health-app-build, WP-23 (reads build-readiness.md section 5; requirements.md FR-EDU-01 to 06 and CR-11, CR-19, CR-31; spec/01 to 06, 08, 09; plan-WP-10.md, the lines WP-23 must carry; plan-WP-11.md; plan-WP-18.md; `app/Modules/Education/README.md`; the repo CLAUDE.md)
- Status: ACCEPTED 24 Dec 2026 (Joy, 24 Dec 2026: "all default, accept plan 12 and 23"). Reviews R1 and R2 are folded in, see the two tables at the end. The answers stand as CR-38 to CR-40, the changes to the spec as CR-41 in requirements.md. The build starts when WP-10 and WP-11 are on `main`.
- Corrected 25 Dec 2026 after the privacy reading of the props (`review-W23A-PROPS.md`, rulings of the lead): decisions 31 to 35 are new, and the lines they change name them.
- Code read: branch `wp/12-r4-join` at e73b3c96. Paths below are under `apps/server` unless they begin with another folder. Line numbers are of that commit.
- Branch for the build: `wp/23-videos`, cut from `main` after WP-10 and WP-11 are merged (both are named as needed: WP-11 in build-readiness.md line 113, WP-10 because the player, the play route and the public list are its work).
- Size: build-readiness says M. It is **L**, also after the cuts of review R1: 5 migrations, 5 new tables, 1 new small container, 3 surfaces.
- **Two pull requests.** **23a, making a video:** topics, upload, the two versions, the doctor's pages, the subtitles, the company's upload, the approval. **23b, watching a video:** the pages for signed-in patients, doctors' videos on the public website, reports, numbers, clean-up, data rights. 23a shows no new video to any patient, so it can be merged alone.

## What you get at the end (plain words)

**For a doctor.** "My videos" in the doctor console. The doctor picks a film from the phone or computer, gives it a title, a topic, a language and a short text. The film goes up in small pieces. If the internet breaks, it goes on from where it stopped. If the page was closed, the doctor has to choose the same film once more; only the missing part is sent then. The page then says "we are preparing your video". Our server makes two versions: a clear one and a small one for people with little data. The doctor watches the result, ticks three promises (it is my own work; everybody in it agreed; it is general information) and presses "Send for approval".

**For the medical lead and the admin.** A list "Waiting for approval", oldest first. They watch the video, see the doctor's name, BMDC number and whether the registration is in date, go through a short checklist, and press "Approve" or "Send back" with a reason. Nobody can approve a video of their own. The doctor gets a message.

**Changing a video.** While a doctor's video waits for approval or can be seen by patients, nothing in it can be changed: not the title, not the text, not the picture, not the subtitles, not the film. The doctor takes it off, changes it and sends it again. Until it is approved again, patients do not see it.

**For the company.** An admin, the medical lead or a content editor uploads a company video in the same way. It needs no approval: **it goes live by itself as soon as both versions are ready, without a second person having watched it.** Whoever uploads it should watch it at once.

**For a patient.** "Health videos" after signing in: pictures with the length, the title, the topic and who made it, a search and a topic filter, laid out like the public page you already saw. The same player, with the choice "less data" or "clear". Under every video stand the publisher and the line "General information, not personal medical advice". A button "Report this video". A button "Book this doctor" once booking exists.

**On the public website.** A content editor can switch single videos to "everybody may watch", as you decided (CR-19, CR-31). Doctors' videos can be public too, and only while that doctor may be booked.

**What happens by itself.**
- A doctor is suspended, hidden or leaves, or the registration runs out: all videos of that doctor disappear at once, for everybody. They come back when it is put right, but not after the doctor has left.
- The place, the phone model and the time stored inside a phone film are removed. Nobody can ever download the original.
- A report reaches the staff at once. A report never takes a video off by itself, so nobody can silence a doctor with it.
- Views are counted for the doctor and the staff. Patients see no view numbers, no likes and no comments, as you decided.

**What you do not get here:** live streaming, videos in the phone apps (they come with the apps), subtitles written by a computer, a list of "videos you watched".

**One number needs your eye.** Today a film may have 500 MB and 15 minutes. These two do not fit together: a film of 15 minutes from an ordinary Android phone has about 1,900 MB. Answered: 2,000 MB (CR-38).

## Requirements and layers

| Requirement (requirements.md) | What of it is built here |
|---|---|
| FR-EDU-01 (line 255) | the patient area on the web: topics, language, search, low-data version |
| FR-EDU-02 (line 256) | upload, details, sending, withdrawal by the doctor, in the console; a change means: take it off, change it, send it again (decision 13) |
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
| The phone screens PA-105 to 108 with "continue watching" (kept on the phone, never on our server), and DA-58, DA-59 | WP-31 (patient app), WP-35 (doctor app). The patient's API is built here (Routes). **The doctor's API (spec/05 lines 417 to 421, with the upload in pieces) belongs to WP-35,** its only user; the Actions it calls are built here |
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
| A published video keeps its files | `health_video_renditions_guard`, lines 327 to 363 | "the old version stays live while a new one is checked" (FL-55 step 7) cannot be done by changing the row. In every other state the guard returns at once (lines 341 to 343), so today a version may be exchanged while a reviewer watches it: closed in 023000 |
| The switch `is_public` and its rule | `2026_12_22_010010_add_health_videos_is_public.php` lines 21 to 27 | public only when published, and a doctor's video only when reviewed |
| The one rule of who sees a public video | `app/Modules/Education/Actions/ReadPublicVideos.php` lines 197 to 225; line 203 lets only company videos through; line 268 prints the company as publisher | this one place is widened, no second query is written |
| Playing in pieces | `app/Core/Files/FileStore.php` `playLink()` line 381, `play()` line 429, 1 MB a piece line 63 | the rule is asked again for every piece, so a video that is taken off stops within seconds |
| Storing a file the server made | `FileStore::storeGenerated()` line 179; a random id for videos and public pictures, lines 560 to 562 | used for the pieces, the film and the versions |
| Storing an upload | `FileStore::store()` line 96: picture, PDF and sound types only; `ContentType::sniff()` takes a phone film for `audio/mp4` (`app/Core/Files/ContentType.php` line 79) | not usable for films; films get a check of their own |
| Request size | `infra/local/php/php.ini` lines 3 and 4: 64 MB | a film must come in pieces |
| Covers | `Actions/StoreVideoCover.php`; it writes the new cover into the video at once (line 50); the old files stay when a cover is replaced (its class comment) | it is changed so that it only stores the files and gives the id back; the caller decides (decision 10) |
| The player | `resources/js/kit/media/video-player.tsx`; it already takes `captions` | used unchanged on the new pages |
| The queues | `app/Core/Queues/QueueName.php` lines 17 to 21: `default`, `maintenance`, `reports`; `config/horizon.php` lines 200 to 243 | there is no queue for films; the worker of `reports` with its own connection (`config/queue.php` lines 78 to 85) is the pattern |
| The server image | `infra/local/php/Dockerfile` lines 3 to 12 | no ffmpeg in it. "Versions are pinned; change them only through a CR" (line 2) |
| Who may do what | `database/data/permission-matrix.php` lines 813 to 816 and 1057 to 1105 | the nine keys exist and are seeded; none is new |
| The seven settings `videos.*` | `database/data/settings-catalogue.php` lines 1925 to 1981 | exist; new ones are added beside them |
| "This doctor may be seen now" | `app/Modules/Doctors/Support/ListedDoctors.php` `rule()`: bookable, the registration still in date today, and (repair on `wp/11-r3-proof`, read at fcf10bc3) the login of the doctor active | the one rule for doctors' videos; no second one is written |
| What makes a doctor bookable | `app/Modules/Doctors/Actions/Review/RecomputeBookability.php` line 52: approved, not hidden, not erased, and what follows there | suspended, hidden and left doctors fall out by themselves |
| "Nobody decides about themselves" | `app/Modules/Doctors/Support/NotSelfRule.php` lines 29 to 43: same login, same phone number, same BMDC number | stronger than the database rule "reviewer is not the uploader"; used here |
| Notices | `app/Core/Notify/Notifier.php` line 47; `app/Modules/Doctors/Support/ReviewerNotices.php` lines 28 to 40 (one notice to each person who may decide) | the pattern for "a video waits" |
| The map of personal data | `database/data/person-data-map.php` lines 146 and 147: two rows wait for WP-23 (`implemented` false). Lines 168 and 169 are the list of people who only acted (who reviewed, who uploaded), nothing waits there | the two rows are closed in 23b; the new tables of 23a point at `users` and get their rows in 23a, or `PersonDataMapTest` fails (lines 7 to 9) |
| The link "Sign in to see all health videos" | `app/Modules/Web/Support/SiteLinks.php` line 31 (`app.videos.index`); pending in `tests/Feature/Web/SiteLinksTest.php` line 22 | appears when the route exists |
| Sample videos | `database/sample/VideoSample.php`: 14 public in Bangla, 3 public in English, 2 that must not show; no person, no sound (its class comment) | a sample doctor's video is added |
| Privacy read of the public pages | `H:/WORK/AZMION/wp10-scratch/site-videos-privacy.md`: clear for company videos only | a doctor's video needs a new read (Order of work, step 23b-3) |
| Free room of the file store | nothing asks it today: `app/Core/Health/Checks/StorageCheck.php` only writes and reads one small file. Garage itself reports it at `/metrics` as `garage_local_disk_avail{volume="data"}` | read by the new `FreeRoom` (decision 4) |
| What PHP can see | `infra/local/compose.yaml` lines 13 and 14 mount the whole server folder, with its `.env`, into Horizon; `infra/local/php/Dockerfile` has no `USER` line, so PHP runs as root | PHP must never open a path that the cutter could have exchanged (decision 6) |
| No virus scanner | none in `infra/local/compose.yaml` | see decision 9: no original is ever given to a person, so none is needed for films |

## Database first

Migration names are `2026_12_2x_0230xx`, dated after the newest file on `main` on the day of the build (today the newest is `2026_12_24_010020`). Every migration has a way back that is run with data in the tables.

### What exists and stays

`health_video_topics`, `health_video_renditions`, `health_video_events` keep their columns. All indexes of `001800` stay (lines 140 to 154, 178, 203 to 210, 226) and so does `health_videos_public_index`.

### What is added

**023000, the states (23a).** `health_videos_guard()` is written new; the table keeps its rows.
- NEW state `ready`: both versions exist and the doctor has not sent the video yet. The CHECK list `health_videos_status_check` gets the word.
- `source_file_id` may be empty while the status is `draft`, `processing` or `failed` (CHECK `health_videos_source_check`). Two moves only: in `processing` once from empty to the film; and to empty in the UPDATE that moves the video to `draft`.
- **"Another film" sets the old one free.** `ChooseAnotherFilm` moves the video (`ready`, `rejected`, `unpublished` or `failed`) to `draft`, and the same transaction empties `source_file_id`, `duration_seconds`, `cover_file_id` and `caption_file_id` (the subtitles and the picture of another film must not stay) and then removes the two rows of the versions (they are locked until the video has left `ready`). The guard refuses the move to `draft` while one of the four columns still holds a value. The files themselves go after the commit (decision 26). Title, text, topic and language stay. If the new film never arrives, the video is an ordinary draft, and the doctor reads "no film yet". The page says before: "the old film is deleted now".
- **`in_review` is entered from `ready` only.** The moves `processing` to `in_review` and `unpublished` to `in_review` go. A video that was sent back or taken off goes to `ready` (same film) or `draft` (new film) first.
- **The review fields.** Today leaving `in_review` always needs `reviewed_by` and a fresh `reviewed_at` (`001800` lines 290 to 294). New: they are asked for only on the way to `published` and `rejected`. On the way to `ready`, `draft` and `processing` the same UPDATE empties them; without that the database refuses.
- **What somebody approves or watches does not move.** While a doctor's video is `in_review` or `published`, the guard refuses a change of `title`, `description`, `topic_id`, `language`, `cover_file_id`, `caption_file_id` and `has_speech`. `health_video_renditions_guard()` is written new too: a change of `file_id`, a move out of `ready` and a DELETE are refused while the video is `ready`, `in_review` or `published` (today only `published`).
- NEW columns on `health_videos`:

| Column | Why |
|---|---|
| `fail_code text NULL`, CHECK in a fixed list, and set exactly when the status is `failed` | the doctor reads a reason in plain words, not an error of a machine |
| `has_speech boolean NOT NULL DEFAULT true` | WP-10's line (e). The migration first sets it to false on the sample videos, which have no sound |
| `caption_file_id uuid NULL` with foreign key and index | the subtitles |
| `public_allowed boolean NOT NULL DEFAULT false` | the doctor's yes or no to the public website; it may be changed at any time (decision 24) |
| `source_removed_at`, `files_removed_at timestamptz(6) NULL` | when the original, and when everything, was deleted. CHECK: `files_removed_at` only in `rejected` and `unpublished`; once it is set the video can never leave that state |
| `person_shown_at timestamptz(6) NULL` (31) | when staff said "a person is shown who may not be shown". CHECK: only in `rejected` and `unpublished`; written once, never emptied, and from then on the video never leaves its state |
| `person_shown_reason text NULL` (31) | the reason when it was said after "send back" or "take off"; 5 to 500 characters, only together with the mark |

- CHECKs on the switch: `NOT is_public OR NOT has_speech OR caption_file_id IS NOT NULL`, and `NOT is_public OR publisher_type = 'company' OR public_allowed`.
- **A review counts for one film only.** Entering `draft`, `processing` or `ready` is refused while `reviewed_at` or `reviewed_by` still holds a value. So a published doctor's video with `reviewed_at` was reviewed with exactly this film, and the old warning in the module's README ("`reviewed_at` may be left from an older round") is closed by the database, not by care.
- **Taken off or sent back means: a person looks again.** From `ready` to `published` (approval switched off) is refused when the newest review of the video is `sent_back`, or when somebody else than the uploader took it off and there is **no** `approved` review after that moment. A video that never had a review is the case to watch: a comparison with nothing gives NULL and would let it through. So the guard is written with `NOT EXISTS (an approved review with decided_at > unpublished_at)`, and with `IS DISTINCT FROM` for the person. `unpublished_by` and `unpublished_at` therefore stay on the row until the next publication. (The part that reads `health_video_reviews` comes with 023020.)
- Each name of a topic stands once, in Bangla and in English: two unique indexes on the name in small letters, without spaces and in the normal form of its letters (fresh walk, 26 Dec: two topics with one name cannot be told apart in any list).
- `RowVersion::guard('health_videos')` and the same for topics, so that a save from an old page is refused (`app/Core/Database/RowVersion.php`). The guard names its columns. Left out are `play_count`, `public_allowed` and `is_public`: a nightly count, or a doctor's yes or no to the website, changes nothing a reviewer has watched and must not refuse the answer.

**023010, the upload (23a).**
- `health_video_uploads`: `video_id` (foreign key, emptied when the video is deleted; the upload has ended before, by a CHECK; `EndOldUploadsJob` deletes the row when its month in Dhaka is over), `user_id`, `size_bytes`, `piece_bytes`, `pieces`, `status` (`open`, `complete`, `used`, `ended`), `expires_at`. One open upload per video (partial UNIQUE). CHECK `pieces = ceil(size_bytes / piece_bytes)`.
- `health_video_upload_pieces`: `upload_id` (cascade), `number`, `file_id` (UNIQUE, foreign key), `size_bytes`, `sha256 bytea`. Primary key (`upload_id`, `number`), so the same piece sent twice is one piece.
- `health_video_runs`: one row per run (making the two versions of one film, up to three tries): `video_id`, `status` (`waiting`, `fetching`, `cutting`, `checking`, `done`, `failed`), `tries`, `started_at`, `ended_at`, `ended_by` (empty, or the member of staff who gave up), `fail_code`, `seconds`. One unfinished run per video (partial UNIQUE), and **one active run in the whole table**: UNIQUE index on a constant, `((true)) WHERE status IN ('fetching','cutting','checking')`. A restart of the server continues from this row (decision 7).

**023020, the approval (23a).**
- `health_video_statements` (never changed, never deleted): `video_id`, `user_id`, `source_file_id`, `wording_version`, `accepted_at`. What the doctor promised, for which film. UNIQUE (`video_id`, `source_file_id`, `wording_version`). One thing is written later, once and for good: `taken_off_at`, when staff take this film off.
- `health_video_reviews` (never changed, never deleted): `video_id`, `row_version` (the version of the page the reviewer saw), `source_file_id`, `reviewer_id`, `decision` (`approved`, `sent_back`), `checks jsonb`, `note`, `decided_at`. Today the row of the video keeps only the last answer; here every round stays. CHECK: a note is needed to send back; all checks true to approve.
- Both tables have one door for a DELETE, as other frozen tables have it (`app/Core/README.md` line 231): only while `dorodi.sample_reset` is on, and only rows of a video with `is_sample`. Without it `VideoSample::remove()` (line 68) would be refused as soon as there is a sample doctor's video.

**023100, reports (23b).** The CHECK of `health_video_reports.reason` gets three words more: `person_shown` (somebody is shown who did not agree), `copyright`, `advertising`. The indexes stay.

**023110, daily numbers (23b).** NEW partial index on `daily_metrics (dimension) WHERE metric = 'video_plays'` (the table: `2026_12_14_001400_create_admin_tables.php` lines 218 to 226).

The new settings (decision 25) are rows of the catalogue and need no migration.

### The real queries and the index that serves each (each gets an `IndexUseTest` case)

| Query | Index |
|---|---|
| Patient list: published, one language, all topics, newest first, a page | NEW `health_videos_list_index (language, published_at DESC, id DESC) WHERE status = 'published'` (023000). The old one begins with status and topic, so without a topic it would have to sort |
| The same with one topic | `health_videos_status_topic_language_published_index` (line 141) |
| Search in titles | `health_videos_title_trgm_index` (line 148), in the normal form of `ReadPublicVideos` line 71. That line wraps the column in `normalize(...)`, which a plain index on `title` cannot serve: NEW index on the expression `normalize(title, NFC)`, and the old one goes |
| Public list, with doctors now | `health_videos_public_index`, and the primary key of `doctors` for each doctor of the page |
| My videos | `health_videos_doctor_created_index` (line 144) |
| Waiting for approval, oldest first | `health_videos_review_queue_index` (line 146) |
| Library of the staff: filter by status, publisher, topic, language, newest first | NEW `health_videos_library_index (created_at DESC, id DESC)`; the filters read along it, and the table holds thousands of rows, not millions |
| Reports, most serious first, one line per video | `health_video_reports_status_created_index` (line 206), only open ones are read |
| Has this person an open report on this video | `health_video_reports_one_open_unique` (line 203) |
| Reports that are older than the 2 years (clean-up) | none of its own: a few rows a day, read once a night along `health_video_reports_status_created_index` |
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
| What breaks | nothing | **the disk and the traffic of one server.** Way out: the file store moves to a disk of its own; a cache in front for public videos | **sending every piece through PHP.** At 100 times that is about 60 pieces a second as the average of a whole day; an evening has several times that, so this wall comes earlier than the average says. Way out, named in spec/01 line 412: a delivery network in front, with the same signed addresses |

The database is not what breaks. The lists read one page along an index at every size.

## Decisions taken in this plan (each with its reason and source)

### The upload

1. **The film goes through our own server, in pieces of 8 MB.** The browser cuts the file and sends one piece per request; each piece is stored as a file in the bucket `staging` with `FileStore::storeGenerated()` (`ObjectPath::staging()`, line 78). After a break the page asks which pieces have arrived and sends the rest, also on another day, within `videos.upload_hours` (new setting, 48). A browser cannot open the film again by itself after the page was closed: the doctor chooses it again, and the page says so. The server gives back the size and the SHA-256 of each piece that has arrived; the page compares them with the chosen file and says "this is another film" when they differ. **"Cancel" throws the film away, on the server too** (second walk, 26 Dec): it was the wrong one, so another film is taken at once and the other videos of this person are not held up. When a part has arrived a question comes first. Whoever wants to go on later closes the page instead. A stop the server did not hear of is said again before the next film opens. It counts for its month as before, **except when nothing had arrived** (4). Reasons: PHP takes at most 64 MB a request (`php.ini` lines 3, 4); a mobile line loses one piece and not the whole film; Joy accepted "through our own server" for health records (CR-34).
   - **The server decides whether "Cancel" needs the question** (third walk, 27 Dec). A second tab may have sent a lot of the same film, and this page does not know it. So the stop carries what the page believes to be there, and the piece it is sending. When more is there, the server throws nothing away and answers `more_has_arrived` with the number; then the page asks. A yes to that question is final and covers the whole film: the other tab goes on sending while somebody reads, and with the exact number the question came again after every piece (own walk, 27 Dec). The upload row is ended first and the pieces are counted after it: a piece that is being written waits at that row and is refused, one that was faster is counted. Whoever was sending in the other tab reads `upload_stopped` ("This upload was cancelled"), not that the time is over. Each piece names the size of the film it is cut from (`Film-Size`), so a tab that goes on sending puts nothing into the next film of another tab.
   - **Bytes of a colleague are nobody else's to throw away.** The page knows whose upload it is (`uploaded.isOwn`). For the film of a colleague no question comes, the three statements stand on the page (whoever ticks them takes the upload over), and a stop that is refused says that the film of the colleague goes on.
   - **A refusal names the video that is in the way.** `upload_running` for another video carries its title and its address, and the page leads there. The title goes only to the person who is sending that film; it is written into no log.
   - Other ways looked at: (a) a direct signed address to the file store, as spec/05 1.9 says: Garage can do it (its S3 page lists all multipart calls and signed addresses as implemented), but it opens the store to the internet and no check of ours stands in front; (b) the tus protocol: one more library on both sides for what two routes do.
   - Price: a PHP worker is held while a piece arrives. The web server in front must take in the whole request first (deploy work) and cap this route at 9 MB. Every stored and every deleted piece writes one audit row (`FileStore.php` lines 478 and 613): 500 rows for the largest film. The deviation from spec/05 1.9 is change request 1.
    - **A film on its way does not keep a page signed in for ever** (ruling of the lead, 25 Dec). A piece counts as activity only while somebody has touched the page in the last 60 minutes (`resources/js/lib/page-activity.ts`); after that it carries `X-Dorodi-Poll`, for the server and for the clock of the page alike. When that clock has run out the page asks `POST /session/keepalive`, with the same header: the server ends the session with this question, or says how many seconds are left because another tab was used. At the end the upload stops; after signing in again it goes on with the pieces that are there.
    - **"Create" pressed again after a lost answer** sends the same `Idempotency-Key`: one video. The kept answer is an empty 303 without an address, so the page goes to the list by itself.
2. **What is checked at which moment.**
   - Before the first byte: the size the browser names, against `videos.max_upload_mb`; the free places of this person (decision 4).
   - The first piece: it must begin like an MP4 or MOV film. A film of an old phone in 3GP is refused with words of its own: such files usually hold a kind of picture (H.263, MPEG-4 part 2) that the cutter does not open (decision 9). NEW `App\Core\Files\FilmType::sniff()` reads the `ftyp` box; the shared `ContentType` stays as it is, because it answers `audio/mp4` for the same bytes and the vault depends on that.
   - Every piece: its exact size (all but the last have 8 MB) and its SHA-256, which the browser sends. A piece that arrived already gives the same answer again. When the same piece comes twice at the same moment, both store a file and one loses at the primary key; its file is deleted.
   - At the end: all pieces are there and the sum is the size that was named. Then the film is only a pile of bytes nobody has believed yet: decisions 5 to 9.
3. **The video row exists first, as a draft.** The doctor can write the title while the film goes up. Therefore `source_file_id` may be empty at the start (023000).
4. **Limits, as settings.**
   - Per person: one upload at a time, `videos.unfinished_per_person` (3) videos that are not sent yet. This holds for doctors **and staff**. `videos.uploads_per_month` (20) for a doctor; staff have no monthly number. An upload counts for its month also when it came to nothing or its video was deleted, and the question before "Cancel" says so to a doctor. **One exception** (ruling of the lead, 27 Dec): an upload that is cancelled while NOTHING has arrived is removed altogether and does not count, as with a first piece that is no film (`TakePiece::assertFilm()`). Reason: it is a wrong press in the first second, it has cost no room, and without the exception each one took one of the 20 films without a word. It opens no way around the limit: the number is there to keep the disk from filling, and nothing was written to it. Without these one account could fill the disk: 600 pieces an hour are 4.8 GB. The company's list says it before the form is opened, with words of its own: its videos are never "sent", they are finished when their film is ready (fresh walk, 26 Dec).
   - **For everybody: a floor of free room.** `videos.min_free_gb` (50). An upload is opened, and a run is started, only when the free room, less what open uploads may still bring, less three times the size of this film (pieces, original and the film in the folder lie there together for a short time), stays above the floor. The question and the opening stand under one advisory lock, so two uploads of the same moment see each other. Otherwise 503 `storage_low`: "We cannot take new films at the moment. Please try again later. Your text is saved." **Every piece asks too** (`PUT`), but only whether the free room itself is above the floor: something else, a backup for example, may fill the disk after the upload was opened. Below the floor the upload waits: 503 `storage_low`, "Your film waits. It goes on by itself in a while." (34) The page tries again every minute; the pieces that arrived stay, and the end of the upload (48 hours) is moved on by the time it waited. The health page is red below the floor and yellow below twice the floor. Reason: 100 doctors with three unfinished films of 2,000 MB hold 600 GB and break no limit per person, and prescriptions lie in the same store.
   - **How the free room is read.** NEW `App\Core\Files\FreeRoom` reads the line `garage_local_disk_avail{volume="data"}` from Garage's page `/metrics` (port 3903), and `disk_free_space()` of the folder for films (decision 6); the smaller one counts. Tried on 24 Dec 2026 from the app container: 123 KB, 118 ms, the number is there. The answer is kept 60 seconds.
   - **With which right.** Garage has a token of its own for that page, `metrics_token` (environment `GARAGE_METRICS_TOKEN`), which opens nothing else; its configuration page says so (garagehq.deuxfleurs.fr, reference manual, "Configuration", read 24 Dec 2026). PHP gets this one. The admin token stays with the `garage` service alone. Today the page answers everybody inside the network without a token; WP-23 sets the token and `metrics_require_token = true` in `garage.toml`.
   - **When the room cannot be read** (no answer, or no such line): films are refused with the same words. Prescriptions and all other files never ask this question.

### Making the two versions

5. **ffmpeg 7.1.6 from Debian 13, in a small container of its own that can do nothing else.** NEW service `film-cutter`, image `infra/local/film-cutter/Dockerfile`: Debian 13 (trixie), package `ffmpeg`, one script. It has **no network, no password, no database, no file store**. It sees three folders (decision 6). ffmpeg runs in it as an ordinary user without any rights; the script that starts ffmpeg is another user. The system is read-only, limits on memory (2.5 GB, results included), processors (2, at the lowest share), processes (64) and time.
   - Why at all: spec/03 already asks for it (threat T58, line 478: "transcode in the isolated media worker, only renditions are served").
   - Why not in the PHP image: ffmpeg reads hostile files in C, and errors that let a file take over the program are found every year (ffmpeg.org/security.html lists several for each release of 2026). In the PHP worker such a file would sit beside the keys of the database and of all health files.
   - Why Debian's package and not the newest 9.1 (20 Nov 2026): Debian ships 7.1.6 through its security channel, and ffmpeg.org lists 7.1.6 as released on 1 Dec 2026. We get repairs by building the image again. Debian's tracker still shows many open smaller findings for it (the reviewer counted about 77 on 24 Dec 2026), which is one more reason for the locked container and against trusting the program. Building the image again every month is a line for WP-25.
   - Licence: Debian's build is under the GPL (version 2 or later), because it holds libx264 and libx265. We run it as a program of its own on our server and give it to nobody, so our code is not touched. It must never be packed into the phone apps. H.264 is patented in some countries; videos that are free to watch are the harmless case as far as we know, but nobody here is a lawyer: question for the lawyer, does not hold the build.
   - A change of the pinned images is change request 2 ("change them only through a CR", Dockerfile line 2).
6. **How PHP and the cutter talk: three folders, one film.** There is never more than one film in them. That is held by the table (one active run, 023010), not by a look into the folder.
   - `in`: written by PHP, mounted **read-only** for the cutter. PHP lays down `film`, `order` (number of the run, height and kbps of each version) and at last the empty file `go`. The cutter accepts only digits in `order` and builds every command itself.
   - `out`: written by the cutter. It is a volume **of a fixed size in memory** (tmpfs, 1 GB), so a cutter gone mad fills neither the disk of the database nor that of the file store. Only ffmpeg's user writes here. The names are fixed: `standard.mp4`, `low.mp4`, `cover.jpg`. The number of names is limited too (`nr_inodes`). What lies there counts as memory of the cutter, therefore 2.5 GB. `ulimit -f` stops a single file that grows past its ceiling.
   - `signs`: a small folder in memory that **only the script can write**, not ffmpeg: `idle` (nothing to do), `started`, `done`, `failed`, `lost`. Each sign holds the number of the run and of the try; PHP ignores a sign of any other. `idle` is written again and again as long as there is no `go`.
   - **Two users.** The script is the first process of the container and keeps three rights only (change the user, change the group, end a process). It starts ffmpeg as the other user, which has none. Before it writes a sign, it ends every process of that user; then it writes, and it always ends itself after a film. Tried on 24 Dec 2026 (`p23/twousers.sh`, `p23/twousers.log`): the worker can write a result, cannot write or remove a sign, cannot end the script, has no rights at all; a process it had left behind was gone after the script had cleared up.
   - A NEW rule between settings, `VersionsFitTheFolder`, refuses values of `videos.max_minutes`, `videos.standard_max_height` and `videos.low_data_kbps` whose two versions would not fit into 1 GB (15 minutes at 720 need about 330 MB; about 45 minutes fit).
   - **PHP trusts no name in `out`.** It takes each result exactly once: opened without following a link and without waiting (`dd iflag=nofollow,nonblock`, because PHP's own `fopen` can do neither), at most one byte more than the ceiling, into a private folder that no other container sees. It looks at the kind first (`lstat`: only a plain file). **The copy is checked, and the copy is stored.** What the cutter does to the original name afterwards changes nothing.
   - The cutter ends after each film and Docker starts it fresh, so nothing of one film is in its memory at the next. The service has `restart: unless-stopped`. Docker counts a start as successful only after 10 seconds (docs.docker.com, "Start containers automatically", read 24 Dec 2026), so the script stays alive at least 12 seconds before it ends.
7. **Nothing waits for hours, and nothing hangs for ever.** No PHP worker stands beside a running ffmpeg.
   - **When our side lost the work three times** (`cutter_lost`) the film is good and only staff can start it again. The doctor reads that nothing is to be done and that nothing has to be sent again; the library of the staff marks the row (fresh walk, 26 Dec).
   - `StartFilmRunsJob` (every minute): takes the oldest waiting run **when the table has no active one** (the partial UNIQUE index refuses a second one even when two jobs ask at the same moment) and `idle` stands in `signs`; asks the free room (decision 4).
   - `FetchFilmJob` (queue `media`): puts the pieces together, checks the size, **stores the film as the original, before the cutter has seen it,** and sets `source_file_id`. Then it lays down `film`, `order`, `go`, and deletes the pieces. A second try fetches the stored original.
   - `CollectFilmJob` (queue `media`), sent when `done` stands there: takes and checks the results (decisions 6 and 9), stores the two versions and the cover, moves the state, and calls `EndFilmRun`.
   - **One way out for every end.** `EndFilmRun` is the only code that ends a run, whatever happened: done, refused, time is up, "Give up", cutter lost. It writes the end into the row of the run (or `waiting` for another try), then empties `in`, `out` and `signs`, then the next film may start. It can be done twice: when a worker is killed in the middle, `StartFilmRunsJob` finds folders that belong to no active run and empties them first. Emptying follows no link and removes at most 1,000 names; if more are there, the health page is red.
   - **The end of a run, exactly:**

     | What happened | Who sees it | What follows |
     |---|---|---|
     | the film is refused (no film, too long, damaged, a kind we do not take) | the cutter writes `failed` with a word from a fixed list | final: `failed` |
     | time is up, a result is too big, memory is up | the cutter (exit 124, 153, 137) writes `failed` | final: `failed`. The same film would do it again. 137 can also mean that the whole server was short of memory; staff read "memory was not enough, it may have been the server" beside "Try again" |
     | PHP refuses a result | `CollectFilmJob` | final: `failed` |
     | the cutter itself was lost (restart of the server, release, crash) | it writes `started` when it begins. When it starts and finds `started` without an end, it writes `lost` and touches nothing else. Or: `StartFilmRunsJob` finds a run in `cutting` without any result 5 minutes after its time limit | `tries` goes up by one, the run waits again. After three tries `failed` |
     | staff press "Give up" | PHP removes `go`; the cutter looks for it every 5 seconds, stops and ends. PHP waits for `idle`, at most 60 seconds, and then ends the run without it | final: `failed`, with the name in `ended_by`. The next film starts only when `idle` is there |
     | everything went well, but staff marked this very film meanwhile or before (18) | `EndFilmRun::done()` | final: `failed` with `film_closed`; no "Try again" |

   - **The health page is red** when a run has waited for 10 minutes, none is active and no `idle` was seen: then the cutter itself is ill.
   - **Staff see a stuck film** in the library, with how long it has been cut and which try it is, and have two buttons: "Try again" (a failed or lost film, from the stored original) and "Give up".
   - NEW queue `media` with one worker, its own connection `redis-media` (at most 900 seconds a job, `retry_after` 960) and its own supervisor, as `reports` has it (`config/queue.php` lines 78 to 85). `tests/Architecture/QueuesTest.php` holds this.
   - After a crash, a restart or a release the row in `health_video_runs` is still there, and the next minute goes on.
8. **What the two versions are** (plan-WP-10 line (a), exact): MP4, H.264 High, `yuv420p`, a key picture every 2 seconds **of time** (`-force_key_frames`, not a number of pictures: 60 pictures are 2.4 seconds in a film with 25 a second), AAC-LC sound or none, the index in front. Clear: the short side at most `videos.standard_max_height`, at most the kbps of the ladder in `LowDataBelowStandard` (720 gives 2,500, sound included). Small: short side 360, `videos.low_data_kbps` (300) in all, 48 of it for one sound track. At most 30 pictures a second. Never made larger than the film. A film held upright stays upright. A film with bright "HDR" colours is brought to normal colours, or it looks grey on most phones. What such a film says about its light (the screen it was made on, the brightest point, the room) is read for that and then dropped, in every film: ffmpeg would write it into boxes of the result, and the check of the result refuses a box it does not know.
   - `-map_metadata -1 -map_chapters -1 -sn -dn` and one picture and one sound track only: place, phone model, time, subtitles and data tracks are gone. This answers point 2 of the privacy read.
   - **ffmpeg is told less than the ceiling,** because its numbers are an aim and not a wall: sound included, the clear version is ordered with 2,250 kbps for the picture and 96 for the sound (ceiling 2,500) and the small one with 225 and 48 (ceiling 300); at other heights the ceiling less 6 percent, less the sound. The ceiling PHP checks: seconds times kbps, plus 5 percent, plus a fixed 500 KB for very short films (see "Measured").
   - Speed preset `veryfast`, two threads (see "Measured").
9. **Every film is an enemy until the end.** Four walls, each with a test:
   - *Before:* only the readers for MP4 and MOV are switched on (`-format_whitelist`), only files may be opened (`-protocol_whitelist file`), only the listed decoders (`-codec_whitelist`: h264, hevc, aac, mp3, amrnb, amrwb, pcm_s16le, pcm_s16be), at most 8.9 million points a picture (`-max_pixels`), at most 8 tracks (`-max_streams 8`, which refuses instead of counting afterwards). The mov reader's options for outside tracks stay off, which is ffmpeg's default ("poses a security risk", ffmpeg-formats). The length is read before anything is cut: over `videos.max_minutes`, or under 5 seconds, ends it.
   - *During:* memory, processors, time (10 minutes and 8 times the length of the film) and the size of each result are limited. Too much of any = `failed`, at once and for good (decision 7).
   - *After:* the cutter measures its own results with ffprobe. But a cutter that was taken over could lie, so PHP looks too, without ffmpeg, at its own copy (decision 6): NEW `FilmBoxes` reads the boxes of the MP4 (`ftyp`, then `moov` before `mdat`, nothing unknown, one picture track with `avc1`, at most one sound track, length within 1 second, size under the ceiling, the long side at most three times the short one, the level of H.264 no higher than these sides need). A form it did not expect is a refusal too, never an error that is tried again. Only then the version is stored and `ready`.
   - *For people:* nobody ever gets the original. There is no route to it: `play()` serves only versions (`ReadPublicVideos::playable()`, lines 167 to 172), and the bucket is stream only (`Bucket.php` lines 40 to 43). The person who approves watches the version, not the original. That is why no virus scanner is needed for films.
10. **The cover:** the doctor chooses a picture, or takes the one the cutter took at one tenth of the film (a doctor with a phone has no picture at hand). Both go through `StoreVideoCover`, which draws the picture anew. It is changed: it stores the files and gives the id back, and no longer writes into the video (line 50 today). The Action that called it puts the id in, only in a state where the video may be changed, and deletes the old cover and its copies after the commit.
11. **The original is kept only for a time.** spec/02 keeps it until 90 days after the video was taken off for good. That can mean years, and an original is about 6 times as big as both versions together (measured clip: 17,127 kbps against 2,533 and 309), more for a 4K film. Plan: deleted `videos.source_keep_days` (new setting, 90) after the publication. Question 1. What is lost: making a better version later from the original.

### The states and the approval

12. **NEW state `ready`.** See the table "States of a video". It gives the doctor the look at the finished video that FL-55 step 4 promises.
    - What the reviewer wrote, and why staff took a video off, stays on the doctor's page until the video is sent again, also after "save and open it again": that is when it is needed (fresh walk, 26 Dec).
13. **A video of a doctor cannot be changed while it is `in_review` or `published`** (ruling of the lead on review R1, H1). Title, text, topic, language, cover, subtitles or film: the doctor takes it off, changes it, and sends it again. Every route that changes something answers 409 `video_is_live` (or `video_in_review`), and the database refuses it too (023000). Reason: patients see only what a person has approved, and with one door there is no second one to forget (subtitles had been forgotten). A new film is best a new video, as on YouTube, which Joy named as the picture (CR-31): address, reports and numbers belong to one film.
    - **Price:** the video is away until it is approved again. No requirement asks for more: FR-EDU-02 (requirements.md line 256) names publishing with title, topic, language and cover, not a change. But three lines of the accepted spec do: FL-55 step 7 (spec/04 line 1552: "the old version stays live until approved"), spec/05 line 419 and spec/06 line 265 ("editing a published video sends it back to review"). Change request 3.
    - Company videos change at once, as they are published at once.
14. **The approval has a checklist.** The reviewer ticks: watched to the end; no wrong or dangerous advice; no promise of a cure; no advertising (question 2); no patient is seen, heard or named, and everybody else agreed (question 3, CR-40; 33); language and topic fit. "Approve" needs every tick, and the server asks for them, not only the page. "Send back" needs a note. The wording is the medical lead's.
    - **What is approved is what was seen.** The page carries the version of the row it was built from, and the answer sends it back. If the doctor took the video back meanwhile and sent it again, the version is another one: 412 (`ETag::check`), "This video was changed, please look again". The two versions of the film cannot be exchanged below the reviewer's eyes either (023000).
15. **Nobody approves themselves.** `NotSelfRule` compares login, phone number and BMDC number. It lives in the Doctors module; WP-23 asks it through a NEW contract in Core, `App\Core\Directory\DoctorIdentityCheck`, bound by the Doctors module. The database keeps its own rule on top. A doctor who may not be booked at this moment can still be approved; the video then shows as soon as the doctor may be booked, and the reviewer's page says so.
16. **The three promises** (decision of this plan, wording for the medical lead and the lawyer): the film and its music are mine or I may use them; no patient is seen, heard or named in it, and everybody else who is agreed (33); it is general information, no advice for one person. They are asked for every film again, and the row names film and wording. A company upload asks the same.
    - **A promise belongs to one film** (ruling of the lead, 25 Dec). A doctor promises at every send; the row names the film. Staff promise when the upload opens, and are asked again when the open upload has older words, when no piece has arrived yet, or when somebody else goes on with it. "Another film" ends the upload, so the next one asks again. Older words are refused (409 `wording_changed`).
17. **Taking off.** A doctor withdraws an own video at once, with a reason. Staff take off any video (a content editor only company videos), with a reason. A doctor may send a video again that staff took off, but a person has to approve it, also while approval is switched off (18), and the reviewer sees in red who took it off and why.
18. **Approval switched off** (`videos.doctor_needs_approval` false): `ready` goes straight to `published`. **Not so a video that staff once took off or sent back:** it waits in `in_review` whatever the switch says, and the database holds it (023000). What is left: the rule belongs to one video. Therefore a new film whose SHA-256 is that of a film staff took off or sent back also waits for a person (asked by the Action that publishes, not by the database). That staff took it off stands at the promise of the film (`taken_off_at`), because the video itself forgets it when another film is approved for it; the same film cut or saved again is not recognised. The page never tells this reason: while approval is off, the button says for every video "it may be checked first" (34). The reviewer reads what happened to the film in other videos ("known") and, in a line of its own, when staff took this very film off this same video before another one was approved for it; each fact once. Every round of the approval says whether it was about the film that is in the video now. What already waits when the switch is turned stays waiting. Such a video can never be made public, because nobody reviewed it (`health_videos_public_check`). The setting's page says so.
    - **A film that shows a person is never published again** (added on 26 Dec 2026, after the walk): a film with the mark of 31 is closed under every title and for everybody, also for the company. The run of such a film ends as `failed` with `film_closed`, asked in the transaction that would publish it; its versions are deleted, its original stays like that of every refused film. Staff read why. A doctor reads only that this film cannot be shown here, because it can be the film of somebody else (34). A video that was ready or in review when the mark came can only be sent back; "approve" and "publish again" answer 409 `film_closed`. The database is the wall (`health_video_film_is_closed()` in 023000).
    - **A film that was only sent back or taken off** is published for the company as before. The page of the video then says what happened and links to the other video, and the audit row of the publishing names both.
    - **The other way round:** when staff set the mark, the page lists the other videos with the same film that can still be watched. Nothing takes them off by itself.
    - **At the same moment:** a mark and a publishing of the same film touch the same rows, so the later one waits and sees the earlier one, at both isolation levels.

### Who sees what

19. **A doctor's video is there only while the doctor may be booked.** The rule is `ListedDoctors::rule()`, asked and not copied: bookable, registration in date, login active. The last part (a login that was locked because the phone was stolen, which the privacy read asks for by name) came with the repair on `wp/11-r3-proof`; `is_bookable` itself does not carry it, so nobody may ask that column alone. NEW contract in Core, `App\Core\Directory\VideoDoctors`: `visible()` gives that same rule as a condition for a query, `named(ids)` gives title, name, BMDC number and photo for a whole page in one read. The Doctors module binds it; without the binding no doctor's video is shown.
    - The same condition stands in the public list, the public page, the site map, the signed-in list and page, and in the question asked for each piece that is played. So a playing video stops too.
20. **One class per audience, one rule inside.** `ReadPublicVideos` stays the only reader for guests; its `where publisher_type = 'company'` (line 203) becomes "company, or `VideoDoctors::visible()`". NEW `ReadVideos` for signed-in people: published, day reached, both versions ready, company or visible doctor; not `is_public`. Both build on one shared piece, `Support\ShowableVideo`, so that no condition is written twice. "Published but the doctor is away" is not a state in the table: it is asked each time, and is never wrong because a job did not run.
21. **We count views, not people.** The spec has a column for the person in each watch event. A list of who watched the video about HIV or pregnancy says something about that person's health. Plan: `user_id` stays empty, and no code stands in its place. Before an event is written, the cache is asked one question, "has this person watched this video today": one `Cache::add` under a keyed hash (HMAC with a key made from the application key) of the kind of event (started, watched to the end), person, video and day, which ends at midnight in Dhaka. Only when the answer is no, the row is written. If the cache is lost, a view is counted twice, and that is fine.
    - What is left, said openly: Valkey writes its keys to a file (`infra/local/compose.yaml` line 48, `--appendonly yes`). Whoever has that file **and** the application key could test one person against one video for the days it still holds. So the Valkey file belongs into no backup (deploy work).
    - Told to Joy, change request 4. "Continue watching" of the phone app lives on the phone.
22. **Numbers.** A view is written when the player asks for the addresses, and "watched to the end" when the player says so. The night job counts the rows of a day (each is one person already), writes the day to `daily_metrics`, and sets `play_count` to the sum of the days. Not from the events, as spec/02 says: they are deleted after `retention.video_events.days`, and the number would shrink. Seen by the doctor (own videos) and staff; never by patients (CR-31). Guests on the public website are not counted (plan-WP-10, Interfaces (f)); the page says "views by signed-in patients" so that nobody thinks the number is everything.
23. **Reports.** Eight reasons, a note of at most 500 letters. One open report per person and video (the database); nothing more is needed at the start, beside ten reports an hour. Staff see one line per video with the number of different people and the reasons; `person_shown` and `unsafe_advice` stand on top and send a notice at once. Nothing comes off by itself. A person who closes reports cannot be the doctor of the video.
    - **No page shows who reported,** to nobody. One answer covers all open reports of a video, so nobody needs a name. The name stays in the table for the one-report rule and for data rights.
    - The notes are read by the admin, the medical lead and, for company videos, the content editor. **Nobody sees notes of reports on an own video** (`DoctorIdentityCheck`): one person can hold a staff login and a doctor login. The approver sees numbers and reasons, no notes (spec/03 line 314, RL-12: "aggregates only"; the key alone would show more, `permission-matrix.php` line 1103).
    - The doctor hears only that a video was taken off and why, never how many reported.
24. **Public on the website.** The switch belongs to whoever has `admin.web_pages.edit` (content editor and admin; there is no separate publish right for the website, `permission-matrix.php` lines 851 to 853). Off by default, a line in the audit each way, refused without subtitles when somebody speaks, refused for a doctor who said no. **The doctor can take the yes back at any time** without taking the video off; the same UPDATE clears `is_public`. Every Action that takes a video out of `published` clears it in the same UPDATE. **The answer has one writer** (fresh walk, 26 Dec): `AllowWebsite`, the switch. Sending a video says nothing about it, neither in the request nor in the audit, so a page that was loaded before cannot overwrite what the doctor pressed last. When the answer to a press got lost, or the server had a problem, the page says that nobody knows, and asks what counts by itself, at once when the line is back (second walk, 26 Dec).
    - **Subtitles are asked for in time.** They cannot be added while a doctor's video waits or is published (13). So the page of the video asks for them as soon as the doctor allows the public website and somebody speaks, and not while the switch is off: "For the public website this film needs subtitles. Without them only signed-in patients will see it." The doctor may send without them. The reviewer reads "without subtitles this cannot be public" **before** approving, beside the button. The answer 422 of the public switch says the same and names the way: take off, add, send again. Only the doctor can add them to a doctor's video; staff can for company videos. For this the subtitles are built in 23a already.
    - Subtitles are a WebVTT file: the server reads it and writes a new one with times and plain text only. A video without speech needs a text that says what is seen.

### Cross-cutting

25. **New settings** (every default can be changed by Joy; bounds in brackets): `videos.upload_hours` 48 (1 to 168); `videos.unfinished_per_person` 3 (1 to 20); `videos.uploads_per_month` 20 (1 to 500); `videos.source_keep_days` 90 (7 to 3650); `videos.unused_keep_days` 90 (30 to 3650): after so many days without a change a video that was never sent is deleted whole, and of a returned or taken off one the files go and the row stays; `videos.min_free_gb` 50 (10 to 5000): the floor of decision 4; `retention.video_reports.years` 2 (1 to 10; spec/02 names the 2 years); limiters `rate_limits.video_upload` [600, 60] and `rate_limits.video_play` [240, 1], both per person, and `rate_limits.video_reports` [10, 60]. Changed: `videos.max_upload_mb` 500 becomes 2,000 (question 1). New rule between settings: `VersionsFitTheFolder` (decision 6).
    - Fixed in the code, with reason: 8 MB a piece (fits every limit in between), 2 seconds between key pictures (the player jumps by them), 30 pictures a second, 48 kbps sound in the small version, 3 tries, 1 GB for the results of one film, the lists of decision 9.
26. **Files are deleted after the commit, never inside it** (the way of `VideoSample.php` lines 77 to 83), and the row says so afterwards. An original or a taken off video is not deleted while a report on it is open; a film that shows a person who may not be shown is (31). **A video that was ever sent keeps its row for good,** because the promises and the reviews point at it (foreign keys RESTRICT) and are the proof of who said and approved what. Only a video that was never sent can be deleted, by its doctor or by the clean-up; a company video that was never published, by staff (35).
    - **The three jobs name their queue and their end:** `EndOldUploadsJob`, `CleanVideoFilesJob` and `CountViewsJob` run on `media`, not on `maintenance`, whose jobs may last 60 seconds: ending three uploads means about 750 deletes, each a transaction and a call to the store (`FileStore.php` lines 468 to 482). They work in portions of 200 files and send themselves again. `CleanVideoFilesJob` also deletes reports that were answered longer ago than `retention.video_reports.years`.
27. **When a doctor leaves,** a listener on `DoctorStatusChanged` to `left` takes every published video of that doctor off, with the system as the person and "the doctor has left" as the reason. From then on the 90 days run. This is needed on top of decision 19: without it the files would stay for ever. A night job does the same for any it missed.
28. **Notices** stand in the app only, with general words and never the note (`DoctorNotices.php` lines 13 to 17): `doctor.video_ready`, `doctor.video_failed`, `doctor.video_approved`, `doctor.video_sent_back`, `doctor.video_taken_off`, `staff.video_waiting`, `staff.video_reported`.
29. **Privacy of the patient's request.** Signed-in pages send `no-store`; covers for signed-in people are sent `private`; no title and no search word goes to any other server.
30. **Data rights** (closes the two open rows of `person-data-map.php`, lines 146 and 147). `VideoDataSection` exports to a doctor the own videos (titles, texts, states, dates, promises) and to everybody the own reports. A deleted patient account: reports stay and point at the emptied login, as the map says; watch events hold no person (21), and the map's row says so. The rows of the new tables (`health_video_uploads.user_id`, `health_video_statements.user_id`, `health_video_reviews.reviewer_id`, `health_video_runs.ended_by`) come with 23a.

### Corrections after the privacy reading (25 Dec 2026)

31. **A film that shows a person who may not be shown goes at once.** Without this it would lie in the store for 90 days, and longer while a report is open, and the doctor and the reviewers could go on playing it.
    - **The mark.** "Send back" and "take off" by staff carry a tick, "A person is shown who may not be shown". It writes `health_videos.person_shown_at` in the transaction of the answer. A doctor who takes an own video off does not see the tick; he or she can throw the film away with "another film".
    - **Said later.** A doctor can take a video off alone, and staff can learn about the person only afterwards. So staff can also mark a video that is `rejected` or `unpublished` already: `POST /admin/videos/{video}/person-shown`, for the same people as "take off", with a reason of 5 to 500 characters (`person_shown_reason`, which the doctor reads) and the version of the row. Sent twice it is done once. The doctor gets the notice of "taken off". It works also when the clean-up of 26 takes the files at the same moment, in both orders: the version is not asked when the files are gone, because the video can become nothing else.
    - **Also while the doctor has it back.** A doctor who takes a video back during the review, or opens a returned one again, has it in `ready`, and staff see neither its title nor its film (32). When this very film was sent before (a row in `health_video_statements` with its `source_file_id`), the mark still reaches it and moves the video to `rejected` in the same statement; the database knows this move only together with the mark. A film that was never sent stays closed to the staff. There is no note of a reviewer then: `review_note` may be empty in `rejected` when the mark is there.
    - **From that moment nobody plays it:** not the doctor, not the staff, not a player that is running. The film, the cover and the subtitles are 404 on every surface, because the policy asks the mark and not the clean-up. Nothing brings the video back: the database lets it never leave `rejected` or `unpublished`. For another film the doctor makes a new video.
    - **The files go after the commit** (`Support/FilmRemoval`, the one class that takes the files of a video and leaves its row; the clean-up of 26 uses it too, and passes a marked video over): the original, both versions, the cover with its copies, the subtitles, and pieces that are left. `RemoveShownFilmsJob` (queue `media`) is sent after the commit and runs every hour besides, so a store that did not answer is asked again. Then the rows of the versions go, `cover_file_id` and `caption_file_id` are emptied, and `source_removed_at` and `files_removed_at` are written.
    - **What stays as proof:** the row of the video, the promises, the reviews, and the row in `files` with the SHA-256 (without its object). So the same film is known again when somebody sends it under another title (18).
    - **An open report does not hold these files** (exception to 26): the report asks for exactly this.
    - **A legal hold does.** The job asks first (`Doctors\Support\ErasureHold`, which asks `Accounts\Support\LegalHolds` for every person behind the phone number of the uploader). While a hold is live the files stay, nobody can play them, and the job asks again every hour. No page says that there is a hold.
    - Left: copies in a backup live as long as the backup does (WP-25). The cover of a video that was on the public website stays for up to one day in the browsers that had loaded it (`PublicVideoFileController::COVER_MAX_AGE`). A hold on the person who is SHOWN is not found, because nobody knows who that is; the admin places it on the uploader.
32. **Before a doctor has sent a video, staff see that there is one, and not what is in it.** What a doctor is still working on (`draft`, `processing`, `failed`, `ready`) is the doctor's own; the cover is cut out by a machine and can show a patient.
    - For such a video the library and its page give staff the doctor, the state, the length, the time it was made and how long the work on it hangs. Title, text, topic, language, cover and preview are null. A search by topic does not find it, or the search would tell the topic. "Try again" and "Give up" still work.
    - It is asked by the STATE and not "was it ever sent": a video that the doctor took back, or opened again to put another film in, is the doctor's own again until it is sent once more.
    - **A doctor's video that is not published:** cover, preview and subtitles only for a reader who decides (`education.doctor_videos.decide`). Title and text of a sent one also for the other readers of the library.
    - One class answers for all of them, `HealthVideoPolicy`: the page, the list (a scope of the model with the same states), the cover, the addresses for playing, every piece, and the history.
    - **The history of a doctor's video** is open to those who decide, for a video that was sent, and never on an own video: it names who judged, and why.
33. **The words say what was decided: no patient at all** (question 3, CR-40). The second promise reads "No patient is seen, heard or named in it. Everybody else who is seen or heard has agreed." The tick of the reviewer says the same. For company films it is the same promise, and nobody else looks at them. New version of the wording `2026-12-2`; the old words stand in the README of the module.
34. **Smaller things, all for the same reason.** Beside every field in which staff write a reason or a note stands "The doctor reads this. Name nobody." The names of staff are null on an own video (`DoctorIdentityCheck`). The rounds of the approval are shown only to those who decide. With approval switched off the page says "it may be checked first" for every video and gives no reason; whether the film is a known one is asked only when it is sent. `storage_low` says "not possible now, please try later" and nothing about a disk. Before publication the cover and the subtitles always come from the signed-in address that asks the policy, never from the public one, and with `no-store`.
35. **Staff can delete a company video that was never published,** by the rule of a doctor's video that was never sent: never published, no work on its film under way. For this the promise of a company upload stays in `health_video_uploads` until the film is published; the row in `health_video_statements` is written in the transaction that publishes, as the row of a doctor is written when the video is sent. Without it one failed upload would stand in the library for good.

## States of a video

| State | Who sees it | How it gets there | What can happen next |
|---|---|---|---|
| `draft` | the uploader | created; or a new film is chosen after `ready`, `rejected`, `unpublished` or `failed` | the film is whole: `processing` |
| `processing` | the uploader ("we are preparing it") | the upload is complete | `ready` (doctor); `published` (company); `failed` |
| `failed` | the uploader, with a plain reason | not a film, too long, damaged, too heavy, the cutter lost three times, given up by staff | the same film again: `processing`; another film: `draft` |
| `ready` (NEW) | the uploader | both versions checked; or taken back from `in_review`; or opened again after `rejected` or `unpublished` (doctor) | sent: `in_review`; approval off: `published`, but never when staff took it off or sent it back last (18); another film: `draft`; staff mark a film that was sent before: `rejected` (31) |
| `in_review` (nothing in it can be changed) | the uploader and the reviewers | sent from `ready`, with the three promises | approved: `published`; `rejected`; taken back by the doctor: `ready` |
| `rejected` ("sent back") | the uploader, with the note | a reviewer | opened again to change it: `ready`; another film: `draft` |
| `published` (a doctor's: nothing in it can be changed) | patients, while the doctor may be booked; everybody, when `is_public` | approved, or a company video is ready | taken off: `unpublished` |
| `unpublished` | the uploader and staff, with the reason | doctor, staff, or the system when the doctor left | doctor: `ready`, change it, send it again, or `draft` with another film; company: `published` again; after `videos.unused_keep_days` the files go and it stays here for good (the same holds for `rejected`) |

"Who sees it" is what the video says and shows. Staff see of a doctor's `draft`, `processing`, `failed` and `ready` that there is one, whose it is and how long it hangs (32). A video with the mark of 31 stays `rejected` or `unpublished` for good, and its film is gone for everybody.

A move that is not in this table is refused by the database. Two moves of today go: `processing` to `in_review` and `unpublished` to `in_review`. No code uses them yet; the schema tests that do are changed in the same commit.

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

**Measured again after review R1** (24 Dec 2026, `p23/rate.sh`, `p23/rate.log`): the same kind of hard film, ordered with 2,250 + 96 kbps (clear) and 225 + 48 kbps (small), key pictures by time.

| Film | Clear version (ceiling 2,500) | Small version (ceiling 300) | Widest gap between key pictures |
|---|---|---|---|
| 60 seconds, 30 pictures a second | 2,381 kbps | 284 kbps | 2.000 s |
| 60 seconds, 25 pictures a second | 2,381 kbps | 281 kbps | 2.000 s |
| 5 seconds, 30 pictures a second | 2,708 kbps (1,692,912 bytes) | 299 kbps | 2.000 s |
| 5 seconds, 25 pictures a second | 2,652 kbps (1,657,613 bytes) | 291 kbps | 2.000 s |

So long films stay under the ceiling. A film of 5 seconds does not, and not even with 5 percent (1,640,625 bytes): ffmpeg may spend its reserve at the start. That is what the fixed 500 KB is for.

**The folder in memory, tried with Docker** (24 Dec 2026, `p23/folder.log` and by hand):
- A volume in memory of 20 MB, written by one container and read by another: the writer stops at 20 MB. `ulimit -f` stops one file at its limit ("File size limit exceeded").
- The results stay while the cutter is started again (three starts seen), as long as Horizon holds the folder too. When both are gone they are lost; the run then begins again (decision 7).
- What lies in it counts as memory of the container that wrote it: with a limit of 200 MB a write of 250 MB was killed. So the limit of the cutter is what ffmpeg needs **plus** the folder.
- `dd iflag=nofollow,nonblock`: a link is refused ("Too many levels of symbolic links"), a pipe gives an empty file in 4 ms. A plain copy followed the link, and reading the pipe hung until it was stopped.

**`veryfast` is chosen for both versions.** The likeness to the film (SSIM over 20 seconds, 1 = the same) is 0.957 against 0.958 for `medium` in the clear version and 0.963 against 0.965 in the small one, at the same size and about 60 percent of the processor time (clear version; 81 percent for the small one). One clip of our own proves this only roughly: step 3 of 23a looks at a real face with both.

**Also tried, with the result seen:**
- Lists of decision 9: a film with another picture format is refused ("Codec (mjpeg) not on whitelist"), another container is refused ("Format not on whitelist"). A playlist, noise and a film cut in the middle, each named `.mp4`, are refused in under half a second.
- `-max_pixels` refuses a picture above the limit ("exceeds specified max pixel count"). A 4K picture has 8.3 million points, so the limit of 8.9 million lets it pass.
- A place and a phone model written into the film are gone after the cut; the bytes were searched, not only the listing.
- From inside the locked container the network is "unreachable" and the system "read-only".
- Two users in one locked container: see decision 6.
- A run stopped by `timeout` ends with 124, so "too long" can be told from "damaged".
- **Two traps for the builder.** With 64 processes allowed, ffmpeg fails when it chooses its number of threads itself (it saw 12 processors): give `-threads 2` on both sides. A limit with `ulimit -v` stops ffmpeg from starting at all: the limit of memory belongs to the container.

**What follows:**
- One minute of ordinary film needs at most about 81 seconds of cutting with two processors (`veryfast`, both versions one after the other). **15 minutes of film need about 20 minutes,** 15 minutes of 4K HDR about 45 (35 for the clear version; the small one was not measured from 4K, 10 is an estimate). The time limit of decision 9 (10 minutes and 8 times the length: 130 minutes) leaves room for a slow server.
- Memory for the cutter: **2.5 GB**: 1.5 GB for ffmpeg, three times the most we saw, and 1 GB for the results. More is never given.
- Room on disk for one film of 2,000 MB: about 8 GB for a short time (pieces, the film in the folder, PHP's own copy while it stores, the stored original), then 4 GB while it is cut. Calculated, not measured: step 3 of 23a does it with one full film.
- The program with everything it needs adds about 400 MB. It sits in the cutter's image only; the PHP image stays as it is.

**This PC** carries one cutter easily: 2 of 12 processors. **The later server:** requirements.md CR-17 names the server but not its size; ASSUMPTION: 4 processors and 16 GB, to be looked at before the deploy. One cutter with 2 processors at the lowest share is then the most it should get, and none during calls if WP-16's tests show that calls suffer. By calculation that would be about 70 films of 15 minutes a day. **This is no promise:** it comes from one drawn clip of 60 seconds on this PC. No film of a real phone, no film of 2,000 MB from end to end and no cutting beside a running call has been measured. Step 3 of 23a does the first two, WP-16 or the deploy the third.

## Threat model

| Danger | What could happen | What this plan does | What is left |
|---|---|---|---|
| **A film built to take over the program that reads it** | code of a stranger runs on our server | the cutter has no network, no password, no other film than this one, which it can only read, no rights, and ends after each film (decisions 5, 6); short lists of readers and decoders (9) | inside the cutter it could spoil its own result; PHP looks at every result without ffmpeg (9) |
| **A cutter that was taken over uses the shared folder** (a link to our `.env`, a pipe, a file exchanged after the check, the film of the next doctor) | our passwords come out as a "video"; a worker hangs; another doctor's film is spoiled | one film at a time; the film read-only; results taken once, without links and pipes, the copy checked and the copy stored; the original stored before the cut (6, 7); ffmpeg cannot write a sign, and all its processes end before the script writes one | **Left:** ffmpeg taken over by a film can still make a well-formed but wrong video out of its own film. For a doctor's video a person sees it before it is published. A company video goes live by itself, so there nobody would see it before the public; the uploader is trusted staff. **And:** PHP reads the boxes of a version to the last byte that matters, but not the pictures in them. What a taken-over cutter puts into the pictures themselves reaches the player of the patient; there it is decoded in the closed box every browser has for that. We do not decode the parameters of the pictures (SPS) to the end, because another set can also stand among the pictures, so that would promise more than it holds. What is held: profile, level, sides, length, size, the way of writing `avcC`, and that the whole track is shown (`elst`, `ctts`). An error in the kernel of the server that lets a process out of its container is not covered by this plan |
| **A film that eats memory or time** (huge pictures, a thousand tracks, an endless length) | the server stands still for patients in a call | limits on points, tracks, memory, processors, time and result size; one film at a time; a failed film touches no other | one processor pair is busy for the length of the limit |
| **A file that only looks like a film** (a playlist that names our own files, a web page, a zip) | our own files leak into a video | only files, only MP4 and MOV readers, no outside tracks; the first piece is looked at; a playlist called `.mp4` is a test case | none known |
| **Filling the disk** | nothing can be stored any more, not even a prescription | **no new film below the floor of free room** (4), and none when the room cannot be read; limits per person, also for staff; the end of uploads after 48 hours; clean-up of what nobody uses; results in a folder of fixed size; `StorageRoomCheck` on the health page | other files can still fill the disk; the size of the disk is a deploy decision |
| **Somebody else's upload** (guessing numbers of videos, pieces, uploads) | a doctor sees or changes a video of another one | every read begins at the doctor of the signed-in login; a foreign id gives 404; no doctor id in any address (`OwnDoctor.php` lines 13 to 16 is the pattern) | none |
| **A stolen login of a doctor** | false advice under a real name, or a good video changed afterwards | approval by a person; nothing in a published video can be changed (13); a locked login hides the doctor's videos at once (19) | with approval switched off this wall is gone; the setting says so |
| **A false health claim** | a patient follows it | approval with a checklist by the medical lead or an admin; the note under every video; reports with "unsafe advice" on top; taking off works within seconds, also in a running player | a reviewer can be wrong; the audit shows who approved, which version, and what was ticked |
| **Another video is approved than the one that was watched** (taken back, changed and sent again while the reviewer watches) | unseen advice under our name | the answer carries the version of the page, an old one is 412; the versions of the film are locked in `ready` and `in_review` (14, 023000); a race test | none |
| **A video that staff took off comes back unseen** while approval is switched off | the same | a person must approve it again, held by the database (18) | none |
| **Copyright** (music, a film from the internet) | a claim against the company | the promise with name, film and wording; the report reason `copyright`; every version stays as proof until the clean-up, which waits while a report is open | we have no automatic music check |
| **A person shown without consent, a patient, a child** | harm to that person; a claim | the second promise; the checklist; the report reason that goes to the top; question 3: at first no patients at all, and the promise says so (33); staff take the film away at once and for everybody (31); staff see nothing of a film that was not sent (32); place and time are removed from the file | somebody without a login needs the contact page of WP-15 |
| **A doctor who left, is suspended, or whose registration ended** | patients trust a doctor who may not work | hidden by the question asked each time, not by a job (19, 20); leaving takes the videos off (27) | none |
| **Reports as a weapon** (a group reports one doctor) | a good doctor disappears | no report takes anything off (23); different people are counted, not reports; one open report per person and video, ten reports an hour a person; the reporter's name is seen by nobody | staff must read the reports |
| **A reviewer who favours** | own or a friend's video passes | never the own one (15); every approval with its ticks in a record that cannot be changed | friends are not known to a machine |
| **Text as a trap** (title, description, subtitles, file name) | a script runs in the page of a reviewer or patient | plain text everywhere; subtitles are written new (24); the name of the file on the doctor's phone is never stored or shown | none known |
| **Copying a video** | a patient films the screen or keeps the pieces | addresses live for minutes and are bound to one file; no download button | whoever can watch can copy; that is true for every video site |
| **Learning what a patient watched** | a hint at an illness | decision 21: nothing about the person is stored; no title in a log, a notice or an address; no other company sees the request | the web server's log shows the id of a video and the network address for as long as logs are kept (WP-25); the file of the cache, together with the application key, would allow a test for the last days (21), so it is in no backup |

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
| PATCH `/{video}` | the same, version of the row | `api` | the text; opens a sent-back or taken-off video again (`ready`); 409 `video_is_live`, `video_in_review` (13); 412; audit |
| POST `/{video}/upload` | size, name ending | `upload` | opens the upload; 413 `video_too_large`; 409 `upload_running`, `too_many_unfinished`, `monthly_limit`, `video_is_live`, `video_in_review`; 503 `storage_low` (4) |
| GET `/{video}/upload` | none | `api` | size of the film, and of each piece that is there number, size and SHA-256 |
| PUT `/{video}/upload/{number}` | raw bytes, `Content-SHA256`, `Film-Size` | `video_upload` | the piece; 409 `upload_stopped` when the upload was cancelled or is one of another film; no audit row of its own beyond `file.stored`; 503 `storage_low` while the free room is below the floor (4) |
| DELETE `/{video}/upload` | `arrived_bytes`: what the page believes to be there | `api` | the film on its way is thrown away; its pieces go with the clean-up; without a piece the upload goes altogether; without an upload nothing happens; 409 `more_has_arrived` with what is there (nothing is thrown away), `video_state_changed` when it is whole, `upload_of_somebody_else` |
| POST `/{video}/upload/complete` | none | `api` | `processing`, a waiting run; 409 `pieces_missing` with their numbers |
| POST `/{video}/another-film` | version of the row | `api` | `draft` without a film (023000); from `draft` with an open upload it only ends that upload, or whoever chose the wrong film would wait 48 hours; 409 `video_is_live`, `video_in_review`; 412; audit |
| POST `/{video}/cover`, `/{video}/captions` | a picture; a WebVTT file up to 512 KB; version of the row | `upload` | files; 409 `video_is_live`, `video_in_review`; 412; audit |
| PUT `/{video}/public-allowed` | yes or no | `api` | allowed in every state; a no also clears `is_public`; audit |
| GET `/{video}/public-allowed` | none | `api` | what counts now, yes or no, for a switch whose answer got lost |
| POST `/{video}/play` | none | `video_play` | two addresses for the own preview; no view is counted |
| POST `/{video}/submit` | the three promises, wording version, public yes or no, version of the row | `api`, `Idempotency` | only from `ready`; statement, `in_review` (or `published`, 18); 412; audit; notice to reviewers |
| POST `/{video}/take-back`, `/{video}/withdraw` | withdraw: reason 5 to 500 | `api` | `ready`; `unpublished`; audit |
| DELETE `/{video}` | version | `api` | only a video that was never sent (26); 409 `video_was_sent`; audit |
| GET `/console/media/videos/{file}`; `/console/media/video-captions/{video}` | signed; the own video | `video_play` | the pieces and the subtitles of the own preview |

**One line of writes for each page** (second walk, 26 Dec). The forms of a video page send one after the other (`kit/media/write-line.tsx`): the browser ends a write when the next one leaves, and each save makes the version of the others old. A second press waits, its button shows it, and it goes with the version the write before it left. When that one did not go through, what waits behind it is not sent and says so. After a lost answer the next press first loads the page again, so nobody reads "Someone else changed this" about an own press. "It is whole" of an upload takes its turn in the same line. Only the switch for the website stands beside it.

**A page is not left without a question while a press waits or is on its way** (third walk, 27 Dec). A visit of Inertia ends the write that is under way. The line took that for a refusal, dropped the waiting press on the old page, and the next page said nothing. Now a link, the menu, "Back", loading again and closing the tab ask first, with the leave guard of booking (`kit/booking/leave-guard.tsx`, brought over from there; it gets its words from the page). When every press went through while the question stands, the person goes where they wanted; when one was refused, the page stays and shows why. Left all the same, the next page says once that the press was not sent (`not_sent_gone`), or, when it was on its way, that nobody knows (`left_unsure`). A page that is loaded anew learns it from one word in the storage of the tab, which holds no name and no text. The switch for the website stands beside the line and is not guarded: it looks up what counts by itself.

**Staff**, `/admin/videos`, name `admin.videos.*`. Middleware `auth`, `device-session`, `surface:admin`, `idle`.

| Route | Key and rule | Limiter | Writes and audit |
|---|---|---|---|
| GET `/`, GET `/{video}` | `education.reports.read`; of a doctor's video that was not sent only that it is there (32) | `api` | none |
| GET `/{video}/history` | the same key; a doctor's video: `education.doctor_videos.decide`, sent, not an own one (32) | `api` | none |
| GET `/admin/media/video-covers/{video}/{width}` | company or published: `education.reports.read`; another video of a doctor: `education.doctor_videos.decide` and sent; never with the mark (31, 32) | `media` | none |
| DELETE `/{video}` with the version of the row | `education.company_videos.upload`; a company video that was never published (35) | `api` | 409 `video_was_published`, `video_state_changed`; 409 or 412 for an old page; audit |
| POST `/`, PATCH `/{video}`, the upload routes, another film, cover, captions, play | `education.company_videos.upload`; company videos only | as above, with the limits of decision 4 | audit |
| POST `/{video}/run/try-again`, `/{video}/run/give-up` | `education.videos.moderate`; a content editor only company videos | `api` | a stuck or failed film (7); audit |
| GET `/review`; POST `/{video}/play` for a doctor's video | `education.doctor_videos.decide` | `api`, `video_play` | none |
| POST `/{video}/review` | the same key; not oneself (15); **the version of the row the page was built from**; with "send back" the mark `person_shown` (31) | `api`, `Idempotency` | review row, `published` or `rejected`; audit; notice; 412 when the video was changed meanwhile; 409 `already_decided` |
| POST `/{video}/unpublish` with a reason and the mark `person_shown` (31); POST `/{video}/publish-again` (company) | `education.videos.moderate`; a content editor only company videos | `api` | audit; notice to the doctor |
| POST `/{video}/person-shown` with a reason and the version of the row (31) | as "unpublish"; only `rejected` and `unpublished`, and `ready` with a film that was sent before | `api` | the mark; audit; notice to the doctor; 409 `video_state_changed`; 412; the second time nothing |
| PUT `/{video}/public` | `admin.web_pages.edit` | `api` | `is_public`; audit each way; 422 names what is missing |
| GET `/reports`; POST `/{video}/reports/answer` | read: `education.reports.read`; answer: `education.videos.moderate`, not oneself, a content editor only company videos | `api` | the list: numbers and reasons, **never a name**; notes only for who may answer, and never on an own video (23). The answer: answers all open reports of this video at once: `dismissed`, or `actioned` with taking off, in one transaction |
| GET, POST, PATCH `/topics` | `education.topics.manage` and `admin.web_pages.edit` | `api` | audit. No delete: a topic is switched off. Two keys, because the medical lead holds the first one for the safety text only (spec/03 M16, note "ML A*"; ruling of the lead, 25 Dec) |

**Patient web**, `/app/videos`, name `app.videos.*`. Middleware `auth`, `device-session`, `surface:app`, `idle`, `consent-current`, `auth-page`, `can:education.videos.watch`; 404 while `videos.enabled` is off.

| Route | Input | Limiter | Writes |
|---|---|---|---|
| GET `/` (`app.videos.index`) ; GET `/{video}` | topic, language, q 2 to 60, cursor | `api` | none |
| POST `/{video}/play` | none | `video_play` | two addresses; one watch event |
| POST `/{video}/complete` | which version | `api` | one watch event |
| POST `/{video}/reports` | `can:education.videos.report`; reason, note up to 500 | `video_reports`, `Idempotency` | a report; 409 `already_reported` |
| GET `/app/media/videos/{file}` (signed); `/app/media/video-covers/{video}/{width}`; `/app/media/video-captions/{video}` | signature, or the rule of 20 | `video_play`; `media` | none |

**Guests:** the routes of WP-10 stay. NEW `GET /media/video-captions/{video}`, beside the cover route in `app/Modules/Education/routes/media.php`, asks `ReadPublicVideos`.

**API `/api/v1`** (same Actions, requests and limits): the patient's six of spec/05 lines 549 to 554 in 23b. The doctor's (lines 417 to 421) are built by WP-35, its only user, on the Actions of 23a, with the upload in pieces instead of "upload id".

## Files that change (all NEW unless marked), each with its one owner

Owners are the steps of "Order of work": **L** the lead (step 1 of each pull request), **A** upload, **B** cutter, **C** own and review, **D** pages in 23a; **E** watch, **F** reports and end, **G** patient pages in 23b.

| File (under `app/Modules/Education` when it begins with a capital letter) | Owner |
|---|---|
| Migrations `2026_12_2x_023000_add_video_ready_state.php`, `023010_create_video_upload_tables.php`, `023020_create_video_review_tables.php` (23a); `023100_widen_video_reports.php`, `023110_add_video_metrics_index.php` (23b) | L |
| `Models/{HealthVideoUpload,HealthVideoUploadPiece,HealthVideoRun,HealthVideoStatement,HealthVideoReview}.php`, MODIFIED `HealthVideo` | L |
| `Support/{VideoStates,VideoProblem,StorageRoomCheck,ShownPerson,FilmRemoval}.php`, `Jobs/RemoveShownFilmsJob.php`, `Actions/Staff/MarkShownPerson.php`, `Http/Controllers/Admin/ShownPersonController.php` (31), `Http/Requests/VideoRequest.php`, `Policies/HealthVideoPolicy.php`, `Settings/VersionsFitTheFolder.php` | L |
| MODIFIED `Actions/StoreVideoCover.php` (B and C both call it), `EducationServiceProvider`, `README.md`, every `routes/*.php` | L |
| `app/Core/Files/FreeRoom.php` (A and B both ask it); MODIFIED `ObjectPath` (pieces, subtitles), `FileStore` (`servePublic` gets a private twin for signed-in people), `QueueName` | L |
| `app/Core/Directory/{VideoDoctors,DoctorIdentityCheck}.php` with their empty defaults | L |
| MODIFIED `infra/local/compose.yaml` (service `film-cutter`, the three folders for it and Horizon, `GARAGE_METRICS_TOKEN`), `infra/local/garage/garage.toml`, `scripts/setup-local.ps1` | L |
| `app/Core/Files/FilmType.php`; `Actions/Upload/*`; `Jobs/EndOldUploadsJob.php`; `Http/Controllers/FilmUploadController.php` with its requests (console and staff); `resources/js/kit/media/{film-upload.tsx,film-upload.ts}` | A |
| `infra/local/film-cutter/{Dockerfile,cut.sh}`; `app/Core/Files/FilmBoxes.php`; `Actions/Films/*`; `Support/{FilmFolder,FilmOrder}.php`; `Jobs/{StartFilmRunsJob,FetchFilmJob,CollectFilmJob}.php`; `Http/Controllers/Admin/FilmRunController.php` | B |
| `Actions/{Own,Review,Staff,Topics}/*`; `Support/{VideoNotices,Subtitles}.php`; `Http/Controllers/CaptionsController.php` (the subtitle routes of doctor and staff); `Http/Controllers/Console/{MyVideosController,OwnPreviewController}.php`; `Http/Controllers/Admin/{VideoLibraryController,VideoReviewController,VideoTopicsController}.php`, with their requests; `app/Modules/Doctors/Support/{VideoDoctorsAdapter,DoctorIdentityAdapter}.php`, MODIFIED `DoctorsServiceProvider` | C |
| `pages/console/videos/{index,edit}.tsx`; `resources/js/kit/media/subtitle-field.tsx`; `pages/admin/videos/{index,show,review,topics}.tsx`; `lang/json/{console_videos,admin_videos}/{bn,en}.json` | D |
| `types/{console-videos,admin-videos,patient-videos}.d.ts`; MODIFIED `types/site-videos.d.ts`: only `expiresAt` goes (L1 of the privacy read), the publisher type already carries the number | L |
| `Support/ShowableVideo.php`; MODIFIED `ReadPublicVideos`; `Actions/Watch/*`; `Jobs/CountViewsJob.php`; `Http/Controllers/Patient/VideosController.php`, `Http/Controllers/Api/VideosController.php`, `Http/Controllers/Media/VideoMediaController.php`, `Http/Controllers/Admin/PublicSwitchController.php` | E |
| `Actions/Reports/*`; `Jobs/CleanVideoFilesJob.php`; `Listeners/TakeOffVideosOfLeftDoctor.php`; `Support/VideoDataSection.php`; `Http/Controllers/Patient/VideoReportController.php`, `Http/Controllers/Admin/VideoReportsController.php`; `pages/admin/videos/reports.tsx`; `lang/json/video_reports/{bn,en}.json` | F |
| `pages/patient/videos/{index,show}.tsx`; `lang/json/videos/{bn,en}.json`; the doctor's name on the public pages of WP-10 | G |

Subtitles are made in 23a (column, routes, class, field, preview), so that no doctor's video is approved without the question. In 23b come only the two routes that show them to patients and guests, and the public switch that needs them.

### Shared files and their one owner

The lead alone edits these, in step 1 of each pull request, so that no two builders touch one file: `settings-catalogue.php`, `RateLimits.php` and its list of names, `QueueName.php`, `config/horizon.php`, `config/queue.php`, `config/core.php`, `routes/console.php`, `NotificationTemplateSeeder.php`, `person-data-map.php`, `admin-nav.ts` and the console menu, `SiteLinksTest.php`, `compose.yaml`, the schema test files (`EducationSchemaTest`, `IndexUseTest`, `SpecColumnsTest`, `RowVersionTest`), `openapi`, every `routes/*.php` of the module (with empty controllers), `database/sample/VideoSample.php`, and everything marked L above. **Fixtures that make a public video without a word about speech** break at the CHECK on subtitles (023000) and are repaired in the same commit: `VideoSample.php` line 118, `tests/Support/SiteFixturesVideos.php` lines 60 and 165, `tests/site/test-clip.php` line 69, and the tests that set `is_public` themselves (`PublicVideoFilesTest`, `PublicVideosTest`, `VideoSampleTest`, `Wp10VideoSchemaTest`, `SiteFrameTest`, `SiteVideosTest`, `Wp10VideoQueryPlanTest`: looked at one by one). A builder who needs a line in one of them asks the lead.

## Order of work

**23a, making a video**

| Step | Who | Files | Needs | Test database |
|---|---|---|---|---|
| 0 | lead | reads the merged names of WP-10, WP-11, WP-18 (its piece upload of pages is a sister of ours); writes the baselines | "accept plan"; WP-10 and WP-11 on `main` | none |
| 1 | lead | the three migrations with their schema tests first; states, policy, contracts, shared files, props types, `VideoFixtures` | 0 | `dorodi_test_wp23` |
| 1b | fresh reviewer | the props of console and admin | 1 | none |
| 2 A `upload` | builder | the files marked A | 1 | `dorodi_test_wp23a` |
| 2 B `cutter` | builder | the files marked B | 1 | `dorodi_test_wp23b` |
| 2 C `own and review` | builder | the files marked C | 1 | `dorodi_test_wp23c`, `dorodi_test_wp23c_race` |
| 2 D `pages` | builder | the files marked D | 1b clear | `dorodi_test_wp23d` |
| 3 | lead | joins; whole module; a real phone film through the real cutter; **one full film of 2,000 MB from upload to `ready`, with time, memory and disk written down**; the refused formats and the search for place and phone run again with the output kept (`p23/lists.sh` left no log); screens in both languages | A to D | `dorodi_test_wp23` |
| 4 | fresh verifier | `verify-WP-23a.md` | 3 | `dorodi_test_wp23v` |

**23b, watching a video** (cut from `main` after 23a)

| Step | Who | Files | Needs | Test database |
|---|---|---|---|---|
| 1 | lead | the migrations 0231xx, shared files, props types | 23a merged | `dorodi_test_wp23` |
| 2 E `watch` | builder | the files marked E | 1 | `dorodi_test_wp23e` |
| 2 F `reports and end` | builder | the files marked F | 1 | `dorodi_test_wp23f`, `dorodi_test_wp23f_race` |
| 2 G `patient pages` | builder | the files marked G | 1 | `dorodi_test_wp23g` |
| 3 | fresh reviewer | **the new privacy read** of `site-videos.d.ts` and `patient-videos.d.ts` against doctors' videos; must be clear before the merge | E | none |
| 4 | lead, then a fresh verifier | two browsers; low data; a doctor suspended while a video plays; `verify-WP-23b.md` | all | `dorodi_test_wp23v` |

Left over from the fresh walk of 23a (26 Dec), to be made in 23b:

- Subtitles can be replaced and not removed. "Take the subtitles away" is needed, and with it the public switch goes off when somebody speaks.
- An own cover cannot be set back to the picture out of the film.
- The switch of the staff for the public website is not there yet. Until it comes, a company video that was taken off and shown again is not on the website; the message says so.

By the table of files A to D share no file, and neither do E to G. Lessons that bind every builder: Risks 13 to 18 of plan-WP-18.md.

## Proof (the failing test first; one command per check)

Command for all: `sh H:/WORK/AZMION/wp08-scratch/slot.sh light sh H:/WORK/AZMION/wp08-scratch/dcw.sh <worktree> <database> php artisan test --compact tests/Feature/<file>`. Browser and unit tests of the pages with `npx vp test run`.

| Check | Test file | First red because |
|---|---|---|
| Every move of the state table is allowed, every other refused, by raw SQL; a review of an older film never counts; taking back empties the review fields; nothing in a doctor's video changes in `in_review` and `published`, and no version is exchanged in `ready` and `in_review`; a video that staff took off or sent back never goes from `ready` to `published`, **also when it never had a review** (approval off, published, taken off by staff, `ready`, `published`: refused); "another film" works from all four states and leaves no old film, cover, version or subtitle; a second active run of another video is refused; the sample door opens for samples only; the CHECKs of the switch | `Schema/Wp23VideoSchemaTest` | there is no `ready` |
| The way back of each migration with data in the tables (a `ready` video goes back to `draft`) | the same | no migration |
| Each query uses its index | `Schema/IndexUseTest` | no index |
| Pieces: a break and going on, the same piece twice, wrong size, wrong code, a piece too many, somebody else's upload, 48 hours over, limits of decision 4 for doctors and staff; the same piece twice at once leaves one file; the same film chosen again goes on, another film is told apart | `Education/FilmUploadTest` | no route |
| No upload and no run below the floor of free room, nor when Garage does not answer or answers nonsense; a prescription is stored all the same; open uploads are counted in, also two opened at the same moment; a piece below the floor waits and goes on later | `Education/FreeRoomTest` | no class |
| Only MP4 and MOV; a 3GP film, a PDF, a playlist, a sound file and a WebM refused with words | `Education/FilmTypeTest` | no class |
| The real cutter: good, upright, HDR, without sound, damaged, too long, a playlist, noise, pictures too large, 9 tracks; **a hard film of 60 seconds and one of 5 stay under the ceiling**; key pictures every 2 seconds at 25 and at 30 pictures a second; **three broken films in a row, then a good one.** Each ends in `ready` or in the named `fail_code`, and none leaves a file behind | `Education/FilmCutterTest` (group `cutter`, needs the container) | no container |
| The cutter has no network, no rights, no secret, cannot write into `in`; ffmpeg's user cannot write into `signs` and leaves no process behind; `out` ends at its size and at its number of names: looked at from inside | `scripts/check-film-cutter.ps1` | no container |
| A lying cutter: a web page, a cut file, two picture tracks, a wrong length named `done` are refused by PHP alone. **A link to `.env`, a pipe, and a file that is exchanged after the check:** nothing of it is stored and no worker waits | `Education/FilmBoxesTest` | no class |
| No place, phone or time in a version | `Education/FilmMetadataTest` | no container |
| A run goes on after a worker was killed between any two steps; two runs of one video, and of two videos, at once; every row of the table "The end of a run", **and after each of them a second, good film goes through** (a damaged film, then a good one; a given-up film, then a good one); a sign of an older run or try is ignored; time-out and refusal are never tried again; the original is stored before the cut | `Education/FilmRunTest` (with `CommittedChild`) | no job |
| Nobody approves themselves: same login, same phone, same BMDC number; two reviewers at once, one wins; **taken back, changed and sent again between "page opened" and "approve": 412** | `Education/VideoReviewTest`, `VideoReviewRaceTest` | no Action |
| A doctor's video that is `in_review` or `published` refuses a change of title, text, topic, language, cover, subtitles and film with 409, each route by itself; taken off, changed, sent again it works | `Education/VideoIsLiveTest` | no route |
| Suspended, hidden, left, registration over, login locked: gone from list, page, search, site map, cover, subtitles **and the next piece of a running film**, for guests and for patients; back again when put right | `Education/VideoDoctorRuleTest` | the rule lets companies through only |
| Taking off clears the public switch in the same statement; the switch needs subtitles, the doctor's yes, and a review; a yes taken back clears it; the form asks for subtitles in time and the reviewer sees the line before approving | `Education/PublicSwitchTest` | no Action |
| A report never takes off; counting of people; a second open report is 409; no page and no prop holds a name; the approver sees no note; nobody sees notes on an own video | `Education/VideoReportTest` | no Action |
| One person counts once a day; no person's id and no code of a person in the table; a start does not hide "watched to the end"; an empty cache counts twice and breaks nothing; the second count of a day gives the same number; a deleted month does not shrink the number | `Education/CountViewsTest` | no job |
| Clean-up: 48 hours, 90 days, an open report waits, a left doctor, a video that was sent keeps its row; reports older than the setting go; a portion that is full sends the job again | `Education/CleanVideoFilesTest` | no job |
| A person who may not be shown (31): the mark closes the film for everybody at once; the job takes every file, keeps the row, the reviews and the SHA-256, is held by a live legal hold and not by an open report, goes on where a store failed, and does no harm twice; the database lets a marked video go nowhere; the mark said later, sent twice, and at the same moment as the clean-up, in both orders | `Education/ShownPersonTest`, `Education/MarkShownPersonTest`, `Schema/Wp23VideoSchemaTest`, `Schema/Concurrency/Wp23ShownPersonRaceTest`; against every move of the doctor `Schema/Concurrency/Wp23MarkMovesRaceTest` | no column, no job |
| Staff and what a doctor has not sent (32): for each role and each state what may be read, seen and played, and whose history | `Education/VideoPolicyTest` | the key alone opens it |
| Every route has its key, limiter and middleware; every foreign id is 404 | `Education/VideoRoutesTest`, `VideoIdorTest` | no route |
| The exact props; no private mark on any page | `Web/SiteVideosContractTest`, `Education/PatientVideosContractTest` | no type |
| No queue without a worker; a job shorter than its `retry_after` | `tests/Architecture/QueuesTest.php` | no supervisor |
| Upload with a break, preview, promises, sending; the player with "less data"; keyboard only; 360 px wide; Bangla and English | browser tests beside the pages | no page |

By hand, once, with pasted results: a film from a real Android phone and one from a real iPhone (4K, HDR, held upright), sent over a mobile line that is cut twice. Look at the number of tracks: some new iPhones may write several data tracks, and the limit is 8.

## Rollback

- **Before 23b goes out** no patient sees anything of it: revert the merge, `migrate:rollback --step=3`, remove the container and the shared folder.
- **After it:** the switch `videos.enabled` hides the whole area at once, without a release. That is the first thing to press.
- The way back of 023000 puts `ready` videos to `draft` and refuses while a video without a film exists, or while a film marked "a person is shown" still has its files, because the old table knows no such mark; the script of the release lists both first. `RemoveShownFilmsJob` takes the files of the second kind, after a legal hold has ended. Tables with statements and reviews are written to a file before they are dropped.
- The cutter can be stopped alone: uploads still arrive and wait in `processing`; the page says "this takes longer than usual" after 60 minutes, and a red line stands on the health page.
- Files are the one thing no rollback brings back. The clean-up job therefore runs only from the second week after the release, behind a setting of its own day count, and writes its list first.

## Risks

1. **The size was planned as M and is L.** Two pull requests, each with its own review. Cut after review R1: the change of a published video, the code of the viewer, the 30 days between two reports, the doctor's API (to WP-35). The cover from the film stays. What could still go, if it must: the search by topic for staff, the page for topics (the first list comes by a seeder).
2. **The cutter has only been tried with clips we made.** The first real films from cheap Android phones will bring surprises (changing picture rates, odd sound). Guard: each refusal has a reason in plain words and leaves the original until the clean-up, so we can look; the hand test with two real phones stands before the merge of 23a.
3. **One film at a time.** Ten doctors who send 15 minutes each on one evening wait hours for the last one (see "Measured"). The page shows the place in the queue. A second cutter needs folders of its own and an index that allows two active runs: a small change, but a change.
4. **Calls are more important than films.** On one server the cutter gets the lowest share of the processors. If calls still suffer, cutting is switched to the hours without calls first. A machine of its own for the cutter needs another way to hand over the film, because the folders lie in memory and on one disk: work for later, not a switch.
5. **The approval becomes the bottleneck.** If nobody has time, doctors lose interest. The menu shows the number that waits; the staff home tile shows the age of the oldest.
6. **WP-10, WP-11 and WP-18 are not merged on the day this is written.** Names may still move. Step 0 reads them again; the contracts in Core keep the change in two small classes.
7. **The iPhone.** The way of playing (one file, in pieces) stands only when WP-10's try on a real iPhone has passed (plan-WP-10 decision 24a). If it fails, the cutter has to write HLS as well; that would change decisions 7 to 9 and the play route, and this plan comes back.
8. **Subtitles cost work by hand.** Without them no video with speech becomes public. Somebody has to write them; see "For the medical lead and for operations".
9. **Old events carry a person.** Rows written before 23b do not exist on a real server. Should WP-31 or another package write `user_id`, no CHECK forbids it; `CountViewsTest` does.

## Where the documents disagree, and what this plan does

| Place | Says | This plan |
|---|---|---|
| spec/01 line 318, spec/02 (renditions), spec/05 line 552 | HLS | one MP4 for each version, as plan-WP-10 decision 24a settled |
| spec/05 1.9 | direct signed upload | pieces through our server (decision 1) |
| spec/04 FL-55 step 4 and the state machine of WP-05 | the doctor sends after the preparation; the database knows no such state | NEW state `ready` (12) |
| spec/04 FL-55 step 7 (line 1552), spec/05 line 419, spec/06 line 265 | a published video can be edited; it goes back to review and the old version stays live | no change while published: take off, change, send again (13) |
| spec/06 PA-108, FL-56 | "already reported" for good while the report is open | the same; after an answer the person may report again |
| spec/02 `play_count` | "rebuilt nightly from events" | the sum of the daily numbers (22) |
| spec/02 `health_video_events.user_id` | the person | empty; nothing takes its place (21) |
| spec/02 `source_file_id` | original deleted 90 days after the final taking off (line 1352) | 90 days after the publication (11), if Joy agrees |
| spec/06 WB-30, FL-56, spec/09 AS-06 | signed-in people only | public ones too, CR-19 and CR-31 |
| spec/02 line 1352 | the files of a returned or taken off video stay for 90 days | also here, but not when a person is shown who may not be (31) |
| spec/08 line 359 | 500 MB | 2,000 MB (4), if Joy agrees |
| spec/05 lines 560, 561 | one report is answered at a time | all open reports of a video at once (23) |
| spec/01 line 318 | the transcoding job sets `in_review` | `ready`; the doctor sends it |
| spec/02 | hidden when suspended or out of date | also while the doctor's login is locked, as `ListedDoctors::rule()` has it (19) |

## Change requests this plan carries (numbers given by the lead at the gate)

1. The film goes through our own server in pieces (spec/05 1.9, as CR-34 for health records).
2. A new container with ffmpeg 7.1.6 from Debian 13 on the list of pinned software (build-readiness section 2).
3. A published video of a doctor cannot be changed; it is taken off, changed and sent again (FL-55 step 7, spec/05 line 419, spec/06 line 265).
4. We count views without keeping who watched (spec/02 line 1382).
5. The default of `videos.max_upload_mb` becomes 2,000, and originals are deleted after 90 days, after question 1.
6. Three more report reasons (spec/02, spec/06 PA-108).

## Interfaces with other packages

- **WP-10:** its reader is widened in one line; its player, play routes and covers are used as they are. Its lines (a) to (g) for WP-23 (plan-WP-10.md, "Interfaces") are answered here: (a) 8, 9; (b) 24; (c) 19, 20; (d) 10; (e) 023000, 24; (f) 21, 22 and Routes; (g) `app.videos.index`, `SiteLinksTest`.
- **WP-11:** two adapters in the Doctors module, one listener on `DoctorStatusChanged`. Nothing of its tables changes.
- **WP-12:** the button "Book this doctor" appears when `app.book.doctor` exists.
- **WP-15:** the contact page offers "I am shown in a video and do not want it". An answer there leads to `/admin/videos/{video}`.
- **WP-25:** `media-src 'self'`; the web server caps `PUT .../upload/*` at 9 MB and takes it in whole before PHP starts; builds the cutter's image again every month; deletes month tables of `health_video_events` that are older than `retention.video_events.days` (rows cannot be deleted one by one, line 227). No package does that today.
- **WP-31:** the patient's API of this plan; "continue watching" stays on the phone.
- **WP-35:** builds the doctor's API (spec/05 lines 417 to 421) on `Actions/Own` and `Actions/Upload`.
- **Deploy:** `GARAGE_METRICS_TOKEN` for PHP; the folder `in` on a disk with room for one film of the largest size; the Valkey file in no backup (21); when PHP no longer runs as root there, it needs the right to delete the cutter's files in `out`.

## For the medical lead and for operations

1. The wording of the three promises and of the checklist (decisions 14, 16). The build starts with our draft; it can be changed without a release.
2. May an admin who is no doctor approve a medical video alone? The permission table allows the medical lead and the admin (`permission-matrix.php` lines 1083 to 1087). Our advice: the admin approves only what the medical lead has seen, and the checklist names who judged the advice.
3. The words a patient sees when a video was taken off after unsafe advice. Our draft: "This video is no longer available." Should people who watched it be told? We keep no names (21), so that would not be possible.
4. The first list of topics in Bangla and English. The sample topics must not reach real patients.
5. Who writes the subtitles for public videos. For a doctor's video only the doctor can add them (24); an office that writes them would send the file to the doctor.

For the lawyer, before real patients: the text about rights and consent; the law on advertising by doctors; the H.264 patent question of decision 5.

## Questions for Joy

**Answered on 24 Dec 2026: all three as the default, (a).** CR-38, CR-39 and CR-40.

Three questions. Each has our recommendation; "default" is a full answer. Nothing here was asked before: public videos (CR-19), their look, no view numbers, no comments (CR-31) and the approval stand as you decided.

1. **How big may a film be, and how long do we keep the original?**
   Today's spec says 500 MB. That is too small for 15 minutes: an ordinary Android phone makes about 1,900 MB.
   It also says that the original stays until 90 days after the video was taken off for good. That fills the disk with every new film. Patients never see the original; the two versions they watch are always kept.
   - (a) 2,000 MB, and the original is deleted 90 days after publishing. About 700 to 870 BDT a month for 100 films a month. **Recommended.**
   - (b) 2,000 MB, and the original stays as today's spec says. About 1,040 to 2,770 BDT a month after one year, and growing.
   - (c) Stay at 500 MB. Doctors film about 4 minutes, or make the film smaller themselves.
2. **May a doctor advertise in a video:** the own chamber, a clinic, a medicine, a product?
   - (a) No. The name and the button "Book this doctor" are the only advertising. **Recommended.**
   - (b) The own chamber yes, products no.
3. **May real patients be shown in videos?**
   - (a) Not at the beginning, not even with consent. **Recommended,** until a lawyer has written the consent paper.
   - (b) Yes, with a signed paper that the doctor uploads. That adds a place for the paper, who may read it and how long it is kept.

**Behind question 1: the numbers.** For 100 films a month of 1,000 MB each; films of 2,000 MB cost twice that.

| | How much lies there | Per month |
|---|---|---|
| original kept 90 days after publishing | 300 GB, and it stays at that | about 700 to 870 BDT |
| original kept as the spec says today | 100 GB more every month | after one year about 1,040 to 2,770 BDT, after three years about 3,110 to 8,320 BDT |

Prices read on 24 Dec 2026: Hetzner Object Storage (hetzner.com/storage/object-storage, 6.49 euro with 1 TB in it, then 0.0087 euro per TB and hour, without VAT) and Cloudflare R2 (developers.cloudflare.com/r2/pricing, 0.0185 dollar per GB and month). Bangladesh Bank the same day: 1 dollar 124.91 BDT, 1 euro 133.45 BDT. These are prices to compare with. Our files lie on our own server, where a GB has no price but the disk has an end; that is the real reason for (a). A copy for safety costs the same again. Sending a film of 2,000 MB takes about 50 minutes on a 5 Mbit line and goes on after a break. All numbers stay settings.

**Told to you, say no if you disagree:**
- **Many reports do not take a video off by themselves.** It goes to the top of the list and the staff get a message at once; a person decides. Otherwise a group could silence a doctor.
- **A doctor may say no to the public website.** Without the doctor's yes only signed-in patients see the video. The reason is face and voice: they would be open to the whole internet. The doctor can take the yes back later.
- **We do not keep who watched which video,** only how many. The spec has a place for the name; we leave it empty. A list of who watched a video about an illness tells something about that person.
- **A published video cannot be changed.** The doctor takes it off, changes it and sends it again; until the approval patients do not see it. The spec let the old version stay meanwhile.
- **When the disk gets nearly full, no new films are taken.** Prescriptions and health records go on.
- Fixed on purpose, not settings: pieces of 8 MB, at most 30 pictures a second, 5 seconds as the shortest film, three tries, which kinds of film we take (MP4 and MOV, which today's phones make; the 3GP of old phones is refused with a clear message). Everything else in decision 25 is yours to change.

## Gate

- [x] A fresh reviewer has read this plan (R1); findings folded, see below
- [x] The same reviewer has read the changed places (R2); findings folded
- [x] The lead has read the edits of R2
- [x] Joy has answered questions 1 to 3, all (a); "Told to you" was shown in short in the chat, with the plan
- [x] Joy has accepted the change requests and said "accept plan" (Joy, 24 Dec 2026: "all default, accept plan 12 and 23")
- [ ] WP-10 and WP-11 are on `main`, WP-11 with the active login in `ListedDoctors::rule()` (`wp/11-r3-proof`); WP-10's try on a real iPhone has passed
- [ ] The names in "What stands today" were read again on that `main`

## Review R1 (24 Dec 2026, of commit 86794c3f): 0 blocker, 4 high, 8 medium, 12 low

Every finding was looked up in the code again before it was folded. None was wrong. H1 follows a ruling of the lead.

| Finding | What was done | Where |
|---|---|---|
| H1 cover and subtitles of a published video could be changed without approval (`StoreVideoCover.php` line 50) | closed by the cut: a doctor's video cannot be changed while it is in review or published, in the routes and in the database; `health_video_changes` and its review route are gone; `StoreVideoCover` only stores | 023000, decisions 10, 13; Routes; `VideoIsLiveTest`; change request 3 |
| H2 something could be approved that nobody had watched (`001800` lines 341 to 343) | the answer carries the version of the page, 412 when it is old; the versions of the film are locked in `ready` and `in_review` too | 023000, decision 14; Routes; `VideoReviewRaceTest` |
| H3 the shared folder was a way out of the container (`compose.yaml` lines 13, 14; no `USER` in the Dockerfile) | one film at a time; the film read-only; plain files only; copied once, the copy checked and stored; the original stored before the cut | decisions 6, 7; `FilmBoxesTest` with the three cases; tried with Docker, see "Measured" |
| H4 nothing stopped uploads on a full disk | a floor of free room as a setting, asked at the upload and at the run; Garage's `/metrics` with a token of its own; cannot be read = no films, prescriptions go on; results in a volume of fixed size; staff have limits too | decisions 4, 6, 25; Threat model; `FreeRoomTest` |
| M1 a taken-off video could come back unseen while approval is off | held in the guard | 023000, decisions 17, 18 |
| M2 nobody ended a run whose cutter died | a table of every end; only a lost cutter is tried again; two buttons for staff. The cutter does not remove `go` itself, because it can only read that folder (H3): it writes `started` and `lost` as signs instead, with the same effect | decision 7; Routes; `FilmRunTest` |
| M3 the check would have refused the measured files (2,533 and 309 kbps) | lower numbers for ffmpeg, 5 percent and a fixed addition in the check, measured again | decision 8; "Measured"; `FilmCutterTest` |
| M4 Docker's 10 seconds | `unless-stopped`, the script lives at least 12 seconds, three broken films and a good one | decision 6; `FilmCutterTest` |
| M5 who reported could be read, also by the doctor of the video (`permission-matrix.php` line 1103) | no name on any page; notes not for the approver and never on an own video | decision 23; Routes; `VideoReportTest` |
| M6 shared files without an owner | the list of files is a table with one owner each | "Files that change" |
| M7 the key for counting views was written to disk (`compose.yaml` line 48) | no code and no column; the cache is asked once a day per person and video | decision 21; migration gone |
| M8 "take back" was refused by today's rule (`001800` lines 290 to 294) | the review fields are asked for only on the way to `published` and `rejected`, and emptied on the others | 023000 |
| LOW 1 key pictures | by time | decision 8; "Measured" |
| LOW 2 3GP | dropped from the promise, refused with words of its own | decision 2; "Told to you" |
| LOW 3 average and peak | said | Growth |
| LOW 4 choosing the film again | said on the page; size and SHA-256 of the pieces are compared | "What you get", decision 1; Routes |
| LOW 5 the same piece at the same time | the loser's file is deleted, tested | decision 2; `FilmUploadTest` |
| LOW 6 sample reset | a door for samples only | 023020 |
| LOW 7 fixtures without `has_speech` | named, repaired in the same commit | "Shared files" |
| LOW 8 map of personal data | the rows of the new tables in 23a; the lines 168 and 169 described rightly | "What stands today", decision 30 |
| LOW 9 the doctor's yes | can be taken back at any time | decision 24; Routes |
| LOW 10 guests are not counted | said beside the number | decision 22 |
| LOW 11 clean-up jobs | queue `media`, portions, and who deletes old reports | decision 26 |
| LOW 12 proof not kept | run again in step 3 of 23a, output kept | Order of work |
| Cuts | done: change of a published video, the viewer's code, `videos.report_again_days`, the doctor's API (to WP-35). Kept: the cover from the film | decisions 10, 13, 21, 23; "Not in WP-23" |
| Seven questions | three; the others stand under "Told to you" | "Questions for Joy" |
| Also | tracks refused by `-max_streams 8`; 77 open findings at Debian; "70 films a day" is no promise any more; one full film of 2,000 MB in step 3 | decisions 5, 9; "Measured"; Order of work |

## Review R2 (24 Dec 2026, of commit a2a84e68): 0 blocker, 1 high, 6 medium, 11 low

All accepted, with the rulings of the lead. None was wrong.

| Finding | What was done | Where |
|---|---|---|
| H1 after a refused or given-up film nobody emptied the folders, and no later film started | one way out for every end, `EndFilmRun`; it can be done twice; `idle` is written again and again; "Give up" waits 60 seconds at most; the health page turns red | decision 7; `FilmRunTest` with a second, good film after each end |
| M1 two films under way at once | one active run in the whole table, partial UNIQUE; the start job asks the table | 023010, decisions 6, 7 |
| M2 a cutter that was taken over could live into the next film | two users; signs in a folder of their own with the number of run and try; everything of ffmpeg's user ends before a sign. Tried in a container. What is left stands in the row | decisions 5, 6; Threat model |
| M3 open uploads went on below the floor | every piece asks; the upload waits and goes on by itself | decision 4; Routes; `FreeRoomTest` |
| M4 a staff "no" could be passed when there never was a review | `NOT EXISTS` and `IS DISTINCT FROM`, tested in raw SQL | 023000 |
| M5 "another film" was a dead end | `ChooseAnotherFilm` sets the old film, cover, versions and subtitles free in one transaction, and the guard knows this move | 023000; Routes |
| M6 subtitles came too late | the form asks in time, the reviewer sees the line before approving. **Beyond the ruling:** the subtitle routes move from 23b to 23a; otherwise every video approved in 23a would have the same fault | decision 24; Routes; Files |
| L1 emptying `out` | no link followed, at most 1,000 names, `nr_inodes` | decisions 6, 7 |
| L2 exit 137 | staff read that it may have been the server | decision 7 |
| L3 two uploads at the same moment | advisory lock | decision 4 |
| L4 one film lies there three times | counted three times; lowest floor 10 | decisions 4, 25 |
| L5 "older than 5 minutes" | dropped | decision 4 |
| L6 the same film as a new video | the SHA-256 is compared; what is left is said | decision 18 |
| L7 the doctor's yes moved the version | the guard names its columns | 023000 |
| L8 "watched to the end" was never counted | the kind of event is in the key | decision 21 |
| L9 risks 3 and 4 | written anew | Risks |
| L10 one row per run | said | 023010 |
| L11 question 1 too long | nine lines; numbers and prices below the questions | "Questions for Joy" |
