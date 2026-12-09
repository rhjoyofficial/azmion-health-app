# REVIEW.md

Every pull request gets these passes, in this order. Reviewers: a fresh verifier (Claude), optionally Alhaz or Rahul.

## Passes
1. Bugs and logic: wrong results, edge cases, double submit, time zone (stored UTC, shown Asia/Dhaka), money rounding (whole taka, half up, one shared rule).
2. Security: authorisation at the server on every record, validation, secrets out of code and logs, rate limits, audit trail on health, money, consent and role changes; no endpoint public by accident.
3. Compliance with the change: matches spec.md and the work package's plan-WP-NN.md; the plan was updated if the build departed from it.
4. Data: migrations reversible; constraints and indexes for the real queries; no N+1; lists paginated.
5. Reuse: a piece two modules need lives once in `app/Core` (or the web/mobile kit), never copied.

## Important vs nit
- Important: a defect the change adds or makes worse, or a broken rule above.
- Nit: style or naming. At most 5 nits; summarise the rest in one line.

## Do not report
Generated files (`resources/js/actions`, `resources/js/routes`, `resources/js/wayfinder`), lock files, anything `scripts/check.ps1` or CI already enforces.

## Approval
Findings never approve or block by themselves. Joy approves and merges; the author (Claude) never does.
