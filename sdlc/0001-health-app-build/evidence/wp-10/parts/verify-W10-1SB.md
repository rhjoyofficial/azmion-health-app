# W10-1SB verify text (branch wp/10-1sb)

## Pairs
1. red e1114547, code ca6b2601. Red: 225 of 524 failed (out/W10-1SB-red-a.txt 213, red-b.txt 12), each for a missing class, table, setting or prop. A first red batch in one command hit the 590 s limit and counts for nothing (out/W10-1SB-red.txt). Green: 522 of 524 (green-a, green-b), Larastan no errors.
   The planted file WebReachesModules.php was corrected before the commit (Pint had moved its marks), after the first batch, before red-a and red-b.
2. Lead decisions G1 + G12: red commit "test: WP-10 the counts of the home page and the words ..." (4 failed, out/W10-1SB-g12-red.txt), code after it.
   That red output also names ZzTmpGoneTest: a trial file, never committed, deleted.

## The two tests that failed before the merge
SiteFrameTest "the database is gone" with 404 and 503: IndexingRule threw. The lead's e8c6693c on wp/10-join holds the same rule; merged in 09fa2fe1. Trial of that rule before the merge: 72 passed (out/W10-1SB-trial.txt).
out/W10-1SB-near-a.txt (Web, Ui, limits, schema neighbours, before the merge): 709 of 715; these two and four of SiteRateLimitTest:84, whose list of props of the 429 page I had missed (site and seo join, own test commit).
near-b, near-c, near-d (the rest of the neighbours) never ran: the PC was low on memory. After the merge: out/W10-1SB-merged-{a,b,c,stan}.txt.

## Names round 2 builds on (App\Modules\Web\Support unless said)
- SiteUrl::path(route, locale, params), full(...), absolute(path), file(path), other(route, params): ?string, has(route)
- SiteRedirect::toList(route, locale, passed): site.doctors (q, filter[...], cursor), site.blog (topic, cursor), site.videos (q, topic, cursor)
- new Seo(title, description, canonical, alternates, mayBeIndexed, ogType, image, structuredData); Seo::first(...texts)
- SiteProps::page(request, seo, languageHrefs = []): array{site, seo}; SiteProps::error(request, status, mayRead)
- SiteLinks: frame(locale), ::fixed(locale), ::seeDoctorNow(): ?string, ::book(doctorId), ::doctorSignUp(): ?string
- SiteBlocks::build(blocks, lowData), picture(fileId, lowData): signatures, throw until A builds them
- App\Modules\Web\Settings\StoreAddress::link(key, value): ?string, accepts(key, value)
- App\Modules\Admin\Actions\ReadLiveCms: liveSlugs(kind, locale) built; listLive, alternates, sitemapEntries, liveTopics, posts(..., topicSlug, withImage), post(..., withTopics) throw until A builds them
- App\Modules\Admin\Actions\CmsImageCopies::forFiles(ids): array<id, list<{width, bytes}>> built
- Tests\Support\SiteFixtures: siteFakeDoctors(count), doctorId(n), topic(slug, over), putTopics(entry, ...topics), imageCopy(fileId, width, bytes), queries(closure)
- views/site/head.blade.php, data-inertia keys: title, description, robots, canonical, og:url, alternate-bn, alternate-en, og:title, og:description, og:type, og:image, og:site_name, ld

## Not tested
A real browser (the head after an in-page visit), the served run, real Garage, concurrency on cms_topics (group T's races).

## After the merge (head 09fa2fe1)
merged-a 627, merged-b 169, merged-c 139 passed, 0 failed; Larastan no errors; Pint 1276 files; vitest no-raw-html 3 of 3.
