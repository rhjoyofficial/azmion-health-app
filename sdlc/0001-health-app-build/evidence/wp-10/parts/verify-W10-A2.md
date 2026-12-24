W10-A2, the size of a picture. The runs below are on add9f55a, before the merge of wp/10-join 8777ea71 (merged head e150488b: runs-W10-A2.sh, not run yet).

- Red (64c345dd, tests only): out/W10-A2-red.txt, 24 failed, all for the missing columns or the missing migration; 45 passed.
- Green: out/W10-A2-green.txt, Pint and Larastan clean, 118 passed (475 assertions), exit 0. Test files unchanged since red.
- Neighbours: out/W10-A2-near.txt, 291 passed (1774 assertions), exit 0: picture race, schema, Core/Files, CMS pictures, home, blog, Architecture.
- Existing tests changed in the red commit, as the task asked: SiteCmsPagesTest (sizes instead of null; one read of files in low data, was 2). WebsiteSampleTest got one test more.
- NOT run: the JS test in out/W10-A2-lead.patch, tsc, a browser, the rest of tests/Feature/Web and tests/Feature/Admin.
