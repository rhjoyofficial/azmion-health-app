# Verify: WP-12 Booking and the queue

- Reads `plan-WP-12.md`. This is the part 12a (danger check, booking, form, consent, payment door, doctor and office pages); 12b and 12c add their own parts.
- Branch `wp/12a-booking`. PHP runs only in one-off containers on a copy of the branch, on test databases whose names begin with `dorodi_test_wp12a`.
- Output files are named without their folder: `H:/WORK/AZMION/wp08-scratch/out/<name>.txt`.

## Open before real patients

| What | Why it is open | Who closes it, and how one sees that it is closed |
|---|---|---|
| The voice recording in "my data" (decision 48) | On this branch `ExportBundle::addFile()` makes the whole export fail; the way that carries files is built in WP-18a (`addFile(section, fileId, name)` and `CarriedFiles`, branch `wp/18a-rights`). Until then the copy holds date and length of the recording and one sentence that says where it can be heard. | Whichever of WP-12a and WP-18a reaches `main` second. In one commit: the file goes in under a plain name without the name of a person; a test shows that the zip holds the recording and that an erased one is not in it; the interim sentence goes away. |
| The danger signs, the helplines and the questions of the form | Sample lists; they need the signature of the medical lead (plan, "Nothing clinical is live before these are signed"). | The medical lead |
