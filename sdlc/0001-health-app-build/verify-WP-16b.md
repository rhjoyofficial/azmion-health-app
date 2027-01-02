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
| `61cc82de5` | the repairs of the first full round (20 reds): core, calls, education, foundation; accounts, sample, pages of the design list, perks race; checks | 3820 passed, 49 skipped, 1 red; 3119 passed, 3 skipped, 1 red. The two reds are list gaps that `wp/join-11` had repaired already. Larastan, lint, format clean | `try-w16b-green19b`, `try-w16b-green19a` |
| `356217d61` | the five files that lay clear files into the store, each test 20 times | with the repair 920 passed; without it 104 of 920 red: the test processes deleted each other's files | `try-w16b-r20new`, `try-w16b-r20old` |
| `2ee3ffad8` | red first: the joiner says that it is free half a second after a film, like the real one | 9 red (the second film is missing), 16 passed | `try-w16b-red20` |
| `9603a1706` | calls, health, architecture, checks | 633 passed, 7 skipped; Larastan, lint, format clean | `try-w16b-green21` |

### With a real recorder, 31 December

On the PC, tree of `wp/join-11` (`2a8ebf324`) with the repairs below. Every service came from `infra/local/compose.yaml`, in a project of its own with its own database, store and keys. Two pages in Chrome with a made-up camera and microphone. Logs: `out/w16real-*.txt`.

| What | Result |
|---|---|
| A call of 6 minutes, the consent given before | In all 12 samples both got the whole sound (500 pieces in 10 seconds). Both pages said "recorded" in each of them. The recorder took at most 28 % of one core and 280 MB |
| Its recording | 8 pieces, two for each voice and each picture, all sealed, no gap. `ready` 15.5 s after the end, nothing left in `intake` |
| Watching | Patient and doctor: PIN, then both films with picture and sound; at 5:20, in the second piece, they stood 0.13 and 0.18 s apart. The films came 36 s after the first press, 5 s after the press of the second person |
| Strangers | Another patient and another doctor: 404 for the page, "play" and the address of the film. Not signed in: sent to the sign-in, 401 for "play". A changed address: 403 |
| The line in the log | One for each viewing (PAT `patient_replay`, DOC `consult_doctor`), ended after five minutes of silence. The refused ones leave none (decision 35) |
| Consent by voice | Nothing recorded during the talk; "agreed", asked again on the recording, confirmed; both voices are on it from 1.3 s on. Then the consult began |
| Consent taken back in this call | Both out at once, 4 pieces sealed, nothing in `intake`. Kept and locked, as decision 24 says: 404 for patient and doctor, before and after the recording settled. It settled after 18 minutes on a loaded PC, 15 of them the rule (`booking.doctor_drop_hold_minutes`); the decision was `to_office` |
| `send-backup.sh` in its container | Store away: the file stays in `/backup`. Store back: sent, then deleted there. A file younger than a minute stays. Its key cannot read, list or write into another bucket (403) |
| `check-recorder-reach.ps1` | All 20 lines as they must be: only the call server, its Valkey and the store answer |

What it found, all repaired:

1. **The second film did not come.** Between two films the joiner's sign is gone for half a second; the next job came into that moment and gave up, and the copy lay still for a quarter of an hour. Now it waits up to 5 seconds, outside of any transaction, and a copy that finds nobody is sent again every minute.
2. **A fresh local setup gave the recorder the id of the first key,** so the store refused all its files (`scripts/setup-local.ps1`).

**Seconds between "Start" and the first sound on both sides,** three calls each, the processor of the PC at 77 to 100 %: with the recorder 4.2, 6.0 and 6.8; without it 2.4, 2.6 and 6.2 (at 100 %). The recorder needs about 0.9 s until it runs. Before that 0.6 to 3.4 s pass until our server asks for it: noted for WP-26. These numbers say nothing yet about a real server.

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

- **The journey was not walked on the last commit.** It ran on the tree named above; the six minute call before the repair of the joiner, the watching and the consent after it. No test in the suite walks it: the scripts lie outside the repo.
- **The seconds until the first sound on a quiet machine.**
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
