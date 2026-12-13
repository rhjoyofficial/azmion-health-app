# Foundation module (M01)

Roles, permissions, two-step sign-in, one-time codes, devices, emergency access, deletion log, backups, service checks, fraud signals, exports (spec/02 section 2). WP-03 built the tables and plain models; Actions, Policies and routes come with WP-07 onward.

## Removed in WP-07 (plan-WP-03 decision 6)

The starter kit's sign-in stays until WP-07's phone code + PIN sign-in replaces it. WP-07 must then drop: `users.name`, `users.password`, `users.remember_token`, `users.email_verified_at`, `users.two_factor_secret`, `users.two_factor_recovery_codes`, `users.two_factor_confirmed_at`, the table `password_reset_tokens`, the Fortify password and two-factor features, and move `App\Models\User` to `App\Modules\Accounts\Models\User`. `SpecColumnsTest` lists these columns as departure D6; remove them there in the same change.

## For WP-07 (from the WP-03 build)

- Granting a role outside `two_step.roles_may_disable` must set `user_two_factor.enabled` and `users.two_factor_required` to true and write the audit row, in the GrantRole Action's transaction (plan-WP-03 decision 5; spec/02 put it in a trigger, which cannot write a valid audit row).
- The permission catalogue and role matrix (spec/03 section 3) are seeded there.
