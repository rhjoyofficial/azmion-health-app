# Verify: WP-12 Booking and the queue

- Reads `plan-WP-12.md`. This is the part 12a (danger check, booking, form, consent, payment door, doctor and office pages); 12b and 12c add their own parts.
- Branch `wp/12a-booking`. PHP runs only in one-off containers on a copy of the branch, on test databases whose names begin with `dorodi_test_wp12a`.
- Output files are named without their folder: `H:/WORK/AZMION/wp08-scratch/out/<name>.txt`.

## Open before real patients

| What | Why it is open | Who closes it, and how one sees that it is closed |
|---|---|---|
| The voice recording in "my data" (decision 48) | On this branch `ExportBundle::addFile()` makes the whole export fail; the way that carries files is built in WP-18a (`addFile(section, fileId, name)` and `CarriedFiles`, branch `wp/18a-rights`). Until then the copy holds date and length of the recording and one sentence that says where it can be heard. | Whichever of WP-12a and WP-18a reaches `main` second. In one commit: the file goes in under a plain name without the name of a person; a test shows that the zip holds the recording, and that a recording removed by the patient, or after the years of the health record, is not in it; the interim sentence goes away. |
| `voice_notes.file_id` in the list of files in use | The clean-up of WP-18's vault deletes files that `Vault\Support\FilesPointedAt` does not name; without this row it could delete a recording. The class is on WP-18's branch only. | The same package as above, in the same pull request, with a test that the clean-up leaves the recording. |
| Words that were typed and not saved, when an idle session ends | The window warns two minutes before the end. After it "Sign in again" leaves the page, and what was typed is gone. Typing does not count as activity today, only a visit does. It is the window all pages share, so this package changes nothing. | The lead of the project, in a small package of its own after WP-12a and WP-23a are both on `main` (WP-23a brings `lib/page-activity.ts`, which knows when somebody typed): typing counts as activity, and the end of a session clears the history everywhere. A browser test types, waits and still has its words. |
| The danger signs, the helplines and the questions of the form | Sample lists; they need the signature of the medical lead (plan, "Nothing clinical is live before these are signed"). | The medical lead |

## Findings of the reviews while it was built

| Finding | What could have happened | State |
|---|---|---|
| The danger check and the times hold back the answer "sign in again" (`use-booking-visit.ts`), and with it the order to clear the history of the browser | On a shared phone "Back" could show the page of the patient before | Group A repairs it with a test that presses "Back" in a real browser; the head and the number of the run come here |
