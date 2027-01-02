# Release: a new version goes out

**When:** the owner has said yes to this version. Never on a Thursday evening, never alone, never while the clinic is full.
**Time:** 30 minutes. The website is shut for 2 to 10 of them.

The **very first** release: do part B before part A.

## A. Every release

1. The checks of this version are all green on GitHub. Somebody else has read the changes. Write the version into the release book, and beside it the one that runs now: `dc images app`
2. Is the database changed by this version? `git diff --stat <old>..<new> -- apps/server/database/migrations`. You see files: read what stands at the top of each, and have the developer on the line. A migration of a large table can block for minutes.
3. Build while the old one runs: `git fetch && git checkout <new>`, in `/etc/dorodi/server.env` set `APP_VERSION=<new>`, then `dc build`. You should see no error. Nothing has changed for anybody yet.
4. A fresh copy, and the last sealed piece of the running log:

   ```sh
   set -a; . /root/dorodi-backup/backup.env; set +a
   sh infra/local/backup/nightly.sh
   ```

   You should see `diff copy ...` or `full copy ...`. No copy, no release.
5. Nobody in a call? `art tinker --execute='echo DB::table("call_sessions")->whereNotNull("gate_opened_at")->whereNull("ended_at")->count();'` says `0`. Tell the duty doctor, then `art queue:close --force` ends the line of "a doctor now" and gives everybody the fee back. New people can still join until step 6, so go on at once.
6. **Shut:** `art down --retry=60`, then let the work in hand end: `dc stop horizon scheduler`. It waits for what runs, 16 minutes at most. Write down the time. It is the moment you can go back to.
   `docker exec -u postgres dorodi-postgres-1 pgbackrest --stanza=dorodi check` must end without an error.
7. **Change the database**, with the new version and nothing else running. Only `owner` may do it: it has the account that owns the tables, and the app itself does not.

   ```sh
   dc run --rm owner php artisan migrate --force
   dc run --rm owner php artisan db:seed --force
   dc run --rm owner php artisan core:partitions --months=24
   ```

   The third one makes the months of the large tables for two years ahead. The app cannot make one, and **without its month nothing can be written into the audit log**. The health page is red (`table_parts`) as soon as fewer than three months are left. No release for so long: run this line alone, it harms nobody. The first two end with `DONE` on every line. The second one brings new settings, rights and words. It makes no logins and can run again. **An error:** part D, now.
8. **Start:** `dc up -d`, then `docker tag dorodi-app:<new> dorodi-app:current` (the weekly restore works with that name), then `dc ps`: all `Up`, none `Restarting`. `art restore:door --start; echo $?` says `0`. `art horizon:status` says `running`.
   From `art down` to `art up` the watch is silent on purpose ([watch.md](watch.md)). Forget step 9, and only the watcher outside tells you.
9. **Open:** `art up`
10. **Look for ten minutes** (the line `scanner` of the health page needs up to five, it reads its signatures first; until then uploaded files say "is being checked"): the website, one sign-in with a code, one booking up to the page of the bank, the health page all green, `art queue:failed` says none, `dc logs --since 10m app horizon | grep -ci error` says `0` or something you know.
11. Write into the release book: when shut, when open, what was strange.

## B. Before the very first start

- [x] **Database hardening (package 25h) is built and proven**, 2 January 2027, 13:30, both times on a test system and not on a server:
  - An empty database made as on a server, all 196 migrations, then a real sign-in with the account of the app: it owns nothing, and every way it must not go was shut.
  - The lists of seals on a store that locks: nobody could delete one or shorten its time.
- [ ] **Still open: which company holds the locked storage for the lists of seals.** Without it the health page is red (`seal_lists`) and no server with real patients starts.

0. **Is the server large enough?** The most each part may take (`mem_limit` in the two compose files), in MB:

   | Always | | | Only while it works | |
   |---|---|---|---|---|
   | horizon | 4096 | | recorder | 2500 |
   | postgres | 4096 | | film-cutter | 2560 |
   | app | 3072 | | film-joiner | 2560 |
   | **scanner** | **3072** | | **scanner-updates**, a minute each time | **1536** |
   | garage, livekit, valkey | 1024 each | | | |
   | scheduler, web, pdf, ai, reverb, two small ones | 2880 together | | | |
   | **sum** | **20288** | | **sum** | **9156** |

   Together 29,444 MB, and 24,836 before the scanner came. These are ceilings and not what they use, so 16 GB can do for the first weeks; but nothing protects the server when many parts are full at once. With `free -m` on a full day under 2 GB "available": a server with 32 GB. The scanner was measured on 2 January 2027: 1.0 GB all the time, 1.4 GB at its fullest with files past the limits, and 0.85 GB for the fetcher while it tries new signatures. So count 1 GB of it as gone for good.
1. **`/etc/dorodi/server.env`** (only root reads it). It begins as a copy of `infra/server/server.env.example`, which says what each line is. `python3 scripts/check-server-env.py /etc/dorodi/server.env` must say `OK`. Then `mkdir -p /var/log/dorodi` and `dc build`, and `docker tag dorodi-app:<version> dorodi-app:current`. All keys drawn new, none from a PC, all on paper at two places: [lost-keys.md](lost-keys.md).
   - `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...`, `DEV_MESSAGES=false`
   - Two accounts for the database, with different passwords: `DB_USERNAME` for the app, `DB_OWNER_USERNAME` for the steps with `dc run --rm owner`.
   - `TRUSTED_PROXIES` is the address of the web server in front. **Empty, and all visitors look like one**: after a few sign-ins nobody gets in any more.
   - `AI_REQUEST_SECRET` and `AI_ANSWER_SECRET`: two **different** values of 32 characters or more, else the AI service does not start.
   - `LIVEKIT_RECORDER=true`, `PAYMENTS_GATEWAY=sslcommerz`, `SMS_GATEWAY` the name of the company.
   - `PAGE_POLICY=report`, see part C.
   - `SCANNER_HOST=scanner`. Empty, and no uploaded PDF or voice note is ever handed out ([scanner.md](scanner.md)). Is its version still supported? The page says where to look.
2. **All containers share one folder `storage/framework`**, or `art down` shuts only one of them.
3. **The database:** the image with the program for the copies, started with `init: true` (else dead little processes pile up), then the list "For the owner" in `infra/local/backup/README.md`, every point of it. `setup.sh` comes after `dc up -d postgres`. The file `/root/dorodi-backup/app.env` is for the weekly look at a restored copy and holds no key of the owner account: `grep -E '^[A-Z]' /etc/dorodi/server.env | grep -vE '^(DB_OWNER|GARAGE|RECORDER|S3|LIVEKIT)' > /root/dorodi-backup/app.env; chmod 600 /root/dorodi-backup/app.env`. The buckets: `dc up -d garage`, then `sh infra/server/buckets.sh`. Also the second machine and the watcher outside. The watcher asks for `/bn` **and** `/up`, because `/up` answers also while the app is shut.
4. **The seal of prescriptions.** The secret goes into the file, the public part onto the screen:

   ```sh
   echo 'RX_SEAL_KEY_ID=rx-2027-1' >> /etc/dorodi/server.env
   docker run --rm dorodi-app:current php -r '$s = random_bytes(32); echo "RX_SEAL_SECRET=", base64_encode($s), "\n"; fwrite(STDERR, "public: ".base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($s)))."\n");' >> /etc/dorodi/server.env
   ```

   The public part goes into `apps/server/database/data/rx-seal-keys.php` as `'rx-2027-1' => '<public>'`, by a normal change of the code. Without that line the app takes the key for no key. No line there is ever taken out.
5. **The store for the lists of seals** (`SEAL_LISTS_...`). Every night the app writes down what was signed, in a place where nobody can change or delete it, not even we. Our own Garage cannot do that: it takes the day of the lock and forgets it.
   - At a company that offers **object lock** (not on our server): a bucket of its own, made **with object lock switched on**. Not every company can switch it on later.
   - A key for this one bucket that may: write, read and list objects, **set and read the retention of an object**, read the object lock of the bucket. Not: delete, or change the bucket.
   - The app gives each list its day by itself: as long as the audit log is kept (setting `retention.audit_logs.years`, 7 years). Before that day nobody gets rid of it, and the company is paid for it. It is a few kilobytes a night.
   - You should see: the line `seal_lists` of the health page green. It asks the store, not our settings. After the first night with a signed prescription, `art prescriptions:verify` ends with `verified`. `ListNotLocked` there: the store took the list and would have let it go again. Another bucket, or another company.
6. The AI service and the PDF service have no way out and no way in but from our app. On a Linux server a container may still reach programs of the machine itself: **set a rule in the firewall and try it** (`dc exec ai` asks the address of the machine, and must get no answer). The AI service on another machine: only with TLS and a checked certificate.
7. Migration `025005` stops when a change of a retention time is planned for later. Settle that change first. `024016` blocks the audit log while it runs, so the app stays shut.
8. **The sample mode is on by default.** Switch it off: setting `system.sample_mode`. On a real server there are no sample people.
9. **The first admin.** The seeders make no login, and `/admin/staff` needs an admin. So once, by hand, with the person beside you and their phone in their hand:

   ```sh
   art admin:first 01XXXXXXXXX "Name of the person" --mail=name@example.invalid --reason="first start of the system"
   ```

   This changes nothing. Compare the last three digits with the phone, then **read the whole number again**: whoever holds it becomes the admin. Then the same line with `--do` at the end. You should see `Done.`, and the invite comes by SMS. The person goes to `/admin/sign-in` **within one hour**, types the code from the SMS and sets a PIN.
   - The hour ran out before the first sign-in: the same line with the same number opens it again.
   - It went to a wrong number: shut the app at once (`art down`) for one hour. After that nobody gets in with it any more. The command makes no second admin, so the developer then starts again with an empty database: nothing is in it yet.
   - From then on the command refuses for ever. The next two admins come through `/admin/staff` the same day, because the house needs three ([admin-back.md](admin-back.md)).
10. **Stays off until somebody has signed for it:** `services.lab_reports_open`, `helper.rewording`, `rx.signing_enabled` (all three are off when new). Orders of medicines have **no switch**: they are closed as long as no pharmacy stands under the partners.
11. **No real patient** while the map of personal data still names something as not built: `grep -c "'implemented' => false" apps/server/database/data/person-data-map.php` must say `0`. On 1 January 2027 it says 6.

## C. The first week

- **Day 1 to 7, `PAGE_POLICY=report`.** Browsers stop almost nothing and only tell. Every morning:

  ```sh
  dc logs --since 24h app | grep 'page policy' | sort | uniq -c
  ```

  Each line names a rule, a page and where the thing came from. `chrome-extension` or the like comes from the visitor's own browser: leave it. One of **our** pages with `inline` or a strange address: the developer looks, before day 8.
- **Day 8: `PAGE_POLICY=strict`**, `dc up -d app`. Open the website, a film, a PDF in the vault, the page of the bank and one test call, with the console of the browser open. Nothing is stopped. Something is: back to `report`, and tell the developer.
- **Nights:** the nightly deletion only counts in its first night. Read `/admin/deletions` the next morning. A number that looks too high: call the developer before the second night.
- **The first restore** on this server at real size, with a clock: [restore.md](restore.md).

## D. Going back

1. Shut (A6), if it is not shut yet.
2. **No migration in this version:** `git checkout <old>`, `APP_VERSION=<old>`, `dc up -d`, `docker tag dorodi-app:<old> dorodi-app:current`, `art up`. Done.
3. **With a migration:** never `migrate:rollback` on real data. The old version may not know the new rows. Ask the developer whether the old code runs on the new database. Yes: `art messages:run --finish` first (it ends messages that the old one cannot send), then as in 2.
4. No: [restore.md](restore.md) to the time of A6. Everything since then is lost. So decide in the first ten minutes, while nothing has happened yet.

## Tried

On a PC, 1 January 2027, in one container with sample data: `down`, `migrate --force` (nothing to do), `db:seed --force` a second time, `up`, `queue:close --force`, `queue:failed`, `horizon:status`, `restore:door --start`; that the website says 503 and `/up` still 200 while it is shut; the seal pair of B4, and that the app takes it only with its public line; the strict policy on about 325 pages and in a call, with nothing stopped. B9 is walked by `AdminFirstTest` at every change of the code, up to the staff page, and two at the same moment make one admin. Under `dc`, on a PC with a made-up `server.env` and an empty database: the build, A7, `dc up -d` without the recorder, the web server in front with certificates of its own, and that the account of the app is refused when it wants to change a table or make an account. Not tried: a real migration with data, real names and certificates, the firewall, the recorder and a call, `app.env`, a real bank, a real SMS, and part D.
