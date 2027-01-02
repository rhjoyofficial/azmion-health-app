# Foundation module (M01)

Roles, permissions, two-step sign-in, one-time codes, devices, emergency access, deletion log, backups, service checks, fraud signals, exports (spec/02 section 2). WP-03 built the tables and plain models; Actions, Policies and routes come with WP-07 onward.

## Removed in WP-07 (plan-WP-03 decision 6, plan-WP-07 decisions 1 and 3)

Done in WP-07 step 1 (migration 2026_12_15_002000): `users.name`, `users.password`, `users.remember_token`, `users.email_verified_at`, `users.two_factor_secret`, `users.two_factor_recovery_codes`, `users.two_factor_confirmed_at`, the tables `password_reset_tokens` and `passkeys`, and the whole Fortify package (its TOTP engine `pragmarx/google2fa` is now a direct requirement). `App\Models\User` STAYS in `App\Models` (plan-WP-07 decision 1, a departure from plan-WP-03 decision 6): Core uses it in about 30 files and every module points at users, so moving it into a module would break "Core never depends on a module" and "only a module uses its own models". It is final and carries no starter trait.

Ops note (decision 11): every PIN hash is keyed by `PIN_PEPPER_KEY` (`Support\PinHasher`). Rotating that key makes every PIN fail: each person resets the PIN by phone code (patients) or an admin resets the second step (staff and doctors, R1).

## For WP-07 (from the WP-03 build)

- Granting a role outside `two_step.roles_may_disable` must set `user_two_factor.enabled` and `users.two_factor_required` to true and write the audit row, in the GrantRole Action's transaction (plan-WP-03 decision 5; spec/02 put it in a trigger, which cannot write a valid audit row).
- The permission catalogue and role matrix (spec/03 section 3) are seeded there.

## The list of misuse (plan-WP-25, FR-FND-12, AD-24)

- `RaiseFraudSignal` puts a line on the list and does nothing else to anybody: one open line for a subject, `times` counts up, and what somebody decided is quiet for `fraud.quiet_days` unless its `amount` grew by half. A module with a rule of its own writes a `Fraud\FraudRule` and tags it (`FraudRule::TAG`); `FraudScanJob` asks them all at 04:50 Dhaka, each on its own.
- `ManyAccountsOnOneDevice` counts households (`People\Contracts\Households`), and leaves out every device a staff or partner login used. `CodeFlood` counts what is ASKED for a number and a network in a day, also what a limit refuses. It hangs on no login: anybody can type a number. The address is that of the request, so it also sees the lost-number page, the change of a number and the sign-up of a doctor.
- A rule gives a true count over some days as `amount` (no default): one that always says 1 never grows and is silenced by one decision. A rule about devices also tags a `Fraud\DeviceLogins` for the place it counted in, so that the page finds everybody behind a line. Where no login is found, the page says so and only an admin decides.
- **The two rules about devices see only the app.** The website sends no mark of the device, so what happens in a browser is not on the list; the page says so. `fraud.codes_per_network_day` is a guess, to be set after the first real weeks.
- `/admin/fraud` (`FraudAccess`, key `foundation.fraud.work`): operations and admins see all of it and decide, finance reads refunds and coupons. Each look at one line is in the audit log, because names stand there. Nobody decides about themselves or their own family. A decision locks nobody.

## What goes after its time (plan-WP-25)

- `Retention\OldDevices`, `OldBackupRuns` (the last good one of each kind stays), `OldServiceChecks` (no brake: a thirtieth of the table goes every night) and `OldFraudSignals` are rules of the nightly deletion (`app/Core/README.md`, `DataRights\Retention`).
- `/admin/deletions` (AD-58, `ShowDeletions`, key `foundation.backups.read_status`): each rule, its last night, what the next one takes, and the log by kind, rule and day. Ids only. `ReleaseRetentionRun` lets a run the brake stopped go on, and has a key of its own (`foundation.retention.release`, ADM only, frozen in `ProtectedPermissions`): a reason, a fresh second step, an audit line; `RunReleasedRetentionJob` does it.
- `DataRights\StaffDataSection` (`staff.profile`): the profile of a staff login and the changes asked for about it. Its erasure refuses a login that still has a role or whose phone the alarm at night still rings; it closes what waits through `StaffApprovals::close()` and then empties the numbers. Nothing calls it before `retention.operations.years` has a rule (`retention-plan.php`, "not yet").
- `Backups` (plan-WP-25, runbook `infra/local/backup/README.md`): the book of the copies (`BackupBook`), what must stand in a restored one (`QuietMoment`, `RestoreCheck`), the copies of the files (`FilesCopy`), the health line `backups` (`BackupsCheck`, told by `WatchBackupsJob`). `ShipDeletionLogJob` writes every hour what was deleted into a numbered file outside the database (`OutsideLog`, disk `core.backup.outside_disk`). After a restore `RestoreDoor` shuts the app until `restore:replay` has deleted all of it again (`Replay`).
- `Watch` (plan-WP-26 part 26g, runbook `infra/server/runbooks/watch.md`): `services:watch`, a process of its own, asks every service once a minute (`Probes`, `config/health.php` key `watch`). `ServiceAlarms` is the book: two reds in a row open an alarm, two greens end it. `AlarmCall` tells admins and alarm phones and needs no worker and no Valkey; `WithoutDatabase` tells it from a sealed file (`Pocket`) when the database is what died. A new line on the health page is watched by itself: give it a name in `lang/json/admin_system` and in the CHECK of `service_checks` and `service_alarms`. Page AD-59: `ShowSystem`, `SeeServiceAlarm`.
