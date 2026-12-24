# Plan: WP-16 Calls (video and sound, recording, replay, quality review)

- Change id: 0001-health-app-build, WP-16 (reads build-readiness.md line 106; requirements.md FR-CALL-01 to 12, BR-06, BR-07, DR-07, DR-08, DR-23, CR-07, CR-10, NFR-04; spec/01 to 06, 08; plan-WP-12.md)
- Status: **UNFINISHED DRAFT, 24 Dec 2026, paused by the lead. Not ready for a review.**
- Written: the decisions below, the database changes in short, what recording costs.
- **Still missing:** what Joy gets in plain words; requirements and owners; what stands today, with lines; the real queries and indexes, growth; states; routes; files and owners; order of work; proof; rollback; risks; where documents disagree; change requests; interfaces; questions for the medical lead and the lawyer; the full list of questions for Joy; gate.
- **Nothing is measured yet.** No LiveKit and no Egress was started. Every place that needs a measurement says "to be measured".
- Code read: branch `plan/wp-12` at 3a18d406, paths under `apps/server`; the playing in pieces (`playLink`, `play`) on `wp/12-r4-join`.
- Branch for the build: `wp/16-calls`, after WP-12.
- Size: L. **Two pull requests:** 16a the call; 16b the recording, the spoken consent (it needs the recorder), replay, requests, quality review. 16a alone is for practice only: no real consult before 16b.

## Decisions so far (each with its reason)

### Rooms, people, tokens

1. **LiveKit is raised to 1.14.1 first.** We run 1.13.11 (`infra/local/compose.yaml` line 90). Version 1.14.0 of 10 Dec 2026 is a security release for everything up to 1.13.11: a client could choose its own identity, and one crafted packet stopped the server. Egress is 1.16.0 (23 Dec 2026).
2. **A room is one try to call, not one consult.** The room name comes from `call_sessions.id`; spec/05 section 4 says the consult id. Reason: a self-hosted LiveKit does not take a token back when a person is removed (LiveKit's page on tokens). A new room for each call-back makes every older token worthless. `auto_create` is off, so a room that was deleted cannot be opened again by a token.
3. **LiveKit learns no names.** The identity in a room is the id of the `call_participants` row. Names, degree and BMDC number come from our own server. Neither the logs of LiveKit nor those of Egress hold a person's name.
4. **One person, one place in a room.** The same person gets the same identity again (`call_participants` is UNIQUE on session and identity). A second device therefore pushes the first one out, and the first shows "You moved this call to another device". The page asks before. spec/05 wants person plus device; two devices of one person would echo and could listen unseen.
5. **Who may enter,** asked by our server at each token: the patient; for a dependant a family adult who manages that profile; a caregiver with the scope for calls; the health worker of an open assist session; an invited registered person who took the code and ticked the call terms; the doctor of the consult with the onboarding consent (`DoctorConsentStatus`) and an active login. Nobody else, and never a supervisor (`permission-matrix.php`, `calls.join_token.get`, N*). In a consult of a dependant a caregiver or an invited person is let in only while a managing adult is there (BR-06).
6. **A token lives `calls.token_minutes` (10).** That limits the first entry only; LiveKit renews the token of whoever is connected. So a person who is taken out is removed, marked in our table, and thrown out again at the next entry notice; at the end the room is deleted.
7. **Nobody hears anybody before we say so.** Every token names all rights itself, because LiveKit grants what is left out. It starts with `canSubscribe` false. Our server opens it for all in the room at once, when consent is there and the recorder runs on every sound track (or the mode is `off`). This is how "recorded from start to end" (FR-CALL-09) is kept. To be measured: the delay, against "joins in under 5 seconds" (NFR-04), and that opening the right brings the tracks by itself.

### What the server believes

8. **A notice from LiveKit is a doorbell, not a fact.** The route checks the signature (JWT, and SHA-256 of the body) and starts one job for the room. The job asks LiveKit who is there and which recordings run, and writes that down under a lock on the `call_sessions` row. So a notice that comes twice, late, in the wrong order or never changes nothing. LiveKit's own page promises no delivery.
9. **It also asks by itself:** every 15 seconds for each live room. Only the exact time of leaving is taken from a notice, when it is newer than what we have.
10. **`CallPresence` for WP-12** answers from this table: doctor there, patient there, nobody. When the last successful look is older than 60 seconds, or the call server did not answer during the waiting time, the answer is "unknown", and then nobody pays for a no-show. "There" means in the room: the patient waits inside it, the page opens it 10 minutes before the start.
11. **Seconds of video** (spec RT-32, needed by WP-17 for some medicines) are counted from what the server sees every 15 seconds: both pictures are sent and not switched off. Numbers a browser sends are never used for it.

### Recording

12. **Each track is recorded for itself, without cutting it anew** (Egress, PASSTHROUGH). Browsers send H.264 only, so that every phone can play it later. Automatic room recording is not used: it cannot wait for a spoken consent and cannot leave out the picture.
13. **Encryption is ours.** `Bucket.php` counts on "bucket encryption" for recordings. Garage has none (its page on S3 compatibility: only keys sent with each request, no object lock, no versions), and Egress cannot send such a key. Without a change recordings would lie in clear.
    - Egress gets a key of its own that may only write, into a new bucket `intake`.
    - A job takes each finished track, counts its SHA-256, seals it, stores it in `recordings` and deletes the clear file. To be measured: whether a write-only key is enough for Egress.
14. **Sealed in pieces of 1 MB.** `EnvelopeCipher` can only be read from the beginning. NEW `PieceCipher`: every piece is sealed for itself (XChaCha20-Poly1305) and bound to file, number and count, so no piece can be exchanged, moved or left out. Playing opens only the pieces it needs, through the same `playLink` and `play` as health videos. No HLS, as plan-WP-10 decision 24a settled.
15. **For playing, one film per person is put together:** picture unchanged, sound as AAC (old iPhones). Two films stand side by side. This runs in the locked container of plan-WP-23 (decisions 5 and 6 there), as an instance of its own, because a stranger's browser made these pictures. The copy is sealed too and lives only as long as it may be played. The tracks stay the truth. Operations and supervisors get the sound only.
16. **Nobody can stop the recording during a call,** because FR-CALL-09 says "start to end". Who does not want it ends the call. The doctor can ask the patient to switch the camera off for an examination; then there is no picture to record.
17. **Refused before the start:** RL-16 is followed as written: the recorded part is deleted, the call ends, the consult is cancelled, full refund. The consult stays `waiting` until the yes is confirmed, because the database has no way from `in_progress` to `cancelled` (`2026_12_13_000600`, `consults_guard`).
18. **Spoken consent when the mode is `off`:** the database wants the place in the recording (`consent_records_doctor_verbal_check`). So only the sound of the consent itself is recorded and kept.

### Network

19. **Way in, in this order:** one UDP port, then TCP, then TURN with TLS on 5349. Port 443 for TURN needs a second address, because the website has it: a question for the deploy. What only two real phones on mobile networks can show is listed for WP-26.
20. **Weak network:** first our own picture goes, then the other's; the sound stays. After a cut the page tries for 20 seconds, then the ways of FL-10.

## Database, in short (columns to be worked out)

- `call_sessions`: when the gate opened and why, when the room was last looked at. `call_participants`: removed when and why, last seen, seconds of picture.
- NEW `call_rings`: rang, answered, declined, not answered. It is also the proof that the doctor called.
- `recording_tracks`: start and end, place in the call, state of sealing, SHA-256, when the clear file was deleted. `recordings`: missing time.
- `recording_replays`: its list of purposes has no doctor, complaint or incident; `hls_prefix` goes, NEW rows for the files of one replay.
- `files.encryption` gets a third kind for pieces.

## What recording costs (calculated, not measured)

At most 900 kbps for a picture of 540 lines and 32 kbps for the sound, two people: about 0.84 GB an hour, 210 MB for 15 minutes. **100 consults a day are about 21 GB a day and 7.7 TB a year.** Sound alone is about 7 MB for 15 minutes. The settings already allow the picture to go earlier than the sound (`retention.recordings_video.years`, `settings-catalogue.php` line 1593, default 5).

## Questions for Joy, first list (to be completed, at most seven)

1. How long do we keep the **picture** of a call? The sound stays 5 years (BR-07). The picture is nearly the whole cost. An amount in BDT follows.
2. The recorder fails in the middle of a call. Default: the call goes on, both are told, it is tried again, the office is told.
3. The recorder does not start at all. Default: to be decided after the measurement.
