# W10-H: the browser half of the head (plan-WP-10 decision 11)

What was built
- `resources/js/site/server-head.ts`: `siteHead(page)` makes from the prop `seo` the tags that `views/site/head.blade.php` prints, with the same `data-inertia` marks, in the same order. Inertia takes HTML strings, so every value is escaped; "<" in structured data becomes the JSON escape. A page without `seo` gives an empty list, and Inertia takes the tags away.
- `resources/js/app.tsx`: `serverHead: siteHead`, and the brand in the title callback is escaped (the callback works on HTML).
- One list for both halves: `resources/js/kit/test/fixtures/site-head.json` (a full page with characters that mean something in HTML, and a page without canonical, alternates and structured data). SiteFrameTest holds Blade to it, server-head.test.ts holds the browser half to it.
- Docs read: Inertia v3 "title and meta" (context7) and the source of the installed @inertiajs/core 3.11.0.

Known limit, accepted by the lead (23 Dec)
- Inertia tells `navigate` only when a visit makes a new history entry or on Back and Forward. A visit that replaces the entry (the same address again, `router.reload()`, `replace: true`) does not, so description, canonical, robots, alternates, og and ld stay as they were before that visit. The title still follows, through `<Head title>` of the page. No page of the website passes `replace` today. A crawler or a link preview reads the first HTML, which is always right.

Runs (outputs in out/W10-H/)
- Red: red-js.txt. server-head.test.ts fails because the file is not there; app-head.test.tsx fails because Inertia drops the canonical tag without `serverHead`.
- SiteFrameTest: 41 passed (pin-php.txt).
- vitest: server-head, app-head, app, app-words, app-pages, titles and doctor-titles tests all green (light-js.txt, last.txt). tsc for both configs, lint and format: clean (last.txt).
- Real Chromium, browser project (green-js.txt): app-head.browser.test.tsx passes: page A, a click on the menu link to page B, Back; title, description, canonical, robots, alternates, og and ld right each time. With the line `serverHead` taken out, the same test fails on page B. After this run only a type cast in server-head.ts changed (page.props read in two lines); the same behaviour is covered by the vitest run in last.txt.

Not proven
- Firefox, Safari and a phone. The page weight build (the browser run used a stand-in for it, removed again). The whole suites.
- The server was played by a fake in both app tests; Blade is held by SiteFrameTest.

Follow-up, 23 Dec: app-head.browser.test.tsx failed in the folder of the kit
- Cause: not a cold cache but an old one (that folder's bundle is of 22 Dec). Vite's cache key holds the config and the lock file, not `entries` or what the tests import, so the older bundle was taken without a new scan and @laravel/echo-react was found in the middle of the test. On a cold cache the scan finds it (out/W10-H/scan.txt; also the first run in this worktree, 12:05), so CI was not hit.
- Closed: `optimizeDeps.force: true` for the browser project in vite.config.ts: every run scans and bundles anew.
- Proof (out/W10-H/cache.txt, cache-1..6.txt): old config on an older bundle made on purpose = the same failure; new config on that same bundle passes; new config cold: app-head, a second file, app-head again pass, no "reloading" line.
