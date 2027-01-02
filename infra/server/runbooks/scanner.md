# The scanner of uploaded files does not work

**When:** the line `scanner` of the health page is red, or people say that their file stays on "is being checked".
**How bad:** nobody loses a file and nothing dangerous goes out. What people sent waits: PDFs in the vault, PDFs of doctors, voice notes, files of the bank. Everything else works, photos too. So take your time, but not a day: a doctor cannot hear a voice note before the call.

1. What does the health page say?

   | It says | Go to |
   |---|---|
   | has not answered a worker for three minutes | step 2 |
   | the signatures of the scanner are too old | step 4 |
   | says clean to what it did not read to the end | step 5 |

2. `dc ps scanner scanner-updates horizon`. Is one not `Up`? `dc up -d` and wait two minutes, it reads its signatures first. Is `scanner` `Restarting`? Look why: `dc logs --tail 30 scanner`.
3. It starts again and again, and the log simply ends: it had too little memory. `docker inspect dorodi-scanner-1 --format '{{.State.OOMKilled}}'` says `true`. Put `SCANNER_MEMORY=4g` into `/etc/dorodi/server.env`, then `dc up -d scanner`. Has the server no 4 GB left, call the developer.
   One single file may also end it each time. Then it waits longer and longer by itself, up to an hour, and the others go on in between. You see it in `dc logs --since 1h horizon | grep 'gave no verdict'`: always the same number.
4. New signatures do not come: `dc logs --tail 30 scanner-updates`. It has to reach `database.clamav.net` on port 443 and ask names (DNS). After a change of the firewall: that. "cool-down" in the log: it asked too often and has to wait a day; do not start it again and again.
   The files go on by themselves once there are new ones, at most ten minutes later.
5. Somebody changed `infra/local/scanner/clamd.conf`, or the image is another one. `git status` and `git diff` show it: it needs `AlertExceedsMax yes` and the limits beside it. Put it back, `dc up -d --force-recreate scanner`. **Do not get around this line**: without it files that nobody read to the end count as clean.
6. Afterwards: the health page is green. The files that waited are looked at from the oldest on, about 200 in a minute at most.

**Never** hand a waiting file out past the app, and never write `clean` into the table. A patient in need can send the paper as a photo: photos are drawn anew and need no scanner.

**A file was stopped**, and the admins got a notice: `/admin/audit`, action `file.refused` (something was found) or `file.unchecked` (too large or too many layers inside), shows who sent it and what the scanner called it. The sender was told what to do. Nobody opens it, not to look either. It is deleted after `uploads.refused_keep_days`. Several from a doctor or the bank in a short time: tell the person that their computer may have a virus.

## Tried

On 2 January 2027 with the real ClamAV 1.5.5 on a machine of GitHub, with the two containers as `compose.yaml` has them and through our own client: ready after 12 seconds; the harmless test text found as it is, in a zip and in a PDF; files past a limit reported; without `AlertExceedsMax` the scanner is not believed; no way out (the same program that fetches in the other container fails here) and no place to write; new signatures fetched in seconds and taken by the running scanner in 8 to 12. Full use: 1.4 GB. Steps 2 to 5 of this page, a full memory, and the health page on a server were not walked.
