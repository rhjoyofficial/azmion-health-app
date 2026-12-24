# W10-1SA verify text

## Step 0 (d): server head try (decision 11)
PICK: the built-in server head, `createInertiaApp({ serverHead })` of @inertiajs/core 3.11.0.
Tried with the real App of @inertiajs/react 3.11.0 in jsdom (script H:/WORK/AZMION/wp10-scratch/server-head-try/try.mjs, output out/W10-1SA-server-head-try.txt), and the source of core/dist/index.js 4453-4595 read. Current Inertia docs name it `serverHead: true` with a page prop `head`.
Seen: tags Blade printed with `data-inertia="<key>"` are adopted, none doubled; a visit replaces title and description and removes canonical and JSON-LD that the new page does not have; a visit to a page without the prop removes them all; Back puts them right again; a tag without the mark (icon) is untouched.
Reason: one list of tags from the server; a mirrored SiteHead would need the same keys a second time in React.
To know when building it (1S-b): (1) the prop is a list of HTML STRINGS put in by innerHTML, so every value must be escaped on the server (e()), and JSON-LD by SeoJson; (2) the `title:` callback of app.tsx also runs over a server title and adds " - brand", so the prop's title goes without the brand while Blade prints it with; (3) a page's own `<Head title>` wins over the server one.
Not tried: a real browser.

## Pairs
1+2: red 2046d24d (24 failed for the right reasons, out/W10-1SA-p12-red.txt), code 2531e225 (221 of 222; the one is a fault of the new cookie rule, corrected in out/W10-1SA-cookie-rule.patch).
3: red aa787b83 (272 failed, out/W10-1SA-p3-red-1.plain.txt; after that run and before the commit the helper siteAddressFor() of SiteRoutesTest was corrected, so its POST-only case was not run red again), code 25ced231 (306 of 308; the 2 are test faults, corrected in out/W10-1SA-own-tests.patch).
Fix 3fb2c02b: the wait text through Words (LangPlaceholdersTest found it).
SiteCacheCommittedTest: written after the code, green at once; shown red with a planted brand prop kept under a key without the language (out/W10-1SA-cache-committed-planted.txt). SiteCacheTest alone does not prove the store: VersionedCache stores nothing inside the test transaction.
All three patches applied together: 229 passed (out/W10-1SA-patched-tests.txt).
Low data on the html tag (asked on 23 Dec): red and code are the last two commits, head 7c193e9b; out/W10-1SA-low-data-{red-2,green-2}.txt: 5 failed, then 26 passed.

## Last checks (before the patches; the low data code was in the tree)
Pint 746 files PASS, Larastan no errors (out/W10-1SA-final-tools-2.txt). Near tests 616 of 617 (final-near), my tests and Architecture 465 of 468 (final-mine), Ui and PermissionGate 190 of 193 (final-arch; one of the three was fixed by 3fb2c02b). Every failure left is one the three patches correct.
