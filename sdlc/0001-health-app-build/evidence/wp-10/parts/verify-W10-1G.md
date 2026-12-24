# W10-1G: the served run of the public website (decision 42, part S), branch wp/10-1g, head 826efea5

Red e98c77bc (journeys + `test:site`, nothing serves the site: ERR_CONNECTION_REFUSED, exit 1; out/W10-1G-red.txt) > code 112217ba (this PC) and 826efea5 (CI). Journeys unchanged since red.

## Endings on this PC (after each: 0 containers of ours, 0 listeners on 58010 to 58019, 0 node/pnpm processes, 0 headless browsers, the 21 long-lived containers still up)
| Ending | Result | Evidence |
|---|---|---|
| green, through the gate's own loop with its last step alone | /up after 3 s, 1 of 1, ALL CHECKS PASSED, exit 0, 26 s | out/W10-1G-endings.txt |
| planted wrong address | CHECK FAILED, exit 1, container gone | same |
| port 58010 held by another program | the run took 58011; asked for 58010 by number: REFUSED, exit 1; the other program still answered both times | same |
| pwsh killed outright, while seeding and at the start of the walk | container gone within 6 s, nothing left | same |
| pwsh killed outright, browser open on a page planted to wait 15 s | container gone; node and browser ended by themselves when that wait ended | out/W10-1G-last.txt |
| real Ctrl+C in a console, while seeding | container gone 1 s later | out/W10-1G-ctrlc.txt |
| alone, with its own build | 1 of 1, exit 0, 76 s with the build, 18 s without | out/W10-1G-alone.txt |
| -TestDatabase dorodi | REFUSED, exit 1, before anything starts | out/W10-1G-last.txt |

## scripts/ci-site-journeys.sh, rehearsed in a throwaway Linux container (PHP 8.5.13, Node 24, pnpm 12.18.0, Playwright 1.66.0, own PostgreSQL 18.7; .env from .env.example as in ci.yml)
Green exit 0 (33 s, about half of it a pnpm install that only the rehearsal needs); planted exit 1; TERM while the server starts, while seeding, with the browser open, and with 4 workers: exit 143; port taken: REFUSED, exit 1, the other server runs on. After each of ours: 0 php servers, 0 node, 0 browsers, port free. out/W10-1G-ci-round1.txt, out/W10-1G-last.txt.

## Not proven
The step on a real GitHub runner (ci.yml only parsed; no run was started). check.ps1 whole. A run on the main checkout without -ServerPath.
