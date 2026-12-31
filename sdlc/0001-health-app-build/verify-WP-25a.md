# Verify: WP-25a Backups with a restore that is proven, and what goes by itself

- Reads `plan-WP-25.md` with "As built". 25a-1 (the nightly deletion) is on main; this file speaks of 25a-2 on the branch `wp/25a-backups`.
- Everything ran on one PC, in containers of its own, with sample people. **No server, no real backup and no second machine was touched.**

## Open before real people use it

| What | Why it is open | Who closes it |
|---|---|---|
| A second machine that fetches the copies | None exists. Until then the copies die with the server | owner |
| A watcher outside | When the whole app is down nobody is told from inside | owner, group B |
| Copies hold a deleted person for up to 35 days | The privacy text has to say so | owner and lawyer |
| Somebody who has to look after dependants alone in the copy cannot be switched off | The database keeps the last adult of a family (003090). The door stays shut until a developer looks | main |
| A wait whose text failed three times stands still | As in any deletion, but here nobody can take the acceptance back | main |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| A copy can be restored, with its counts, its audit seals, its books, its keys and its files | `infra/local/backup/try.sh`, `RestoreCheckTest` |
| A restore goes into a new volume, never over one that lives | `try.sh` |
| Another key, another APP_KEY and a missing file are seen | `try.sh` |
| After a restore the app shuts itself, and stays shut until the deletions were done again | `RestoreDoorTest`, `ReplayTest`, `try.sh` |
| The files of the list of deletions are never cleared | `FilesCopyTest`, "never touches the list of deletions" |
| A missing or old copy turns the health page red, and every admin hears it | `WatchBackupsTest`, `BackupBookTest` |

## The four holes the security check found, each red first

| What was wrong | What it does now | Shown by (`ReplayWaitingTest`) |
|---|---|---|
| One application that was held or broke hid all others of the same night, because they share a run | The record is the key, with its login, papers and files. The others go; what stays gets no line "gone" | "keeps the papers of the application that is held, and erases the others of the same night"; "names the one application that breaks" |
| An application that was with the reviewers in the copy stayed there, also when its owner had taken it back | It goes again from every status, for all four rules. Only a legal hold stops it | "erases an application again whatever its review status"; "touches nothing of an application with the reviewers that is under a legal hold" |
| A child without a login was never erased after the wait, because nobody of the family had asked | A request of its own origin, which nobody can keep or take back | "goes the whole way for somebody of whom the copy knows no request", with a login and as a child; "can be kept or taken back by nobody"; "answers their sign-in as that of a number whose account was deleted"; `SwitchedOffTest`, "leaves the wait of somebody who came back with a copy as it is" |
| A deletion that was accepted in the copy already could still be kept or taken back, though the person had read that it was done | It gets the same origin, with its days as they were, once and only when an admin opens the app | "takes the way back also from a deletion that was already accepted in the copy, once, and keeps its days", with a login and as a child |

One text goes out with the new last day, also when the replay runs twice: the same whole-way test.

## What ran

| What | On commit | Result |
|---|---|---|
| Schema and races, on GitHub | 3466457f0 | 5801 passed |
| Unit, Architecture, Accounts, Foundation, on GitHub | 3466457f0 | 6410 passed, 1 red: a test of the sign-in table that closed a login without a deletion, which the database never lets stand. Put right in 4aeb78c07 |
| AI, Admin, Booking, Calls, Core, Dev, DoctorPortal, Doctors and the sign-in table, on GitHub | 4aeb78c07 | 6625 passed |
| All other tests of `tests/Feature`, the backups, types, lint, Larastan, on GitHub | 4aeb78c07 | 8140 passed, 1 red: `PayInvitesTest`, not of this package (see below) |
| `infra/local/backup/try.sh`, a real copy, loss and restore in containers of its own | the script of 5e014e49f, the app of 3466457f0 | 0 not ok |
| Counter-tests: one protection taken out after the other | 3466457f0 and before | each turned its test red |

`PayInvitesTest` is red on the first day of a month before 06:00 Dhaka: `PayInvites::stillPaid()` hands the start of the month to the database without
its time zone, so what was counted between 00:00 and 06:00 on the 1st is chosen, and the database refuses it. Nothing here touches it.
