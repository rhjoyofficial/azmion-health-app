# Verify: WP-02 Core kit (`app/Core`)

- Change folder: `sdlc/0001-health-app-build/` · reads plan-WP-02.md accepted 12 Dec 2026 (Joy: "resume the BioHealth work, accept plan, proceed")
- Branch checked: `wp/02-core-kit` at 7a185fd (code) · PR: opened after the verifier
- Checked on Joy's PC, 12 Dec 2026, about 15:00 to 16:40 Dhaka (verifier after). Departures from the plan: plan-WP-02.md, section "Departures during the build" (14 items).

## Checks run

| Check | Command | Expected | Result |
|---|---|---|---|
| All checks, one command | `pwsh scripts/check.ps1` | exit 0 | exit 0, "ALL CHECKS PASSED" at 7a185fd (`evidence/wp-02/check-2026-12-12.txt`) |
| JS lint + format | `pnpm check` (Vite+) | clean | 73 files formatted, 0 lint errors in 64 files |
| TypeScript | `pnpm types:check` | 0 errors | 0 errors |
| Build | `pnpm build` | succeeds | succeeds |
| PHP style | `vendor/bin/pint --test` | clean | PASS, 281 files |
| Static analysis | `vendor/bin/phpstan analyse` (Larastan level 7) | 0 errors | `[OK] No errors` |
| Tests on PostgreSQL 18 | `php artisan test --parallel` | all pass | **1,002 passed (18,737 assertions)**, 35.2 s (WP-01 ended at 80) |
| CI (GitHub) | `ci` workflow on PR #5 | green | first run failed: FileStore tests need real S3 and CI had none; `scripts/ci-garage.sh` now starts Garage 2.6 with the 9 test buckets (rehearsed locally first); run 48977898175 green, `Tests: 1002 passed (18737 assertions)` |
| Repeat runs | full suite twice on a fresh database | same result | second run passes (proves `CREATE OR REPLACE` functions; one flaky test found and fixed, 020e3d9) |

## Proof items from the plan

1. **Money** (`tests/Unit/Core/Money`): half up with integers only (499 at 750 bp = 37), every boundary (exact .5, 0 bp, 10000 bp, near `PHP_INT_MAX` refused), split fee + rest = total over a random loop of totals and rates (15,894 assertions in the Time + Money files), "1,250৳" Latin and Bangla digits, "BDT 1,250" for prose. Architecture scan: no `float`, float cast, float literal, `round`/`floor`/`ceil`/`number_format` in `Core/Money` or `Core/Ledger`.
2. **Ledger unbalanced refused by the database** (raw SQL, bypassing the app), literal output:
   `[ledger] raw unbalanced entry, COMMIT refused with: SQLSTATE[23514]: Check violation: 7 ERROR:  journal entry 01a2698c-... is unbalanced: debit 500 <> credit 499`
   Also refused by the app first (`UnbalancedEntry`), mixed books refused, UPDATE/DELETE on entries and lines refused.
3. **Parallel postings:** `[ledger] parallel: 6 workers, 360 entries committed, deadlocks 0, balances {...}`; balances equal what the workers posted and equal a recompute from the lines. With the lock ordering removed for one run, the test failed with `SQLSTATE[40P01] deadlock detected` (restored).
4. **Append-only refused by the database:** `audit_logs`, `access_logs`, `audit_seals` (UPDATE and DELETE on the parent and directly on a partition; TRUNCATE on the parents), `setting_changes`, `journal_entries`, `journal_lines`: each raises `append-only table ...: UPDATE refused` from `core_refuse_change()`.
5. **Seal check fails after tampering:** a row changed (trigger disabled inside the test as the owner) or removed makes `audit:verify-seals` exit non-zero and name the day; clean data passes. With the row-hash check switched off, the "row was changed" test failed (restored).
6. **Personal values never stored raw:** the audit row JSON is searched for the raw phone/name/health value: absent; stored as `hmac-sha256:<hex>` with `AUDIT_HMAC_KEY` (refused when missing, short, or equal to `APP_KEY`); setting values shown in clear (test "shows old and new setting values in clear").
7. **Idempotency replay:** same key + same body returns the stored answer with `Idempotent-Replayed: true` and the handler ran once; different body 409; request still running 409; errors release the key; expiry after `api.idempotency_hours` on the test clock; keys isolated per user; prune removes expired rows.
8. **File encryption round trip** (real Garage): stored bytes differ from and do not contain the plaintext; read returns the original; wrong type (an .exe named .pdf) and oversize refused; signed link works before expiry, fails after (test clock) and with a tampered signature; deleted file not served; test buckets hold 0 objects after the run.
9. **Settings fallback and effective date:** doctor > speciality > area > role > global > default; a future `effective_from` not served before its time, served after (test clock); invalid values refused; cache never serves an uncommitted value (rollback tests fail when the guard is disabled).
10. **Partitions:** rows at 2027-01-31 23:59:59.999 UTC and 2027-02-01 00:00 UTC land in their own monthly partitions; a month without a partition is refused (no DEFAULT partition).
11. **Architecture rules really catch problems:** one planted file per rule; 7 failed (strict types, final, ledger models, audit models, clock calls, float in money, table names), 13 passed again after removal (`evidence/wp-02/planted-violations-2026-12-12.txt`).
12. **Migrations reverse:** on the dev database `migrate:fresh --seed`, then `migrate:reset` to zero: 1 table left (`migrations`) and 0 of our SQL functions (only the extensions' own); `migrate` again; `CoreSeeder` twice gives the same counts (9 setting definitions, 16 accounts, 2 templates). `core:partitions` idempotent, `audit:verify-seals` exit 0, schedule lists the seal, verify, partitions and prune entries.
13. **Browser:** sign-up, email verification through the signed link with the UUIDv7 id, log out, log in: all work (`evidence/wp-02/browser-check-2026-12-12.md`).

## Problems found and fixed during the build (tests first where code changed)

1. Step 1: the profile form typed the user id as `int` (4 tests failed); now `string`, TS `User.id` too.
2. A settings audit test was flaky (rows at one frozen test-clock instant have no order); the test now moves the clock (020e3d9).
3. Two test files declared the same global helper; the full suite crashed. Renamed; trap in CLAUDE.md.
4. The lead's brief asked envelope encryption for clinical-docs and recordings; spec/01 9.1 says bucket encryption. Corrected; bucket `health-videos` added (spec/02 CHECK lacked it).
5. Security reviews of the file checks (3 rounds): PDF active-content check rebuilt as a tokenizer (object streams decoded with caps, fail closed `pdf_unreadable`, xref offsets must land on object headers the check read, direct or verified indirect `/Length`, filter parameters direct only, only whitespace before `%PDF-`, polyglots refused, download name from the real type, password-protected PDFs `pdf_encrypted`). Real sample of 150 PDF paths from Joy's work folders (92 distinct files; the rest are byte-identical copies, counted twice in the 144): 144 clean, 6 password-protected bank statements refused as `pdf_encrypted`; a CamScanner phone scan accepted.
6. A stale `public/hot` made every page blank in the browser; removed; trap in CLAUDE.md.
7. Verifier round 1 (tests 5f98545 failed first, fix f64dd86):
   - D1 HIGH: `timestampTz()` makes `timestamp(0)`; idempotency matched its owner by a microsecond time, so under the real clock nothing was stored and a retry ran the handler again. The owner is now a random `lock_token`.
   - D2: settings changes counted from up to 0.5 s later (same rounding).
   - Every time column is now `timestamptz(6)`, and `SchemaConventionsTest` fails the build on any other kind (35 columns failed it first).
   - D3: TRUNCATE is now refused on the ledger tables, `setting_changes`, `notifications` and every partition the Partitions tool creates.
   - D4: `MoneySplit` can only be built by `MoneySplit::of`; the rules now also catch `new DateTime*()`, `Carbon::parse('now')`, `date_create()`, and `/`, `**` in money code.
8. Security review round 3 on the PDF check (tests 1ed1d6e, fix acc1d45): each object stream is now resolved the way a reader does it; the xref caps are checked before any row is decoded; a PDF without a usable xref is refused. On the real sample: 144 clean, 6 `pdf_encrypted`, 0 unreadable.

## UI
None in this WP (the kit has no screens or routes). Sign-in screens checked only for the users key change (item 13).

## Verifier subagent (fresh context)

- Round 1 at 90afea4: **NOT VERIFIED** (D1 idempotency under the real clock; D2-D4 above). Everything else passed its own re-run: money near `PHP_INT_MAX` and 200,000 random splits (0 bad), the ledger refused by raw SQL, UPDATE/DELETE refused on the 6 append-only tables, tampering caught by the seal check, file encryption against Garage, partition boundary, 7 planted rule violations, migrations reverse.
- Round 2 at ca69581: **VERIFIED.** It re-checked D1-D4 under the real system clock:
  - Idempotency: `claim2 same body: Replay status=201`; a stale claim cannot complete over its successor; through the HTTP kernel the handler ran once.
  - Settings: 20 rounds of set-then-get, 0 mismatches.
  - TRUNCATE: refused on every history table and on new partitions.
  - Rules: 11 planted violations caught.
  - `check.ps1` exit 0; migrations reverse; seeders idempotent; test buckets 0 objects.
  - PDF check: 23 hostile files tried, 22 refused; all 10 honest files accepted.
  It also raised:
  - Medium: a PDF whose trailer `/Root` points at a free object, with the catalog hidden in image bytes, was accepted.
  - Minor: rule gaps (aliases, `getdate`, `fmod`, ...).
  - Doubt: `javascript:` links were allowed.
- After round 2, all fixed test-first:
  - Rule gaps: 1381d36, the plants caught.
  - `/Root` and `/Info` must resolve to an in-use object the check read, and `javascript:`, `vbscript:`, `data:` and `file:` links are refused: tests abf44a9 (23 failed first), fix c19203d.
  - Real sample unchanged: 144 clean, 6 `pdf_encrypted`.
  - `check.ps1` green at c19203d.
- Round 3 at 1d0fd03 (delta only): **NOT VERIFIED.**
  - Medium: `/Root` given as a compressed (type 2) entry in an object stream that was read but does not hold it; pdf.js repaired the file and ran the script.
  - Medium: a script link hidden past the 4 KB decode cut (padding, line joins).
  - Low: UTF-16LE links; a few more clock/money rule forms.
  - Passed: the round-2 attack and 7 variants refused; 14 encoded script-link forms refused; honest PDFs accepted; 6 creative rule plants caught.
- After round 3, test-first:
  - Rules: 4f60d67.
  - PDF (tests a45ae65, 27 failed first; fix 1cd074a): every compressed entry must be listed in its object stream at its index; links decoded whole and allowed only for http, https, mailto, tel (also `/Base`); UTF-16LE/BE decoded; non-string link values refused.
  - Sample unchanged: 144 clean, 6 `pdf_encrypted`.
  - `check.ps1` green at 1cd074a.
- Round 4 at 7921d85 (delta only): **NOT VERIFIED.** All four round-3 findings now refused (padding, line joins, UTF-16LE, type 2 at the wrong index, two streams claiming one object, non-string links); honest files accepted; 7 rule plants caught. New Medium of the same class: a catalog without `/Pages` (or `/Pages null`, or a bad `/Kids`) makes pdf.js 6.5 rebuild the file from raw bytes and load a catalog with a script hidden in image data. Low: an escaped `\!` in a date format.
- After round 4, the class is closed instead of the variant (tests ffe0729, 76 failed first; fix afc7f52; rule 5f59189): object headers, `trailer`, `xref`, `startxref` hidden in raw stream bytes, strings or comments are refused (`PdfHiddenStructure`, split-safe); only the last `startxref` may exist; `/Root` must be a catalog whose `/Pages` resolves; brackets must match in object syntax; link check on any string after `/URI` or `/Base`. Real sample: 92 distinct files, 86 clean, 6 `pdf_encrypted`, no new refusal; slowest 3.1 s (8.7 MB). `check.ps1` green at afc7f52.
- Round 5 at 9d97b0f (delta only): **NOT VERIFIED.**
  - Passed: the round-4 repair attacks refused; 12 new hiding variants either refused or harmless in pdf.js 6.5, MuPDF 1.28 and pypdf 7.1; honest files accepted (18.8 MB, 40 pages, in 0.28 s); clock rule plant caught.
  - High: an object stream's header offsets were never matched to the objects the check read, so an offset into a string or comment smuggled an OpenAction script that all three readers expose without repair.
- After round 5 (tests 3056ca3, 10 failed first; fix 7a185fd): every header offset must land on the k-th top-level value the check read, one to one in order; exactly 2N numbers before `/First` and N values after. An offset on whitespace or a comment just before its object is accepted (readers land on the same object). Sample: 86 clean, 6 `pdf_encrypted`, the 24 files with object streams pass. `check.ps1` green at 7a185fd.
- Round 6 at a288f0d (delta only): **VERIFIED.**
  - Both round-5 repros refused (`object 6 does not start where its object stream header says`; `fewer objects than its header lists`). All three readers expose the script from those files, so the refusal matters.
  - 8 new object-stream ideas: `/First` inside a comment, `/N` too large, a stream inside an object stream, swapped indexes refused; `/Extends` chains, duplicate definitions, generation tricks accepted with no script in any reader.
  - Honest files: 8 of 8 PyMuPDF / pypdf files with object streams accepted; 1,500 pages in 149 ms.
  - No reader repaired any file (pdf.js 6.5.438, MuPDF 1.28.2, pypdf 7.1.1).

## Not checked
- Real SMS, push and email providers (log channel only); antivirus scan, image re-encode, EXIF strip and the PDF rewrite (CDR) step: upload WP. Bytes inside image and other binary PDF streams are not read by the kit check: the upload WP must run antivirus + CDR before a vault file is marked available.
- The restricted database user (INSERT/SELECT only; no TRUNCATE on partitions): deploy WP.
- Horizon queue names beyond `default` (`maintenance`, `critical`): jobs run on `default` until the queues WP.
- `AccessLogger` with real roles: refuses until WP-03/WP-04 set `AuditContext` roles.
- A posting's source has no unique key: double posting must be guarded by each module (payments WP).
- PDF repair behaviour of PDFium / Chrome / pdf.js on crafted files (pypdf only). `unserialize()` can build a `Money` without its constructor: never unserialize untrusted data.
- A `/Length` kept inside an object stream is refused (since round 2). The spec allows it; Ghostscript output may use it (not tested: Ghostscript not installed). The upload WP must measure false refusals on real uploads and resolve such lengths if they appear.
- Load: settings cache and audit seal timing at 10x volume (seal verify re-hashes every row; switch daily runs to `--since` at volume).
