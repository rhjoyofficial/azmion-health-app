# Foundation module (M01)

Roles, permissions, two-step sign-in, one-time codes, devices, emergency access, deletion log, backups, service checks, fraud signals, exports (spec/02 section 2). WP-03 built the tables and plain models; Actions, Policies and routes come with WP-07 onward.

## Removed in WP-07 (plan-WP-03 decision 6, plan-WP-07 decisions 1 and 3)

Done in WP-07 step 1 (migration 2026_12_15_002000): `users.name`, `users.password`, `users.remember_token`, `users.email_verified_at`, `users.two_factor_secret`, `users.two_factor_recovery_codes`, `users.two_factor_confirmed_at`, the tables `password_reset_tokens` and `passkeys`, and the whole Fortify package (its TOTP engine `pragmarx/google2fa` is now a direct requirement). `App\Models\User` STAYS in `App\Models` (plan-WP-07 decision 1, a departure from plan-WP-03 decision 6): Core uses it in about 30 files and every module points at users, so moving it into a module would break "Core never depends on a module" and "only a module uses its own models". It is final and carries no starter trait.

Ops note (decision 11): every PIN hash is keyed by `PIN_PEPPER_KEY` (`Support\PinHasher`). Rotating that key makes every PIN fail: each person resets the PIN by phone code (patients) or an admin resets the second step (staff and doctors, R1).

## For WP-07 (from the WP-03 build)

- Granting a role outside `two_step.roles_may_disable` must set `user_two_factor.enabled` and `users.two_factor_required` to true and write the audit row, in the GrantRole Action's transaction (plan-WP-03 decision 5; spec/02 put it in a trigger, which cannot write a valid audit row).
- The permission catalogue and role matrix (spec/03 section 3) are seeded there.
