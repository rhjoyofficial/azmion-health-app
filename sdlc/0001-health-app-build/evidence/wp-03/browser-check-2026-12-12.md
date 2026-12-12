# WP-03 browser check (users table completed), 12 Dec 2026, Joy's Chrome, http://127.0.0.1:58000 (built assets)

Local dev database migrated to WP-03 first (13 new migrations, 000200 to 000500, all DONE).

- /register: new account "WP03 Browser Check" created, signed in, sent to /email/verify. Row: id 01a26af4-4ae9-7a51-a563-7fe0dd700638 (UUIDv7), account_kind patient, status active, locale bn, digits latin.
- The verification mail was caught by Mailpit; its signed link /email/verify/<uuid>/<hash> verified the email and opened /dashboard.
- Log out from the user menu, then /login with the same account: /dashboard.
- The disposable local account was deleted afterwards (SQL on the local dev database only); its password was a throwaway, not kept.
