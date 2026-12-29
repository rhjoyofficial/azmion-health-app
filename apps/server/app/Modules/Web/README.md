# Web module (M15)

App versions for the "please update" screen (spec/02 section 16, FR-WEB-05, FR-WEB-08). WP-05 built the table and a plain model; the endpoint the apps call at start comes with its feature work package. Website pages, blog and legal pages live in `cms_entries` (M11 Admin); patient web booking uses the Booking and Calls tables.

## The public website (plan-WP-10)

- Every page carries the middleware group `site`, the two feeds `site-feed`, `/` its own pair (`bootstrap/app.php`; the order is explained there). None starts a session, sets a cookie or asks who is reading. A new page goes into one of `routes/site-*.php`, or into the group `site` from its own module.
- The language is the first part of the address (`Http/Middleware/SiteLocale`); the `locale` cookie only decides where `/` goes. `UiPreferences::localeCookie()` is the one place that makes that cookie.
- Shared props: `SharedUiProps::forSite()`, an explicit list. Errors: `website/error`, also for paths no route knows (`site.fallback`). A first path part that belongs to another surface is listed in `SiteNotFoundController`.
- No address comes from the request. `Support/SiteUrl` makes every one: `path()` for a link, `full()` for the head and a redirect, `other()` for a page of another package (null until its route exists). A page address that does not start with `/bn` or `/en` throws. No `back()`, no `Referer` (architecture test).
- Every page sends `...$siteProps->page($request, new Seo(...))`: the frame (`SiteLinks`, menu and footer) and the head (`Seo`, printed by `resources/views/site/head.blade.php`). The error page takes `SiteProps::error()`, which reads nothing on a 500 or 503. "Health videos" stands in the menu, the footer and on the home page only while one is public in that language.
- Search engines: `IndexingRule` decides, the head, the header, `/robots.txt` and `/sitemap.xml` follow it. `Actions/BuildSitemap` lists every public address once per language with its twin; a new public page adds its line there. `Support/SeoJson` makes the structured data (home, post, video, FAQ). No author, no last change, and of a doctor only the name and the first speciality in the title: copies of a head stay with other companies.
- A refused list (bad filter, stale cursor) answers with `SiteRedirect::toList()`.
- Every 4xx of a page is the common 404, a form sent to a website address too (`App\Http\Errors\ErrorPages`); only a 429 has a page of its own.
- CMS texts come from `Admin\Actions\ReadLiveCms` only and pass `Support/SiteBlocks` before they leave: built key by key, links checked again (none into `/admin`, `/api`, `/dev`, `/horizon`), pictures as addresses with their copies. Look the copies of a whole page up once (`SiteBlocks::copies()`). A picture that was taken back leaves with its alt text and caption.
- Pages live in the CMS under a fixed slug: `home` (hero), `services` (introduction), `how-it-works` (its first list is the three steps), `perks`, `for-doctors` (doctor sign-up button). `home` and `services` have no address of their own slug.
- The home page is one class, `Actions/BuildHomePage`: a section without data is null or an empty list; a count of 0 in the settings asks nothing.
- The blog list takes `topic` and `cursor` (the slug of the last post) and nothing else. With any other parameter it is not for search engines. A topic without a live post in the language is a 404, a stale cursor goes to the first page.
- A visitor gets days (`DhakaTime::date`), never moments, and never when a text was last changed.
- This module reads another one through its Actions and Events only (architecture test).
- The store addresses of the apps (`apps.*_store_url`) pass `Settings/StoreAddress` when saved, and `StoreAddress::link()` again before one is printed.
- Limits, all per IP: `rate_limits.site` (pages), `rate_limits.site_search` (doctor list with search text), `rate_limits.media` (pictures).

## What the database already refuses

- `app_versions`: an app other than `patient_app` / `doctor_app`, a platform other than `android` / `ios`, a version that is not `x.y.z`, a minimum above the latest (compared as numbers: 1.9.0 < 1.10.0), a store link that is not https, and a second row for the same app and platform.

## For the feature work packages

- Two homes for one fact (plan-WP-05 R21): `app_versions.min_supported_version` drives the update screen; the setting `app.min_version` is read only by the 426 middleware. WP-15 reconciles them by CR.
