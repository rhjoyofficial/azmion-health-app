CLEAR
22 Dec 2026, after the changes of 22 Dec, sha256 of site-pages.d.ts: 469a637a2612c5fabeb3f03ac9b2187059a6003ab2be64082ec5596e7ea833c6

# Privacy review of `site-pages.d.ts` (WP-10, decision 39)

22 Dec 2026, independent reviewer (RW10-PRIV), read only. Read: the type file and its NOTES, plan-WP-10 (decisions 4 to 23, 26 to 33, 39, 40, routes, risks, proof, Interfaces with WP-11, T1 to T5, Joy's answers), plan-WP-11 decisions 18, 47, 48, 58, requirements FR-DOC-07, FR-BKG-01, FR-BKG-04, spec/02 (doctors, qualifications, fees), spec/06 WB-04 and WB-05, and the code on `healthcare-app-base10` (f7494704).

**Result: 0 BLOCKER, 1 HIGH, 5 MEDIUM, 10 LOW.** No key of the file publishes a visitor, a patient or a staff member by itself. T1 (blog cursor) and T4 (blocks, `auth`) close the worst points of NOTES section 5. What is left: values the type cannot hold and no named test holds (P1), ids that carry a time (P2), a doctor's sex (P3), and four texts that promise more than the code or the plan does.

**What the gate needs before the round 2 briefs:** P1, P3, P4, P5, P6 and the text changes of L1, L2, L3 and L6 written into the type file or the plan. P2 and the other LOW items have an owner and a time in their own line and do not hold round 2. If the lines are taken word for word, a diff check of the changed lines is enough; other wording goes through decision 39 again.

## HIGH

### P1. Most leaks that matter pass the contract test in green, and no named test holds the values
Keys: `publishedOn`, `structuredData`, `olderHref`, `errors`, `sex`, `bio`, every `href`.
**Proof.** I ran `PagesContract` as it stands on f7494704 against this type file, with planted props (a throw-away copy outside the repos). Two controls were caught (`authorName` on a post, `contactPhone` on a doctor). All of these gave NO mismatch:

| Planted | Reader says |
|---|---|
| `publishedOn: '2026-12-22T03:14:15.926535Z'` | nothing |
| `structuredData` with an author and `dateModified` | nothing |
| an object in a text key (`bio: {pending_bio: ...}`, `structuredData: {...}`) | nothing |
| an entry id and time in `olderHref` | nothing |
| `errors: {phone: '01700000000 is taken'}` (a `Record` is never looked into) | nothing |
| `sex: 'other'` | nothing |
| `fileId` in a block, a user in `auth` | nothing (T4 covers these two) |

Decision 40 pins the KEY set of `forSite()`, not what is inside. So T4 is needed but not enough.

**New plan line, after T4:**
> **T6. `SitePagesContractTest` also checks values, on every page of `SitePageComponents`, in bn and en.** (a) `errors` is empty and the shared props are held against `SiteSharedProps`, exactly five keys. (b) A key typed `string`, `number` or `boolean` never holds a list or an object. (c) `publishedOn`, `availableFrom`, `first` and `last` match `YYYY-MM-DD`; `nextFreeAt` matches `YYYY-MM-DDTHH:MM:SSZ`; every closed union holds one of its own values. (d) Every UUID anywhere in the body (props, head, structured data, Inertia's own `url`; a value of `cursor` is looked at decoded too) is the id of a public doctor, or the file id of a live picture inside `/media/`, `/doctor-media/` or `/brand/logo/`. (e) A marked world is seeded once and none of its marks is in any body: the name and phone of the editor, the reason of a publish, the name of an uploaded file, the title of a draft, of a post scheduled for tomorrow and of an unpublished page, the name of a switched-off topic. `SiteDoctorsTest` does the same for a contact phone, a pending bio and a hidden doctor's name (against the fake now, against the real binding in the PR that merges second). Each of (a) to (e) is shown red once with its planted leak.

## MEDIUM

### P2. The public ids of doctors and pictures hold a time (NOTES 5.5 and 5.6)
Keys: `DoctorCardData.id`, `photoUrl`, `photoSmallUrl`, `SitePicture.url`, `SitePictureCopy.url`, `ogImage`, `brand.logo_url`, `SiteDoctorItem.href`.
**Why.** `FileStore::keep()` makes each id with `Str::uuid7($now)`: the first 48 bits are the millisecond of the upload. T3 cut `publishedOn` to a day because "the exact time would tell when somebody pressed the button"; the picture of the same post still tells when a member of staff was at work, to the millisecond. `doctors.id` tells the moment the doctor's application was started (plan-WP-11 decision 6 makes the row at sign-up): FR-DOC-07 does not make that public. The random part (74 bits) cannot be guessed, so this is no way to hidden doctors or drafts. Harm is small, but these addresses are copied for ever and cannot be changed after indexing is on; today no real data exists and the change is one line each.
**Smallest change (no new column, no change of a page or of this file):** a random UUID for the two kinds of row whose id is a public address.
- `FileStore::keep()`: `$id = strtolower((string) ($path->bucket === Bucket::PublicMedia ? Str::uuid() : Str::uuid7($now)));` (Core; the lead). It covers logo, CMS pictures, doctor photos and covers. `Str::isUuid` and the routes take both kinds.
- `Doctor` model: `public function newUniqueId(): string { return (string) Str::uuid(); }` with the comment "the id is the public address of the profile: it must not tell when the doctor applied" (WP-11). The column default may stay `uuidv7()`; `SchemaConventionsTest` pins only that.
- One sentence in the CR list for spec/02 section 1 (F1). Give the same question to the review of `site-videos.d.ts` (`health_videos.id`).

**Tests:** `FileStoreTest`: a `public-media` file id is version 4, a file of a private bucket stays version 7. WP-11's sign-up test: the new doctor's id is version 4.
**When:** before the first real doctor or picture, at the latest before `site.indexing_enabled` is switched on. If the lead refuses, write it down as accepted; I would not hold the site for it.

### P3. `sex`: sent and not printed, and `other` would be published about a named doctor (NOTES 5.5)
Keys: `DoctorCardData.sex`, `filters.sex`, `options.sexes`.
**My weighing.** FR-BKG-01 orders a filter by sex, and a filter makes the answer public: whoever asks for `female` gets the list. So `female` and `male` in the card tell nothing new. Two things remain. (1) FR-DOC-07 does not name sex among the public facts and nothing prints it, so decision 39 ("no field a page does not show") fails here. (2) `doctors.sex` may be `other`. Printed beside a full name and a BMDC number that is sensitive, it can put the doctor in danger, and no requirement asks for it: patients filter for a woman or a man.
**Smallest change.** The PHP value object keeps its field (adapter, fake and filter untouched); only the output loses it.
- `DoctorCard::toArray()` and its `@return`: take out `sex`. `DoctorCardData`: take out `sex: string;`, and the key from the kit's tests, the dev gallery and the fixture of `site/doctor-strip.test.tsx`. If the patient web needs it later, WP-12 asks for it, for signed-in people.
- `site-pages.d.ts`, `SiteDoctorsPageProps`: `filters.sex: 'female' | 'male' | null;` and `options.sexes: ('female' | 'male')[];`
- `SiteDoctorItem`, last sentence of the comment becomes: "The doctor's sex is not a field of the card: it is not shown. The list can be filtered by it (FR-BKG-01), with `female` and `male` only."
- `DirectoryOptions` doc block and plan-WP-11 decision 48 (`options`): "the sexes in use among `female` and `male`; `other` is never offered". `DoctorSearchRequest` already takes only what `options()` offers, so `filter[sex]=other` is then the redirect of decision 8.

Left over, accepted: a doctor who is in neither filtered list can be found by elimination. It says "in neither list" and no more; the doctor stays in the plain list and in every other filter.
**Tests:** `SiteDoctorInputTest`: `filter[sex]=other` is redirected with a doctor of that value in the fake. `SiteDoctorsTest`: no `sex` key in a card, and that doctor stands in the plain list. The same two against WP-11's adapter.

### P4. `structuredData` is a free string, and the plan still tells the builder to write "dates" (NOTES 5.3)
**Why.** The type says the right thing. Decision 14 still reads "`BlogPosting` on a post (headline, dates, publisher = the brand)", and `SiteSeoTest` (group C, Proof) checks only a `</script>` title. The normal second date is `dateModified`: when a member of staff last saved the text.
**Plan text.** Decision 14: "`BlogPosting` on a post (headline, the publish day, picture, address, publisher = the brand; no author, no `dateModified`)". And where T1 and T3 overrule older words, correct those words too, because a builder reads the decision first: decision 8 (the cursor "base64url JSON `{t, id}`"), decision 16 (`sitemapEntries`, "last change" becomes "the Dhaka day of publishing").
**Test, one line for group C:** "`SiteSeoTest` decodes the structured data of every page and holds it to an exact list of keys at every level: Organization (name, url, logo), WebSite (name, url), BlogPosting (headline, datePublished as a day, image, url, publisher with name and logo), FAQPage (mainEntity: Question name, Answer text), beside `@context` and `@type`; any other key is red (shown red with `author` and with `dateModified`). It is null on the doctor pages and wherever `robots` does not say `index`."

### P5. `isDraft` of a legal page does tell of a newer text that waits (NOTES 5.9)
**Why.** The type promises "it is never used to say that another, newer draft exists". The code on main does it in one case: `is_legal_draft` belongs to the entry, and `PublishCmsVersion` sets it at once when somebody without the right "publish as final" SCHEDULES a version. The final text that is live now then shows the draft mark until the new one goes live. plan-WP-09 decision 43 chose this knowingly ("a little before the new text is live, which is the safe side"). Saving a draft without a schedule does not touch the flag (checked).
**Harm:** the world learns that a new legal text has a date, not what it says; and a final text is called a draft for that time. The other direction (a text nobody approved, shown as final) would be much worse, so do not simply reverse it.
**Smallest change: make the words true.** The comment of `SiteLegalPageProps.isDraft` becomes:
> Shows the draft mark and the warning line, on paper too, so that nobody takes the text for final. A newer draft that is only saved never changes it. One known case (plan-WP-09 decision 43): when somebody who may not publish as final schedules a newer text, the mark comes back on the text live now at once, a little early, which is the safe side.

**Test, `SiteLegalTest`:** a final text stays `isDraft: false` after a newer version is saved and after one is scheduled as final; it is `true` after a schedule by a content editor (the known case, pinned on purpose).
Better, not asked for this gate: the flag of a schedule in a column of its own, read only once the schedule is due. It belongs to the next change of that table.

### P6. The head of a doctor's page: nothing says what it may hold
Keys: `seo.title`, `seo.description` on `website/doctor`.
**Why.** NOTES 16 keeps the doctor's photo out of link previews because other companies keep the preview after a doctor has left. The words of the head are kept in the same way, and the plan gives only "else built-in words". A builder will most naturally use the bio, the fee or the next free time.
**New text, at the end of the comment of `SiteSeo.description`:**
> On a doctor's profile the head holds the title and name, the first speciality and built-in words, nothing else: never the bio, the BMDC number, a fee or a free time. Copies of a head stay with other companies after a doctor has left.

**Test:** `SiteDoctorsTest`: with a marked bio, fee, number and free time in the fake, none of them stands in `seo` or in the printed head.

## LOW

- **L1. The header of the file, three statements that are not exact.** (a) "No id of ours, with two exceptions": the logo is a third (`/brand/logo/{file id}`). (b) "only the head holds full addresses": `brand.logo_url` is full too (`BrandTheme::logoUrl()` uses `PublicUrl::to()`). (c) "The one thing a visitor typed that comes back": Inertia's own `url` field holds the asked address with `q` and every unknown parameter; decision 8 knows it, a reader of this file does not. New text: "No id of ours, with three exceptions that ARE public addresses: the doctor's public id (decision 29), the file id of a picture inside a /media/ or /doctor-media/ address, the file id of the logo (WP-09)."; at the links rule: "Two exceptions: the paging of the doctor list (SiteDoctorsPageProps) and `brand.logo_url`, a full address from APP_URL."; at the visitor rule: "(Inertia adds the asked address itself as `url`, beside the props; no code of ours copies from it.)"
- **L2. `SiteImageBlock` with `missing: 'gone'` still sends `alt` and `caption`.** The page prints the site's own words then, so both are sent and not shown; and a picture may have been taken back because of what it shows. Rare: `DeleteCmsImage` refuses while a live version names the picture. New comment line: "`gone`: the picture was taken back (the site's own words); `alt` is then an empty text and `caption` null: what the picture showed is taken back with it." Test: a case in `SiteCmsPagesTest` that marks the file row deleted under a live page.
- **L3. `SiteErrorPageProps.status` allows 403.** On this surface a 403 can only mean "it is there, but not for you", which decision 17 forbids; no site route has a reason to give one. New text: `status: 404 | 429 | 500 | 503;`, and `ErrorPages` turns a 403 of a request in the group `site` into the common 404. Test: a probe route in the group that aborts 403 gives the 404 body byte for byte (`SiteNotFoundTest`).
- **L4. A link of an editor into our own admin.** `SafeHref` takes every site path, so an address copied from the browser bar (`/admin/cms/entries/{entry id}`) is published with an internal id. A guest gets nothing from it but the id. Change, for `SiteBlocks` (group A): "a link into `/admin`, `/api`, `/dev` or `/horizon`, as a path or as a full address of APP_URL, is sent without `href` (its words stay as plain text); such a button is not sent". Test: one case each in `SiteCmsPagesTest`.
- **L5. `qualifications[].year`: keep it.** It lets a reader guess an age within a few years. FR-DOC-07 asks for the qualification, not the year, but doctors normally show it, the column may be empty, and a reviewer sees it. Two conditions: the page prints it, and WP-11's form says beside the field "optional, shown on your public page" (plan-WP-11, route `PUT /console/application/qualifications`: the year may be left out). Test: that route accepts a qualification without a year.
- **L6. `publishedOn` is the day of the LAST publish.** `PublishCmsVersion` sets `published_at` to now at every "publish now", so a corrected typo gives the post a new day and moves it to the top of the list. As privacy: one day, acceptable. As a promise ("The Dhaka day it went live", "No last change"): not exact. New text: "The Dhaka day the text shown now went live; a post published again after a correction gets the new day." Whether a correction should move a post to the top is a product question for the lead.
- **L7. Fees that start later.** plan-WP-11 decision 48 says "live now" for `feeFromTaka` but not for the rows of `fees`. A fee with a future start is unpublished. New words in decision 48 and in the comment of `SiteDoctorDetails.fees`: "only fees in force now; a fee that starts later is not sent". Test in WP-11's adapter test: a future row beside a live one; the profile shows the live one only.
- **L8. The JSON API keeps the exact time.** T3 looks at `changed_at` only; `PublicCmsController` also gives `live_at` to the second, for the same posts, to anybody. Outside this file. Add to T3: "and `live_at`: the day, or a written line why an app needs the time".
- **L9. The doctor cursors.** Readable base64 of time, name, id and direction (decision 48). All of it stands on the card, so nothing new, as long as the parts come from a row that is SHOWN and never from the extra row read to see whether a page follows, and no filter or `q` is packed in. Keep it readable: an encrypted cursor would break the ETag, as in T1. Test, one assertion in WP-11's `DirectoryCursorTest`: decoded, the parts are those of the first or last card of the page.
- **L10. `labelKey`, `titleKey`.** Names of words, not a secret (the word files go to every browser). A key without a word would print itself. `SiteLinksTest`: every key sent exists in `lang/json/nav` in both languages, and no `labelKey` holds a space.

## Weighed and accepted, no change

- **`brand.version`**: the number of stored brand changes, so a count of admin acts, without who or when. `GET /api/v1/meta/app-config` gives the same number, so hiding it only here wins nothing, and the kit repaints by it.
- **`nextFreeAt` and the order**: somebody who asks every minute can see free times go and so guess how busy a doctor is. FR-DOC-07 and FR-BKG-04 demand the field; it never says who booked.
- **BMDC number, fee, photo**: public by FR-DOC-07, spec/06 and Joy's answer W11. The bio and a new photo wait for a reviewer (plan-WP-11 decision 47), the right guard against a phone number in free text.
- **`prefs`**: come from the visitor's own cookies and go back to that visitor only, under `private, no-cache`. They must never be read from an account: `SiteGroupTest` (counting user resolver, equal bodies) holds it, also after WP-08 merges.
- **`sampleMode`, `isSample`, `robots`**: they say that the site is not open yet, which the page itself says on purpose.
- **`apps`, `perks`, `videosHref`, `doctorSignUpHref`, `picture: null`**: one null with several private reasons and one public meaning. The wide 404 comparison and `StoreAddressTest` hold them.
- **T1, the slug as cursor**: a slug that is unknown, a draft, scheduled or live only in the other language must give the same 302, so the parameter cannot be used to ask whether a post exists. Add these four to the cursor cases of `SiteInputTest`.
- **`consent.texts[].version`**: tells how many versions there were. Needed: a patient compares it with the text accepted. Audience `patient` only (`PublishedConsentTextsTest`).
- **Free text of an editor** (a phone, a name, `mailto:`, `tel:`): no type and no test can judge it; it is the editor's act, audited.

## What the page shows less than the props say

`sex` (out, P3); `alt` and `caption` of a picture that is gone (empty, L2); `brand.name_en`, `name_bn` and `version` (shared shape of the kit, public anyway); `photoUrl` beside `photoSmallUrl` in a list (the same picture, public); `DoctorCardData.id` beside `href` (the same id); `SiteTopic.slug` beside its `href` (needed to mark the chosen topic); `services[].slug` (the anchor); `prefs.locales`. Only the first two need a change.

## Verdict per key

OK = may be published as it is. Pn, Ln = OK with that change.

| Type | Key > verdict |
|---|---|
| header comment | L1 |
| `SiteSharedProps` | `errors` > OK, held by P1 (a) · `brand` > OK, `logo_url` P2 and L1, `version` accepted · `prefs` > OK · `auth` > OK, T4 · `sampleMode` > OK |
| `SiteLink` | `href` > OK, P1 (d) · `labelKey` > L10 |
| `SiteFooterColumn` | `titleKey` > L10 · `links` > OK |
| `SiteFrame` | `homeHref`, `menu`, `footer`, `languageHrefs`, `signInHref`, `bookHref` > OK (the same on every 404) |
| `SiteAlternate` | `locale`, `href` > OK (live twins only) |
| `SiteSeo` | `title`, `description` > P6 · `canonical`, `robots`, `alternates`, `ogType` > OK · `ogImage` > P2 · `structuredData` > P4 |
| `SitePictureCopy` | `url` > P2 · `width` > OK |
| `SitePicture` | `url` > P2 (`ImageReencoder` writes the original again: no EXIF, no place) · `copies` > OK |
| `SiteSpan` | `text`, `marks` > OK · `href` > L4 |
| `SiteHeadingBlock`, `SiteParagraphBlock`, `SiteListBlock`, `SiteFaqBlock`, `SiteCalloutBlock`, `SiteDividerBlock` | all keys > OK, T4 (built key by key) |
| `SiteImageBlock` | `type`, `url`, `copies` > OK, P2 · `alt`, `caption` > L2 · `missing` > OK (a public fact about this page) |
| `SiteButtonBlock` | `type`, `label` > OK · `href` > L4 |
| `SiteBlock`, `SiteBlockTypes` | OK, T4 is needed: the reader does not see inside |
| `SiteQuestion` | `question`, `answer` > OK |
| `SiteTopic` | `slug`, `name`, `href` > OK |
| `SitePostCard` | `title`, `summary`, `href` > OK · `publishedOn` > L6, P1 (c) · `picture` > P2 |
| `SiteDoctorItem` | `doctor` > see `DoctorCardData` · `href` > P2 |
| `DoctorCardData` | `id` > P2 · `name`, `title`, `specialities`, `qualificationLine`, `bmdcNumber`, `languages`, `feeFromTaka`, `nextFreeAt`, `isSample` > OK · `photoUrl`, `photoSmallUrl` > P2 · `sex` > P3, out |
| `SiteServiceCard` | `title`, `summary`, `href` > OK |
| `SiteHomePageProps` | `site`, `hero`, `actions`, `howItWorks`, `services`, `doctors`, `perks`, `questions`, `videosHref`, `apps`, `posts` > OK · `seo` > see `SiteSeo` |
| `SiteServicesPageProps` | `site`, `seo`, `intro`, `services` (slug, title, summary, blocks) > OK |
| `SiteFaqPageProps` | `site`, `seo`, `topics` > OK |
| `SiteCmsPageProps` | `site`, `seo`, `title`, `summary`, `blocks`, `doctorSignUpHref` > OK |
| `SiteBlogPageProps` | `site`, `seo`, `posts`, `topics`, `currentTopic`, `allHref`, `newestHref` > OK · `olderHref` > OK with T1, P1 (d) |
| `SitePostPageProps` | `site`, `seo`, `title`, `topics`, `blocks`, `healthNote` > OK · `publishedOn` > L6, P1 (c) |
| `SiteLegalIndexPageProps` | `site`, `seo`, `pages`, `consent` > OK |
| `SiteLegalPageProps` | `site`, `seo`, `title`, `blocks` > OK · `isDraft` > P5 |
| `SiteLegalConsentPageProps` | `site`, `seo`, `texts` (title, version, paragraphs, isDraft) > OK (this `isDraft` is read from the published text itself) |
| `SiteDoctorsPageProps` | `site`, `seo`, `doctors`, `listHref`, `availableDays` > OK · `filters` > OK, `filters.sex` P3 · `options` > OK, `sexes` P3 · `previousCursor`, `nextCursor` > L9 |
| `SiteDoctorFee` | `speciality`, `kind`, `mode`, `taka` > OK |
| `SiteDoctorDetails` | `bio` > OK (reviewed by a person before it shows) · `qualifications` degree, institute > OK, year > L5 · `fees` > L7 |
| `SiteDoctorPageProps` | `site`, `doctor`, `bookHref` > OK, see the types above · `seo` > P6 |
| `SiteErrorPageProps` | `site`, `seo` > OK · `status` > L3 |
| `SitePageComponents` | OK (component names stand in every Inertia page) |

Not checked: the pages and controllers themselves (not built yet), `site-videos.d.ts` (its own review), WP-11's adapter code (plan only). No test suite was run; the reader run of P1 is the only thing executed.
