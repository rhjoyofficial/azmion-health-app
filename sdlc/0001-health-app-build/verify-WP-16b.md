# Verify: WP-16b, the recording of a call

- Reads `plan-WP-16.md`, groups E, F and G, decisions 21 to 42. What comes from 16a stands in `verify-WP-16a.md`.
- Branch `wp/16b-recorder`, built 30 and 31 Dec 2026. The wide runs were on GitHub (four cores, databases of their own). What needs a real recorder or a real joiner ran on the developer PC in containers of its own.
- Logs: `H:/WORK/AZMION/wp08-scratch/out/`, named in the table without that folder.

## What was checked

| Commit | What ran | Result | Log |
|---|---|---|---|
| `ea5e979fc` | the wide list | 3813 passed, 7 skipped, 1 red (a type not exported, repaired since) | `try-w16b-green7` |
| tree of `ea5e979fc` with the last `JoinFilmTest` | the real film joiner, on the PC | 14 walls, 3 film tests passed | `W16B-joiner5` |
| `6edf503b0` | calls, quality, requests, architecture, pages, checks | 589 passed, 7 skipped | `try-w16b-green8` |
| `565d62bd3` | the wide list with the larger file, C8, the complaint button | 16 red, 2579 passed; repaired in `ed08b4b38` | `try-w16b-green11` |
| `ed08b4b38` | the wide list again | PHP: 10 red, 8 skipped, 3884 passed; pages: 1 red, 7233 passed; Larastan clean. Repaired since | `try-w16b-green13` (PHP), `try-w16b-green12` (pages and checks) |
| `5b986708d` (thrown away: the new tests with the old film maker and without the trigger) | red first | 22 red: 18 of C8 and 2 of the dropped copy for the right reason, 2 of C5 by a fault of the test | `try-w16b-red14` |
| `e41aeb4ec` (with main `fd6680e19`) | the wide list, all pages, checks | PHP: 3 red, 8 skipped, 4132 passed; pages: 7493 passed; Larastan, lint and format clean. The 3 were faults of tests (C5 twice, a number that was counted wrong) | `try-w16b-green15` |
| `8d64c1ea4` | the three files with the repaired tests, checks | 32 passed, Larastan, lint and format clean | `try-w16b-green17` |

### The parts, with their tests

| What | Test |
|---|---|
| Every voice and every picture is recorded in pieces, sound first; the gate waits for the sound; without a recorder the doctor may begin after half a minute and the office is told | `KeepRecordingTest`, `LiveKitRecorderTest` |
| Nothing before "Start", nothing of a patient who waits alone, nothing of a call that never began | `KeepRecordingTest`, `SealTest` |
| A piece is sealed, read back, and only then is the clear file gone; whatever breaks off, the next minute goes on | `SealTest`, `Wp16SealRaceTest` (C7) |
| Several files of one piece: the largest that opens is sealed. A larger one that comes later takes its place, the old file and the copies made of it go. One that is no film waits a week and is refused for a day before it goes. Of a deleted or shut recording nothing more is sealed | `SealTest`, `Wp16bSchemaTest` |
| While anything lies in clear, `clear_deleted_at` is empty and the health page is red; when sealing is out of order nothing is deleted and somebody is called once a day | `SealTest`, `RecordingsCheckTest` |
| Consent by voice, and a no in every way it can happen; "Confirmed" against the end of the clock (C5) | `SpokenConsentTest`, `Wp16bConsentRaceTest` |
| Taken back: the recording ends and is shut for everybody | `SpokenConsentTest`, `OpenPieceTest` |
| Who may watch, for how long, with which reason, with the PIN again; no way to a whole file; every viewing has its line first | `WatchTest`, `RecordingPagesTest` |
| A complaint opens the recording to the one who handles it and to nobody else, from its page and with a reason; the supervisor and operations hear the sound only | `RecordingComplaintTest`, `complaints.test.tsx` |
| The end of the time: picture first, sound later; a hold, an open complaint, request or review keeps it; the race of the end against a hold, a complaint, an incident, a request and a review (C8) | `DeleteOldRecordingsTest`, `Wp16bDeleteRaceTest` |
| A request after the time: three different people, nobody of the own side, the words gone with the person | `RecordingRequestTest` |
| Quality: the sample, never an own consult, passed on after days; the doctor sees points without a name | `QualityReviewTest` |
| Sound only for one speciality or kind of call (CR-10) | `RecordingRuleTest` |
| My data, deletion, legal hold | `CallRightsTest`, `CallTablesCoveredTest` |
| The booking leads to its recording, the console menu to the quality page | `WayToCallTest`, `console-quality-menu.test.tsx` |

## Where the code differs from the plan

- C8: a trigger of the database (`recording_needed` on complaints, incidents, requests and reviews) changes the row of the recording that the deletion locks. So the two wait for each other at both isolation levels, whatever code writes the case.
- `RecordingPieceSealed` may come twice for one piece: a larger file has taken the place of the first. WP-20b takes the last.
- A picture the browser sent as VP8 is made anew in a box of 960 by the joiner, so a small one is enlarged; H.264 is copied as it was sent.

## Not checked

- **Two browsers and a real recorder in one call**, and the pages of the recording in a real browser. After join-11.
- **The recorder and its sender from the compose file**, `infra/recorder/send-backup.sh` in the running container, and `scripts/check-recorder-reach.ps1`. After join-11. Until then nobody has shown that the recorder cannot reach the app, its Valkey and PostgreSQL.
- **20 rooms at once** (`load`). Only when the PC is free, on the word of the lead.
- `OwnQueuesTest` shows that each job has its own queue. That a finished piece is sealed within a minute beside a full queue was not measured.
- iPhone and Android recordings (codec, turned phone), mobile networks.
- The new Bangla has not been read by a native reader.

## Assumptions, to be confirmed

- By voice only an adult who may consent counts, and a manager of the family has to be in the room.
- A recording whose consent was taken back is opened by nobody and is not deleted by us at the end of its time until the lawyer has answered.
- Without a medical lead a review waits at most seven days, then it is passed on.
- The seconds of the consent talk do not count towards the five minutes of a call.
- Without a recorder consent by voice stays shut; the tick in the app is the way.

## TO CONNECT

| With | What | Where |
|---|---|---|
| WP-20b | reads the open bytes of a piece, begins with `RecordingPieceSealed`, ends with `RecordingFinished` | `Calls\Support\OpenPiece::bytes` |
| WP-25 | a machine for the recorder, its key that can only write to `intake`, the disk for the pieces | `infra/recorder` |

## FOR JOY

- For the lawyer: what happens to a recording whose consent was taken back during the call, and may it be deleted at once?
