# Verify: WP-09 Admin core (settings editor, rule data, brand settings CR-12, coverage areas, CMS, roles and staff admin)

- Change folder: `sdlc/0001-health-app-build/`. Reads plan-WP-09.md (accepted in advance by delegation, 13 Dec 2026; the departures are in its sections "Departures during the build", steps 1, 4 and 5).
- Branch checked: `wp/09-admin-core`, worktree `H:/WORK/AZMION/healthcare-app-wp09`. Opened by step 6 (the round trip below) on code head **6964e39**; step 7 fills the rest of this file (checks, proof items, verifier rounds).
- Checked on Joy's PC on 21 Dec 2026. PHP ran only in one-off containers of this worktree (`run --rm --no-deps`, its own vendor volume `dorodi_vendor_wp09`), never in the shared `app` container. The round trip used its own scratch database; the dev database (`dorodi`) and the `dorodi_test_*` databases were not touched.

## Round trip (step 6, scratch DB `dorodi_wp09_roundtrip`, never the dev DB)

Script: `apps/server/storage/app/private/roundtrip/run.sh` (git-ignored, the WP-07 `run.sh` extended), started with `sh H:/WORK/AZMION/wp09-scratch/rt.sh sh storage/app/private/roundtrip/run.sh`. `rt.sh` is `wp09-scratch/dc.sh dorodi_wp09_roundtrip` plus a file cache, file sessions, a sync queue, log broadcast and log mail for that container only (the dev `.env` points the cache, queue and sessions at the shared Valkey: a scratch run would put scratch values in the dev cache, and the dev horizon, which reads the dev database, would run scratch jobs). The helpers beside `run.sh`: `serve.sh` (starts `php -S`), `lib.php` (the browser client), `signin14.php` (the WP-07 sign-in, unchanged), `browser.php` (item 3), `snapshot.php` (item 4), `fn.php` (items 6 and 7), `counts.php`.

How the browser path is scripted: real HTTP on `php -S` (NOT `php artisan serve`: serve strips the environment, so its child reads `.env` and the dev database; `php -S` inherits `DB_DATABASE=dorodi_wp09_roundtrip`, and Dotenv never overrides a variable that is already set). Each sign-in takes the code from the message log, then the sample PIN, as WP-07's `signin14.php`. A page's first load is HTML (the Inertia version is read from its `data-page`); every visit and write carries what Inertia sends (`X-Inertia`, `X-Inertia-Version`, `X-Requested-With`, `X-XSRF-TOKEN` from the `XSRF-TOKEN` cookie, the page as `Referer`); a write follows its 303 with a GET as XHR does; the setting and brand previews go as `kit/admin/request-json.ts` sends them; a write answered with the problem `step_up_required` is sent again after `POST /step-up {pin}`, as `kit/auth/step-up-dialog.tsx` does. Every answer is read back from the database. Phones are masked; no PIN, code, cookie or token is printed.

The commands `run.sh` runs, in order (all inside the one-off container, so every one reads `DB_DATABASE=dorodi_wp09_roundtrip`):

```
0   php artisan tinker --execute="echo DB::connection()->getDatabaseName();"   (stops unless dorodi_wp09_roundtrip)
1   php artisan migrate:fresh --seed --force --no-interaction
    php artisan sample:seed
2   php -S 127.0.0.1:8099 (public/), then php signin14.php                     (the 14 logins)
3   php -S 127.0.0.1:8099 (public/), then php browser.php                      (3a to 3e, the item 4 admin changes, 3b after its instant)
    php artisan tinker: SettingsService int(...) and brandVersion() in a fresh process
4   php snapshot.php before; php artisan db:seed --force --no-interaction; php snapshot.php after
5   echo RESET | php artisan sample:reset
6a  php fn.php; php artisan migrate:rollback --step=9 --force; php artisan migrate:status; php artisan migrate --force; php fn.php
6b  php artisan migrate:fresh --seed --force --no-interaction; php artisan sample:seed; echo RESET | php artisan sample:reset;
    php fn.php; php artisan migrate:rollback --step=9 --force; php fn.php; php artisan migrate:status
7   php artisan migrate --force; php fn.php; php artisan migrate:status; php artisan sample:seed; php -S + php signin14.php
```

`fn.php` compares `md5(pg_get_functiondef(...))` of each function now with the body the WP-02 migration writes (`2026_12_10_000500` for `core_settings_money_check()`, `2026_12_10_000600` for `core_rule_sets_guard()`: the function is created from the migration's own SQL inside a transaction that is rolled back, so the md5 is of the same `pg_get_functiondef` text), and counts the `zz_row_version` triggers on `roles`, `staff_profiles`, `cms_entries` and `areas`. `snapshot.php` prints the counts and the md5 lines of item 4. The `sample:seed` tables are cut to their last lines by `run.sh`.

Run 4 (the passing run, code head 6964e39), as printed (only the `Container ... Creating/Created` lines of docker compose and colour codes taken out; output file `wp09-scratch/out/S6-run-4.txt`):

```
=== 0 which database
DB::connection()->getDatabaseName() = dorodi_wp09_roundtrip
cache=file queue=sync session=file broadcast=log mail=log

=== 1 migrate:fresh --seed --force --no-interaction
  Database\Seeders\Accounts\ConsentDocumentSeeder .................... RUNNING  
  Database\Seeders\Accounts\ConsentDocumentSeeder ................. 12 ms DONE  

exit=0
counts (after migrate:fresh --seed, dorodi_wp09_roundtrip): users 1, roles 15, permissions 182, role_permissions 675, staff_profiles 0, setting_definitions 215, settings 0, setting_changes 0, areas 9, rule_sets 0, helplines 0, cms_entries 0, cms_entry_versions 0, message_logs 0, device_sessions 0, audit_logs 0

=== 1 sample:seed
| cms_entry_versions      | 10   |
| consent_records         | 6    |
| corporate_accounts      | 1    |
| critical_value_rules    | 3    |
| customer_types          | 2    |
| danger_signs            | 11   |
| departments             | 8    |
| doctor_credentials      | 20   |
| doctor_specialities     | 21   |
| doctors                 | 20   |
| duty_shift_members      | 2    |
| duty_shifts             | 1    |
| family_groups           | 11   |
| family_members          | 43   |
| fee_schedules           | 64   |
| files                   | 20   |
| health_video_topics     | 6    |
| helplines               | 9    |
| hospitals               | 7    |
| loyalty_tiers           | 3    |
| medicine_import_batches | 1    |
| medicine_interactions   | 20   |
| medicine_rules          | 7    |
| medicines               | 200  |
| packages                | 3    |
| partner_services        | 11   |
| partner_users           | 1    |
| partners                | 7    |
| perk_tiers              | 2    |
| persons                 | 69   |
| plans                   | 2    |
| rule_sets               | 5    |
| specialities            | 8    |
| staff_profiles          | 8    |
| token_earn_rules        | 1    |
| user_roles              | 82   |
| user_two_factor         | 14   |
| users                   | 81   |
+-------------------------+------+
Test logins: storage/app/private/sample/logins.md
exit=0

=== 2 sign in the 14 logins (real HTTP; ADM among them)
PAT  patient  +880130*****01  code-send 303  ->  /app  home 200  SIGNED IN
FAD  patient  +880130*****02  code-send 303  ->  /app  home 200  SIGNED IN
CG   patient  +880130*****03  code-send 303  ->  /app  home 200  SIGNED IN
DOC  doctor   +880130*****04  code-send 303  ->  /console  home 200  SIGNED IN
DUT  doctor   +880130*****05  code-send 303  ->  /console  home 200  SIGNED IN
SUP  doctor   +880130*****06  code-send 303  ->  /console  home 200  SIGNED IN
HW   staff    +880130*****07  code-send 303  ->  /admin  home 200  SIGNED IN
PU   partner  +880130*****08  code-send 303  ->  /admin  home 200  SIGNED IN
OPS  staff    +880130*****09  code-send 303  ->  /admin  home 200  SIGNED IN
FIN  staff    +880130*****10  code-send 303  ->  /admin  home 200  SIGNED IN
CE   staff    +880130*****11  code-send 303  ->  /admin  home 200  SIGNED IN
ML   staff    +880130*****12  code-send 303  ->  /admin  home 200  SIGNED IN
ADM  staff    +880130*****13  code-send 303  ->  /admin  home 200  SIGNED IN
APR  staff    +880130*****14  code-send 303  ->  /admin  home 200  SIGNED IN
ALL 14 SIGNED IN
counts (after the sign-ins, dorodi_wp09_roundtrip): users 82, roles 15, permissions 182, role_permissions 675, staff_profiles 8, setting_definitions 215, settings 0, setting_changes 0, areas 9, rule_sets 5, helplines 9, cms_entries 10, cms_entry_versions 10, message_logs 14, device_sessions 14, audit_logs 57

=== 3 the admin journeys through the browser path (real HTTP), each read back from the database
ADM  staff    +880130*****13  code-send 303  ->  /admin  home 200  SIGNED IN
  ok: ADM signed in by real HTTP
--- 3a ADM changes doctor_chat.fee_taka (step-up class money) and sees it in the history
  ok: definition needs step-up (money)
  preview POST http://localhost:58000/admin/settings/doctor_chat.fee_taka/preview -> 200 problems=0 warnings=0
  ok: preview answers 200 with no problems
  PUT /admin/settings/doctor_chat.fee_taka 303 -> GET /admin/settings/doctor_chat.fee_taka 200 | step_up_required (problem prop) | POST /step-up 303 -> GET /admin/settings/doctor_chat.fee_taka 200 | again: PUT /admin/settings/doctor_chat.fee_taka 303 -> GET /admin/settings/doctor_chat.fee_taka 200
  toast success: Setting saved.
  ok: the save asked for a fresh step-up first and went through after it
  DB settings doctor_chat.fee_taka global: value=150 version=1
  DB setting_changes newest: action=set old= new=150 by=Sample Admin reason="WP-09 round trip: money setting with step-up"
  ok: value 0 -> 150 stored and logged
  history page: 1 row(s), newest: {"action":"set","oldValue":null,"newValue":150,"reason":"WP-09 round trip: money setting with step-up","changedBy":"Sample Admin"}
  ok: ADM sees the change in the history
--- 3b ADM schedules booking.max_days_ahead and cancels it
  preview -> 200 problems=0
  ok: preview of the scheduled value has no problems
  PUT /admin/settings/booking.max_days_ahead 303 -> GET /admin/settings/booking.max_days_ahead 200
  toast success: Change saved for 21/12/2026 04:11.
  ok: the page lists one scheduled change (45 at Dhaka 2026-12-21 04:11:22)
  POST /admin/settings/booking.max_days_ahead/scheduled/01a29581-52fe-7fbe-bead-9d6ec3ab38c4/cancel 303 -> GET /admin/settings/booking.max_days_ahead 200
  toast success: Scheduled change cancelled.
  ok: the page lists no scheduled change after the cancel
  DB setting_changes: action=set new=45 effective_from=2026-12-20 22:11:22+00 cancels=-
  DB setting_changes: action=cancel new=null effective_from=2026-12-20 22:10:14.216874+00 cancels=the set row
  ok: one set row and one cancel row naming it
--- item 4 setup: ADM renames an upazila, switches it off, and grants OPS one more key (all through the pages)
  ok: a covered upazila with a real code (100409, Amtali)
  PATCH /admin/areas/01a2957e-b52d-78be-a536-1a60cdfab672 303 -> GET /admin/areas/01a2957e-b529-7f53-b7da-9d322f94d411/children 200
  PUT /admin/areas/coverage 303 -> GET /admin/areas/01a2957e-b529-7f53-b7da-9d322f94d411/children 200
  DB areas 100409: name_en="Amtali RT" in_coverage=false
  ok: the rename and the switch-off are stored
  ok: OPS has a key it may hold and does not
  PUT /admin/roles/01a2957e-aa3c-731f-83cf-0bd700df32a6/permissions 303 -> GET /admin/roles/01a2957e-aa3c-731f-83cf-0bd700df32a6 200  (step-up still fresh from 3a)
  ok: OPS now holds foundation.backups.read_status
--- 3c ML publishes a helplines version (draft copied from the active one, one entry, submit, publish with step-up)
ML   staff    +880130*****12  code-send 303  ->  /admin  home 200  SIGNED IN
  ok: ML signed in
  POST /admin/rule-data/helplines 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200
  toast success: Draft started.
  ok: the draft page is open
  POST /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535/entries 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200
  toast success: Entry added.
  POST /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535/submit 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200
  toast success: Sent for review.
  POST /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535/publish 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200 | step_up_required (problem prop) | POST /step-up 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200 | again: POST /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535/publish 303 -> GET /admin/rule-data/helplines/01a29581-e19b-794b-a33e-17f6b2cd3535 200
  toast success: Published. New records use this version from now on.
  DB rule_sets helplines v1: status=retired sample_mode=true published_by=Sample Admin
  DB rule_sets helplines v2: status=active sample_mode=true published_by=Sample Medical Lead
  DB helplines in the new version: 10 (copied 9 + 1)
  ok: the new version is active and the old one retired
  ok: publish asked ML for a fresh step-up
  ok: the new version holds the copied entries and the new line
--- 3d ADM saves the brand (support phone, with reason and step-up); brand_version moves
  preview (as the page does on load) -> 200
  PUT /admin/brand 303 -> GET /admin/brand 200  (step-up still fresh from 3a: the route checked it and let the save through)
  toast success: Brand saved. Apps, the website and new PDFs take it on their next load.
  DB settings brand.support_phone = Sample *****01; setting_changes brand.* sets = 1; SettingsService::brandVersion() = 1
  page brandVersion 0 -> 1; shared prop brand.version 0 -> 1
  GET /api/v1/meta/app-config -> 200 brand_version=1 support_phone=Sample *****01
  ok: the phone is stored and brand_version moved by one
  brand history page: 1 row(s)
--- 3e CE publishes a page (draft then publish) and the public CMS API serves it
CE   staff    +880130*****11  code-send 303  ->  /admin  home 200  SIGNED IN
  ok: CE signed in
  POST /admin/cms/pages 303 -> GET /admin/cms/entries/01a29582-912d-7ac8-8b6c-9cb5f0286d35 200
  toast success: Created. The Bangla and the English entry are drafts.
  public API before publish: GET /api/v1/cms/pages/round-trip-check?locale=en -> 404
  POST /admin/cms/entries/01a29582-912d-7ac8-8b6c-9cb5f0286d35/versions 303 -> GET /admin/cms/entries/01a29582-912d-7ac8-8b6c-9cb5f0286d35 200
  toast success: Draft saved as a new version.
  POST /admin/cms/entries/01a29582-912d-7ac8-8b6c-9cb5f0286d35/publish 303 -> GET /admin/cms/entries/01a29582-912d-7ac8-8b6c-9cb5f0286d35 200
  toast success: Published.
  DB cms_entries round-trip-check (en): status=published published version v2; versions 2
  public API after publish -> 200 ETag present title="Round trip check" blocks=2 draft=false
  ok: the page is published and served
--- 3b after the instant: waiting 0 s past the cancelled change's instant
  now (UTC) 22:11:44, instant (UTC) 22:11:22; page global value = 30, scheduled = 0
  ok: after its instant the page still shows the old value
ITEM 3 PASSED
fresh process, the setting's read path after the instant:
  SettingsService int(booking.max_days_ahead) = 30; int(doctor_chat.fee_taka) = 150; brandVersion() = 1
counts (after item 3, dorodi_wp09_roundtrip): users 82, roles 15, permissions 182, role_permissions 676, staff_profiles 8, setting_definitions 215, settings 3, setting_changes 4, areas 9, rule_sets 6, helplines 19, cms_entries 12, cms_entry_versions 13, message_logs 20, device_sessions 17, audit_logs 82

=== 4 db:seed again: coverage, area names and admin-made grants unchanged
database: dorodi_wp09_roundtrip  (before db:seed)
  areas (rows)                                 9
  areas by level                               {"country":1,"district":1,"division":1,"upazila":6}
  areas in coverage                            7
  md5(code|name_en|name_bn|in_coverage|sort)   8eac55f8a6c4e6be07bc78eaf1a922d5
  role_permissions (rows)                      676
  grants per role                              {"ADM":83,"APR":20,"CE":22,"CG":49,"DOC":62,"DUT":63,"FAD":68,"FIN":35,"HW":37,"ML":55,"OPS":48,"PAT":67,"PU":23,"SUP":44}
  md5(role code:permission key)                4ebdafd8edbd5f339ba2e03802e764f8
  permissions (rows)                           182
  admin-made area                              100409 name_en="Amtali RT" in_coverage=false
  admin-made grant                             OPS holds foundation.backups.read_status: true

  Database\Seeders\Accounts\ConsentDocumentSeeder .................... RUNNING  
  Database\Seeders\Accounts\ConsentDocumentSeeder ................. 11 ms DONE  

exit=0
database: dorodi_wp09_roundtrip  (after db:seed)
  areas (rows)                                 9
  areas by level                               {"country":1,"district":1,"division":1,"upazila":6}
  areas in coverage                            7
  md5(code|name_en|name_bn|in_coverage|sort)   8eac55f8a6c4e6be07bc78eaf1a922d5
  role_permissions (rows)                      676
  grants per role                              {"ADM":83,"APR":20,"CE":22,"CG":49,"DOC":62,"DUT":63,"FAD":68,"FIN":35,"HW":37,"ML":55,"OPS":48,"PAT":67,"PU":23,"SUP":44}
  md5(role code:permission key)                4ebdafd8edbd5f339ba2e03802e764f8
  permissions (rows)                           182
  admin-made area                              100409 name_en="Amtali RT" in_coverage=false
  admin-made grant                             OPS holds foundation.backups.read_status: true
  UNCHANGED: every line equals the line before db:seed

=== 5 sample:reset
 > 
Sample reset finished (run 01a29582-e016-726a-bc0c-3a239916472f, seed version wp09-1).
+-----------------------+------+
| Table                 | Rows |
+-----------------------+------+
| app_versions          | 4    |
| auth_events           | 16   |
| bionic_customers      | 10   |
| caregiver_links       | 2    |
| cms_entries           | 10   |
| corporate_accounts    | 1    |
| customer_types        | 2    |
| departments           | 8    |
| doctor_credentials    | 20   |
| doctor_specialities   | 21   |
| doctors               | 20   |
| duty_shift_members    | 2    |
| duty_shifts           | 1    |
| family_groups         | 11   |
| family_members        | 43   |
| fee_schedules         | 64   |
| files                 | 20   |
| health_video_topics   | 6    |
| loyalty_tiers         | 3    |
| medicine_interactions | 20   |
| medicines             | 199  |
| packages              | 3    |
| partner_services      | 11   |
| partner_users         | 1    |
| partners              | 7    |
| perk_tiers            | 2    |
| persons               | 66   |
| plans                 | 2    |
| specialities          | 8    |
| staff_profiles        | 8    |
| token_earn_rules      | 1    |
| user_roles            | 82   |
| user_two_factor       | 8    |
| users                 | 75   |
+-----------------------+------+
exit=0
counts (after sample:reset, dorodi_wp09_roundtrip): users 7, roles 15, permissions 182, role_permissions 676, staff_profiles 0, setting_definitions 215, settings 3, setting_changes 4, areas 9, rule_sets 6, helplines 19, cms_entries 2, cms_entry_versions 3, message_logs 20, device_sessions 9, audit_logs 82

=== 6a migrate:rollback --step=9 on the database item 3 used (the WP-09 migrations down)
database: dorodi_wp09_roundtrip  (before the rollback)
  core_settings_money_check() md5 now 4a0a04ebede01e7deee17d9aa10a2e1b | as WP-02 writes it 07220d4ab1147c990eb764883c337fb7 | not the WP-02 body (WP-09 body)
  core_rule_sets_guard()     md5 now 5b2be439a4142fa8dce531e5e0063522 | as WP-02 writes it 3b9d4f82dbe3757fdcfbd8feda0aa4bc | not the WP-02 body (WP-09 body)
  roles           table present, zz_row_version triggers: 1
  staff_profiles  table present, zz_row_version triggers: 1
  cms_entries     table present, zz_row_version triggers: 1
  areas           table present, zz_row_version triggers: 1
clear or cancel rows in setting_changes: 1
INFO  Rolling back migrations.  
2026_12_19_009100_create_staff_approvals_table ................ 16.13ms DONE
2026_12_18_002060_user_row_lock_without_key_lock ............... 3.70ms DONE
2026_12_16_009060_create_rule_set_contributors_table ........... 6.37ms DONE
2026_12_16_009050_add_cms_entries_sort ......................... 9.70ms DONE
2026_12_16_009040_add_cms_schedule_and_version_freeze .......... 5.28ms DONE
2026_12_16_009030_create_staff_profiles_table .................. 7.74ms DONE
2026_12_16_009020_add_role_guards .............................. 5.48ms DONE
2026_12_16_009010_add_rule_set_guards .......................... 3.84ms DONE
2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ..... 8.94ms FAIL
RuntimeException 
setting_changes holds clear or cancel rows, which WP-02 would read as a set of JSON null, and the table is append-only: rebuild a local database with `php artisan migrate:fresh --seed` instead.
209▕         // setting_changes is append-only and no sample part writes it, so nothing but a rebuild removes such a row.
➜ 211▕             throw new RuntimeException('setting_changes holds clear or cancel rows, which WP-02 would read as a set of JSON null, and the table is append-only: rebuild a local database with `php artisan migrate:fresh --seed` instead.');
exit=1
6a: 009000 REFUSED AS DESIGNED (plan Rollback): its words name the rebuild
migrate:status, the WP-09 lines and their neighbours:
  2026_12_16_002100_guard_areas_row_version .......................... [1] Ran  
  2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ......... [1] Ran  
  2026_12_16_009010_add_rule_set_guards .............................. Pending  
  2026_12_16_009020_add_role_guards .................................. Pending  
  2026_12_16_009030_create_staff_profiles_table ...................... Pending  
  2026_12_16_009040_add_cms_schedule_and_version_freeze .............. Pending  
  2026_12_16_009050_add_cms_entries_sort ............................. Pending  
  2026_12_16_009060_create_rule_set_contributors_table ............... Pending  
  2026_12_18_002060_user_row_lock_without_key_lock ................... Pending  
  2026_12_19_009100_create_staff_approvals_table ..................... Pending  
the migrations that went down come up again on the used database:

   INFO  Running migrations.  

  2026_12_16_009010_add_rule_set_guards .......................... 8.37ms DONE
  2026_12_16_009020_add_role_guards ............................. 20.39ms DONE
  2026_12_16_009030_create_staff_profiles_table ................. 21.99ms DONE
  2026_12_16_009040_add_cms_schedule_and_version_freeze .......... 6.34ms DONE
  2026_12_16_009050_add_cms_entries_sort ......................... 7.87ms DONE
  2026_12_16_009060_create_rule_set_contributors_table .......... 13.69ms DONE
  2026_12_18_002060_user_row_lock_without_key_lock ............... 2.60ms DONE
  2026_12_19_009100_create_staff_approvals_table ................ 17.04ms DONE

exit=0
database: dorodi_wp09_roundtrip  (after the up on the used database)
  core_settings_money_check() md5 now 4a0a04ebede01e7deee17d9aa10a2e1b | as WP-02 writes it 07220d4ab1147c990eb764883c337fb7 | not the WP-02 body (WP-09 body)
  core_rule_sets_guard()     md5 now 5b2be439a4142fa8dce531e5e0063522 | as WP-02 writes it 3b9d4f82dbe3757fdcfbd8feda0aa4bc | not the WP-02 body (WP-09 body)
  roles           table present, zz_row_version triggers: 1
  staff_profiles  table present, zz_row_version triggers: 1
  cms_entries     table present, zz_row_version triggers: 1
  areas           table present, zz_row_version triggers: 1

=== 6b as the refusal says: migrate:fresh --seed, sample:seed, sample:reset, then migrate:rollback --step=9
  Database\Seeders\Accounts\ConsentDocumentSeeder ................. 12 ms DONE  

exit=0
+-------------------------+------+
Test logins: storage/app/private/sample/logins.md
exit=0
Sample reset finished (run 01a29583-3e41-797c-b641-ddba4c77ff39, seed version wp09-1).
exit=0
database: dorodi_wp09_roundtrip  (before the rollback)
  core_settings_money_check() md5 now 4a0a04ebede01e7deee17d9aa10a2e1b | as WP-02 writes it 07220d4ab1147c990eb764883c337fb7 | not the WP-02 body (WP-09 body)
  core_rule_sets_guard()     md5 now 5b2be439a4142fa8dce531e5e0063522 | as WP-02 writes it 3b9d4f82dbe3757fdcfbd8feda0aa4bc | not the WP-02 body (WP-09 body)
  roles           table present, zz_row_version triggers: 1
  staff_profiles  table present, zz_row_version triggers: 1
  cms_entries     table present, zz_row_version triggers: 1
  areas           table present, zz_row_version triggers: 1
INFO  Rolling back migrations.  
2026_12_19_009100_create_staff_approvals_table ................ 18.95ms DONE
2026_12_18_002060_user_row_lock_without_key_lock ............... 4.03ms DONE
2026_12_16_009060_create_rule_set_contributors_table ........... 6.80ms DONE
2026_12_16_009050_add_cms_entries_sort ........................ 12.64ms DONE
2026_12_16_009040_add_cms_schedule_and_version_freeze .......... 5.81ms DONE
2026_12_16_009030_create_staff_profiles_table .................. 7.73ms DONE
2026_12_16_009020_add_role_guards .............................. 6.94ms DONE
2026_12_16_009010_add_rule_set_guards .......................... 4.45ms DONE
2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ..... 9.26ms DONE
exit=0
database: dorodi_wp09_roundtrip  (after the rollback)
  core_settings_money_check() md5 now 07220d4ab1147c990eb764883c337fb7 | as WP-02 writes it 07220d4ab1147c990eb764883c337fb7 | WP-02 BODY
  core_rule_sets_guard()     md5 now 3b9d4f82dbe3757fdcfbd8feda0aa4bc | as WP-02 writes it 3b9d4f82dbe3757fdcfbd8feda0aa4bc | WP-02 BODY
  roles           table present, zz_row_version triggers: 0
  staff_profiles  table absent , zz_row_version triggers: 0
  cms_entries     table present, zz_row_version triggers: 0
  areas           table present, zz_row_version triggers: 1
migrate:status, the WP-09 lines and their neighbours:
  2026_12_16_002100_guard_areas_row_version .......................... [1] Ran  
  2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ......... Pending  
  2026_12_16_009010_add_rule_set_guards .............................. Pending  
  2026_12_16_009020_add_role_guards .................................. Pending  
  2026_12_16_009030_create_staff_profiles_table ...................... Pending  
  2026_12_16_009040_add_cms_schedule_and_version_freeze .............. Pending  
  2026_12_16_009050_add_cms_entries_sort ............................. Pending  
  2026_12_16_009060_create_rule_set_contributors_table ............... Pending  
  2026_12_18_002060_user_row_lock_without_key_lock ................... Pending  
  2026_12_19_009100_create_staff_approvals_table ..................... Pending  

=== 7 migrate (the same migrations up), sample:seed, sign in again
   INFO  Running migrations.  

  2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ... 172.27ms DONE
  2026_12_16_009010_add_rule_set_guards .......................... 4.58ms DONE
  2026_12_16_009020_add_role_guards ............................. 21.03ms DONE
  2026_12_16_009030_create_staff_profiles_table ................. 24.30ms DONE
  2026_12_16_009040_add_cms_schedule_and_version_freeze .......... 7.09ms DONE
  2026_12_16_009050_add_cms_entries_sort ......................... 7.87ms DONE
  2026_12_16_009060_create_rule_set_contributors_table .......... 14.37ms DONE
  2026_12_18_002060_user_row_lock_without_key_lock ............... 2.48ms DONE
  2026_12_19_009100_create_staff_approvals_table ................ 18.08ms DONE

exit=0
database: dorodi_wp09_roundtrip  (after migrate)
  core_settings_money_check() md5 now 4a0a04ebede01e7deee17d9aa10a2e1b | as WP-02 writes it 07220d4ab1147c990eb764883c337fb7 | not the WP-02 body (WP-09 body)
  core_rule_sets_guard()     md5 now 5b2be439a4142fa8dce531e5e0063522 | as WP-02 writes it 3b9d4f82dbe3757fdcfbd8feda0aa4bc | not the WP-02 body (WP-09 body)
  roles           table present, zz_row_version triggers: 1
  staff_profiles  table present, zz_row_version triggers: 1
  cms_entries     table present, zz_row_version triggers: 1
  areas           table present, zz_row_version triggers: 1
migrate:status, the WP-09 lines and their neighbours:
  2026_12_16_002100_guard_areas_row_version .......................... [1] Ran  
  2026_12_16_009000_add_setting_clear_cancel_and_scope_guard ......... [2] Ran  
  2026_12_16_009010_add_rule_set_guards .............................. [2] Ran  
  2026_12_16_009020_add_role_guards .................................. [2] Ran  
  2026_12_16_009030_create_staff_profiles_table ...................... [2] Ran  
  2026_12_16_009040_add_cms_schedule_and_version_freeze .............. [2] Ran  
  2026_12_16_009050_add_cms_entries_sort ............................. [2] Ran  
  2026_12_16_009060_create_rule_set_contributors_table ............... [2] Ran  
  2026_12_18_002060_user_row_lock_without_key_lock ................... [2] Ran  
  2026_12_19_009100_create_staff_approvals_table ..................... [2] Ran  
| token_earn_rules      | 1    |
| user_roles            | 82   |
| user_two_factor       | 10   |
| users                 | 77   |
+-----------------------+------+
Test logins: storage/app/private/sample/logins.md
exit=0
PAT  patient  +880130*****01  code-send 303  ->  /app  home 200  SIGNED IN
FAD  patient  +880130*****02  code-send 303  ->  /app  home 200  SIGNED IN
CG   patient  +880130*****03  code-send 303  ->  /app  home 200  SIGNED IN
DOC  doctor   +880130*****04  code-send 303  ->  /console  home 200  SIGNED IN
DUT  doctor   +880130*****05  code-send 303  ->  /console  home 200  SIGNED IN
SUP  doctor   +880130*****06  code-send 303  ->  /console  home 200  SIGNED IN
HW   staff    +880130*****07  code-send 303  ->  /admin  home 200  SIGNED IN
PU   partner  +880130*****08  code-send 303  ->  /admin  home 200  SIGNED IN
OPS  staff    +880130*****09  code-send 303  ->  /admin  home 200  SIGNED IN
FIN  staff    +880130*****10  code-send 303  ->  /admin  home 200  SIGNED IN
CE   staff    +880130*****11  code-send 303  ->  /admin  home 200  SIGNED IN
ML   staff    +880130*****12  code-send 303  ->  /admin  home 200  SIGNED IN
ADM  staff    +880130*****13  code-send 303  ->  /admin  home 200  SIGNED IN
APR  staff    +880130*****14  code-send 303  ->  /admin  home 200  SIGNED IN
ALL 14 SIGNED IN
counts (at the end, dorodi_wp09_roundtrip): users 82, roles 15, permissions 182, role_permissions 675, staff_profiles 8, setting_definitions 215, settings 0, setting_changes 0, areas 9, rule_sets 5, helplines 9, cms_entries 10, cms_entry_versions 10, message_logs 14, device_sessions 14, audit_logs 57

ROUND TRIP PASSED (items 1 to 7)
```

Read of the numbers:

- Item 1: `migrate:fresh --seed` leaves the reference data only (users 1 = the system actor, roles 15, permissions 182, role_permissions 675, setting_definitions 215, areas 9); `sample:seed` adds 81 users, 82 role rows, 8 staff profiles, 5 published rule sets, 10 CMS versions.
- Item 2: all 14 sample logins sign in by real HTTP (message_logs 14, device_sessions 14).
- Item 3: each journey's rows: settings 0 to 3 (the global levels of `doctor_chat.fee_taka`, `booking.max_days_ahead`, written by the schedule and again by its cancel, which leaves it cleared, and `brand.support_phone`; `brandVersion()` counts the `brand.*` set rows, it has no row of its own), setting_changes 0 to 4 (fee set, scheduled set, its cancel, brand set), rule_sets 5 to 6, helplines 9 to 19 (the new version holds 10), cms_entries 10 to 12 and cms_entry_versions 10 to 13 (CE's page in both languages, two versions of the English one), role_permissions 675 to 676 (the OPS grant). After the cancelled change's instant the page and a fresh `SettingsService` both say 30 (the catalogue default), not 45.
- Item 4: the second `db:seed` changes nothing: areas 9, in coverage 7, the area md5 and the grant md5 equal, Amtali stays "Amtali RT" and off, OPS keeps its grant.
- Item 5: `sample:reset` finishes; what stays is reference data plus what R8 keeps: users 7 (the system actor; ADM, the rule set author; PAT, FAD, CG, the consent records; ML and CE, who wrote rows that outlive the reset, defect 2 below), all locked without roles; settings 3 and setting_changes 4 (append-only), CE's CMS page (2 entries, 3 versions), ML's published helplines version. staff_profiles 8 to 0.
- Item 6a: on the used database eight migrations go down, `009000` refuses (one cancel row), and the eight come up again; the functions keep the WP-09 bodies and every trigger is there.
- Item 6b: all nine go down. `core_settings_money_check()` 4a0a04eb... to **07220d4a...** and `core_rule_sets_guard()` 5b2be439... to **3b9d4f82...**, both equal to the WP-02 bodies; `zz_row_version` triggers: roles 0, cms_entries 0, staff_profiles absent (dropped), areas 1 (the shared base `002100` stays).
- Item 7: the same nine come up (batch 2), both md5 back to the WP-09 values, every trigger back, `sample:seed` runs, all 14 sign in; the end counts equal those after item 2.

### Where the plan's words and the real commands differ

- **`--step=6` is `--step=9`.** WP-09 has eight migrations, not six: `009000` to `009050` as planned, `009060_create_rule_set_contributors_table` (group C, departure C-16) and `009100_create_staff_approvals_table` (FIX-1). WP-07's `2026_12_18_002060_user_row_lock_without_key_lock` (verifier round 4, on `main`) sorts between them, and `migrate:rollback --step` takes the newest names first. `--step=6` would take `009100, 002060, 009060, 009050, 009040, 009030` and leave `009000` to `009020` up: the two replaced functions would keep their WP-09 bodies and `roles` would keep its `zz_row_version` trigger. `--step=9` takes the eight WP-09 migrations and `002060`, and `migrate` brings the same nine back.
- **`sample:reset` before the rollback does not make the rollback possible after real use.** Item 3b writes a `cancel` row; `setting_changes` is append-only and no sample part writes it, so no reset removes that row, and `009000`'s `down()` refuses while it exists, as the plan's Rollback section wants. Item 6 is therefore two parts: 6a runs the rollback on the database item 3 used (eight migrations go down, `009000` refuses with words that name the rebuild, the eight come up again), and 6b does what the refusal says (`migrate:fresh --seed`, `sample:seed`, `sample:reset`, then `migrate:rollback --step=9`: all nine down, the function and trigger checks). Item 7 follows 6b. The plan's Rollback paragraph still says the refusal "says to run `sample:reset` or `migrate:fresh`"; the words now name `migrate:fresh --seed` only (defect 1 below), and that paragraph is the lead's to correct.
- **Sign in as ADM.** Item 2 signs in all 14 sample logins (ADM among them), as WP-07 did; item 3 signs in ADM, ML and CE again for their journeys; item 7 signs in all 14 again.
- **db:seed "coverage, names and admin-made grants unchanged".** The plan lists no admin change before the second `db:seed`, so there would be nothing admin-made to keep. Item 3 therefore also has ADM rename the upazila Amtali (`100409`, a real BBS code, the row the old seeder put back on every run), switch it off, and grant OPS one more permission, each through its page. Item 4 compares counts and an md5 of the relevant columns before and after.
- **"Schedule one and cancel it".** The change is scheduled 75 seconds ahead (the form takes seconds), cancelled at once, and read after its instant twice: the setting's page as ADM, and `SettingsService` in a fresh process.
- **Publish a rule set.** ML copies the active helplines version into a draft, adds one national line, submits, and publishes with a step-up. In sample mode one person may publish (decision 15); the new version says `sample_mode`.
- **Save the brand: the step-up.** ADM's step-up from item 3a was still fresh (10 minutes), so the brand save and the OPS grant went through the route's `step_up` check without asking again; items 3a (ADM) and 3c (ML) show the full ask-confirm-resend flow.

### Defects the round trip found (failing test first, then the fix; the red files are unchanged since their commits)

1. **The `009000` refusal sent to a command that cannot help** (run 1, item 6). After `sample:reset` had just run, `migrate:rollback` refused with "run `php artisan sample:reset` or `migrate:fresh` on a local database first". `sample:reset` never removes a clear or cancel row: `setting_changes` takes no DELETE (WP-02 `setting_changes_append_only`) and no sample part writes it. Red **4267628** (`tests/Feature/Schema/Wp09RollbackWordsTest.php`, 1 failed: the words contain `sample:reset`; output `wp09-scratch/out/S6-red-rollback-words.txt`), fix **3212aa6** (the words: "... and the table is append-only: rebuild a local database with `php artisan migrate:fresh --seed` instead."). The refusal itself is unchanged and right.
2. **`sample:reset` stopped after CE published a page** (run 3, item 5). `Sample reset failed ... violates RESTRICT setting of foreign key constraint "cms_entry_versions_edited_by_foreign"`: the reset deletes the sample logins, and a CMS version that CE wrote through the editor still names CE. R8 already keeps the author of a published rule set (locked, no roles); WP-09's screens let a sample login write three more kinds of rows that a reset never removes. Red **1e6081c** (`tests/Feature/Sample/SampleResetKeepsAuthorsTest.php`, 3 failed on `cms_entry_versions_edited_by_foreign`, `settings_updated_by_foreign`, `rule_set_contributors_user_id_foreign`; output `wp09-scratch/out/S6-red-reset-authors.txt`), fix **6964e39** (`LoginsSample::remove()` also keeps the login that wrote a CMS version, a setting change or the level it wrote, or a rule set contribution; the next seed opens it again). Not added: `staff_profiles` and `staff_approvals` authors, because only the sample ADM can write those and R8 always keeps it.

Helper defects found on the way (not code): the WP-07 `run.sh` printed `exit=$?` after a pipe (the pipe's code); an uncaught exception in a helper ended with exit 0 (Laravel's handler), so a failed item did not stop the run; two column names (`rule_sets.version_no`, the app-config `brand_version`). Each was fixed in the helper.
