# app/Core

Shared building blocks every module uses (spec/01 section 6.1, build-readiness section 7). Built once here, never copied into a module. Core never depends on `app/Modules`, every Core class is final (only `BasePolicy` is a base class), and the architecture tests in `tests/Architecture/RulesTest.php` enforce the rules below. `Health` (WP-01) holds the /health checks.

## Rules the build enforces
- Time comes only from `Clock`: no `now()`, `today()`, `time()`, `date()` or `Carbon::now()` outside `Core/Time`.
- Money code (`Core/Money`, `Core/Ledger`) never uses floating point, `round()`, `floor()`, `ceil()` or `number_format()`.
- Only `Core/Ledger` touches the ledger tables and models; only `Core/Audit` touches `audit_logs` and `audit_seals`.
- Strict types in every file under `app/`.

## Tools (how to use)
- **Clock** (`Time/Clock`): inject it and call `now()` (UTC). Tests: `$clock = TestClock::install('2027-01-15 06:00:00'); $clock->advance('30 minutes');` (also moves Eloquent timestamps; database `now()` defaults do not follow it). Rows written at one frozen instant have no defined order: advance the clock between them when order matters.
- **Money** (`Money/Money`): whole taka, int only. `Money::of(499)->split(750)` gives fee 37 and rest 462 (half up, FR-PAY-08; parts always add up). `add`, `subtract` (refuses below zero), `difference` (signed int), `timesBasisPoints`, `sum`.
- **MoneyFormat**: `MoneyFormat::short($money, DigitStyle::from($langDigits))` gives "1,250৳"; `prose()` gives "BDT 1,250" for prose and export headers only. The caller reads `lang.digits`.
- **DigitStyle**: `DigitStyle::from('bangla')->apply($text)` converts digits; `Latin->apply()` turns typed Bangla digits back.
- **DhakaTime / DateFormat**: `DhakaTime::toDhaka($utc)`, `fromDhaka('2027-01-15 08:30')` gives UTC, `dayStart` / `dayEnd` give UTC bounds of a Dhaka day (end exclusive: `>= start AND < end`). `DateFormat::dateTime($utc, $digits)` gives "15/01/2027 8:05 pm".
- **AuditLogger** (`Audit/AuditLogger`): `audit($action, $model, before: [...], after: [...], reason: null)` inside the same transaction as the change; changed fields only. Personal and health values are stored as `hmac-sha256:<hex>`, encrypted columns and secrets as `<changed>`, unknown fields hashed by default. A model lists its fields with `DeclaresAuditFields` (`'value' => AuditField::Clear`). `reason` is stored as written: keep personal data out of it.
- **AuditContext**: one per request or job. Modules call `setActorRole`, `setActingForPersonId`, `setDeviceSessionId`; the request id comes from `X-Request-Id` or is generated.
- **Audit seals**: `SealAuditDay` seals each Dhaka day at 00:10 Dhaka and catches up missed nights; `php artisan audit:verify-seals [--since=]` exits non-zero and names the day when a row was changed or removed.
- **AccessLogger**: `log($personId, $model, AccessBasis::X, ?$emergencyAccessId)` for reads of sensitive records. Needs a signed-in user and a role in the AuditContext.
- **Partitions**: monthly partitions for every table in `config('core.partitions.tables')`; `php artisan core:partitions [--months=]` is idempotent (scheduled monthly). There is no DEFAULT partition: a row for a month without a partition is refused.
- **SettingsService** (`Settings/SettingsService`): `$settings->int('files.url_minutes', SettingScope::lookup(doctor: $d, speciality: $s))`; fallback doctor > speciality > area > role > global > default. Change with `set($key, $value, SettingScope::global(), $reason, ?$effectiveFrom)` as the signed-in user (writes settings, setting_changes and the audit row in one transaction; a future `effective_from` is served only from its time). Use `fresh()` inside transactions. Permission and step-up checks are the caller's job (WP-05 admin screens). Modules add cross-setting checks with `$this->app->tag([...], SettingsService::CROSS_CHECKS)`.
- **RuleSetService**: store `$ruleSets->pin(RuleSetKind::MedicineRules)` on the record that used the rules. Lifecycle `createDraft`, `submit`, `publish` or `sendBack`; RT-14 publishing rules are database checks.
- **HasPublicUuid**: `use HasPublicUuid` and write `scopeVisibleTo(Builder $q, ?User $u)`. Route binding finds only rows that scope allows; anything else is 404. Lists use `->visibleTo($user)`. Do not also `use HasUuids`.
- **BasePolicy**: module policies extend it; an undefined ability is denied. Helpers `actingFor`, `hasConsultWith`, `hasShare`, `isEmergencyAccess` say no until WP-08 / WP-12 / WP-16 bind real resolvers (`singleton` in the module provider). Return `$this->notFound()` for records the user may not see.
- **HasStateMachine**: write `statusTransitions()` (from => [to]) and `statusHistoryTable()`; change status only with `$model->transitionTo($to, $reason, $actor)` (locks the row, writes the history row, one transaction). Assigning the status directly throws. Bulk `query()->update()` skips this: never move statuses in bulk.
- **ListQuery + Paginated**: `ListQuery::from($request)->filters([...])->sorts(...)->cursor($query)` (or `->pages()` for admin tables), then `->through(fn ...)`. Envelope `{data, meta, links}`; `limit` default 20, max 100; unknown filter or sort gives 422 problem+json.
- **ProblemDetails** (`Http/ProblemDetails`): the one builder for problem+json error responses.
- **LedgerPoster** (`Ledger/LedgerPoster`): `post(Book, EntryKind, $sourceType, $sourceId, [JournalLine::debit(...), JournalLine::credit(...)])` posts one balanced entry in one transaction or refuses it (the database refuses an unbalanced entry at commit too). Account ids from `LedgerAccounts::shared()` / `forOwner()`. Fix a mistake with `reverse()`, never an edit. `BalanceAudit` recomputes balances from the lines. A module must guard against posting the same source twice (lock its own row and check its `journal_entry_id`): the kit has no unique key on the source yet.
<!-- WAVE-B -->

## FKs added later (the WP that creates the target table adds them)
- `access_logs.person_id` -> `persons` (WP-03)
- `access_logs.emergency_access_id` -> `emergency_accesses`
- `access_logs.user_id` -> `users`: left out on purpose (insert cost on a very large append-only table); decide at WP-03.
<!-- WAVE-B-FKS -->
