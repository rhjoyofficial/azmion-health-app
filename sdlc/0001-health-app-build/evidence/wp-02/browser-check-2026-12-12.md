# WP-02 browser check (users key UUIDv7), 12 Dec 2026, Joy's Chrome, http://127.0.0.1:58000 (built assets)

- /register: new account "WP02 Browser Check" created, signed in, sent to /email/verify. users.id = 01a269a6-7490-7e9f-822d-011abdfbdaad (UUIDv7).
- Verification mail caught by Mailpit; its signed link /email/verify/<uuid>/<hash> verified the email and opened /dashboard.
- Log out from the user menu, then /login with the same account: /dashboard.
- The disposable local account was deleted afterwards (SQL on the local dev database only); its password was a throwaway, not kept.
- Found on the way: a stale public/hot (Vite dev server not running) made every page blank; removed (generated, gitignored file).
