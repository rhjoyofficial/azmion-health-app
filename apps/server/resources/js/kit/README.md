# The UI kit (`resources/js/kit`)

The shared parts every page is built from: actions, forms, data, display, feedback, layouts, navigation, i18n, theme. A page imports from the kit; it does not copy a part. The living catalogue is the gallery at `/dev/ui-kit` (local only). The rules the kit is built to are in plan-WP-06 and the repo `CLAUDE.md`.

This file documents the pieces that other work packages plug into. A piece is added here when a second work package has to follow a contract to use it.

## The admin menu registry (`navigation/admin-nav.ts`)

Shared base of WP-08 and WP-09 (plan-WP-09 decision 46, CR-15). The ONE menu tree of the admin panel. Every work package that adds an admin page adds its item here; nobody keeps a menu of their own.

- `export const adminNav: NavNode[]`: the tree, three levels at most (group > item > sub-item). First level today, in order: `home`, then the groups `operations`, `clinical`, `finance`, `services`, `content`, `settings`, `reports`, then `security`. A group with no item the person may open is not shown, so the empty groups cost nothing until a work package fills them.
- A node is `NavNode` (`navigation/nav-tree.ts`): `key` (unique in the whole tree, lower-case with dashes), `labelKey` (a word of the `admin_nav` namespace), `icon` (first level only, a lucide icon), then either `href` + `permissions` (a page) or `children` (a group). Never both.
- `permissions: string[]` is new on `NavNode` with this piece: the item shows when `auth.permissions` holds ANY ONE of the keys. An empty list shows to nobody. (The older single `permission` field of the other menus still works; the registry does not use it.) Hiding is display only: the server authorises every route.
- `href` is the literal path of a GET route on the admin surface (`/admin/...`), and the item's key must be the key that route asks for with `can:`. So an item never shows to a person the page would then refuse.
- Who shows it: `AuthWorkArea` (`auth/session-timeout-dialog.tsx`) gives `adminNav` to `AdminLayout` for `surface="admin"`. The sidebar filters it with `visibleNodes(nodes, auth.permissions)`.

### Adding a page

1. The item in `adminNav`, under its group, in your work package's own block (a comment line with the WP number above it).
2. Its words in `lang/json/admin_nav/bn.json` and `en.json` (same keys in both, key = `admin_nav.<name>`).
3. Its line in `ADMIN_NAV_LEAVES` of `tests/Feature/Admin/AdminNavTest.php`: `key => [path from the top, href, permission keys]`, in menu order.

`AdminNavTest` reads `admin-nav.ts` as text, so the tree must stay plain data: strings in single quotes, numbers, icon names, lists and objects with plain field names. No calls (`route(...)`), no spreads, no conditions, no template strings; the closing `];` stays at the start of its line, and the list is the last statement of the file. The test fails with "admin-nav.ts must stay plain data" otherwise.

### What the tests hold

- `tests/Feature/Admin/AdminNavTest.php` (server): unique keys; at most three levels; a word in both languages for every node; an item has a route and keys, a group has children; every `href` is a GET route behind `auth` and `surface:admin`; every key is in the permission catalogue and is exactly what the route's `can:` asks; the list of pages equals `ADMIN_NAV_LEAVES`; the first-level order; the old `nav.admin.*` words are gone from the `nav` namespace.
- `navigation/admin-nav.test.tsx` (client): the shape again, the any-of filter, and that the admin work area shows the registry in both languages.
- Two route guards are read (`Tests\Support\AdminNavRules::routeGuard()`, plan-WP-09 decision 46): `can:<key>` and `can_any:<k1>,<k2>,...` (the Core route middleware `CanAny`: one of the keys is enough). An item with ONE key needs a route with `can:` and exactly that key; an item with more than one key needs a route with `can_any:` and exactly the same set. Either mixed shape fails. If a page is guarded another way (a policy in the controller), teach `routeGuard()` that way; until then the test fails for that page instead of passing unseen.
- Nothing after the list (finding E-1 of the base's independent check): only white space and line comments may follow the closing `];`, and the name `adminNav` appears once in the file, in its `export const` line. A module that imports the list and changes it elsewhere is not read by the test (display only: the server still answers 403).

### Words

The admin menu words live in `lang/json/admin_nav/{bn,en}.json` (34 keys today). They were `nav.admin.*` in the `nav` namespace until this piece; the gallery sample menu (`pages/dev/ui-kit/demo-menus.ts`) uses the same words with sample routes.

## A write that fails (`hooks/use-failed-answer-toast.ts`)

For Inertia every page is a success. With debug off the server used to answer a failed write with the error page, so a page said "Saved" about nothing, and what was typed was gone (WALK-W23A-2, N1). On a developer PC with debug on nobody saw it. Now, for every page and without anything to do for it:

- The server (`App\Http\Errors\ErrorPages`) answers a failed write of Inertia with its plain status, always. A page that is opened, and a form without Inertia, get the error page. `FailedWritesTest` walks every write route from the list of routes.
- `useFailedAnswerToast` (in `KitToaster`) says every failed answer in words, never with the white box of Inertia: 403 and 404 "this could not be done", everything else "we do not know whether it was saved, look before you press again", and a page or a list that did not come "could not be opened". A used-up limit keeps the words of the server (`useLimitToast`). A dead line is told the same way. An error page that comes after the redirect of a write is held back too.
- Whose failure it is stands in `lib/who-asked.ts`: every visit marks its own answers, and the server names the request that failed (`X-Dorodi-Failed`). `isBehindWrite(response)`: the write went on to a page and only that page failed or was refused. Then nobody knows whether it was saved, **whatever the status is, also 429, 403 and 404**. A page that reads `status` itself has to ask it; `lib/keeps-page.ts` and `useBookingVisit` do.
- A page that knows more says it itself, beside the button: return `false` from `onHttpException` and `onNetworkError` (`lib/keeps-page.ts` does it for a server that failed). Its words must be true for every status it takes. 5xx never means "not saved".
- Close a window, empty a form or go on in `onSuccess` and `onError` (`onDeferred` with a second step), never in `onFinish`: that one runs always, also when nobody knows.
- A page that was open too long (419) comes back with the error `expired`, which has no words: the notice of the server says it. It is an error so that `onSuccess` does not run. `sendAction` and every `run` above it do not call `onError` then, only `onFinish`; around a bare `router.visit` or `router.post` write `onError: unlessExpired(close)` (`kit/data/stale-write.ts`). A list of errors leaves out the empty ones.
- `requestJson` has no `message` for the statuses the framework words itself (401, 403, 404, 405, 413, 419, 5xx), unless the answer has a `code`. Say your own words then.
- In a browser test play a failure with `playedFailure()` (`kit/test/played-server.ts`); the played server throws when a failed write is played as a page.
- With debug on, a failed write is no longer shown as the page of Laravel in the white box. The cause stands in the log and in the network tab of the browser.

## A stale save on a form (`stale_write`)

Shared base of WP-08 and WP-09 (plan-WP-09 decision 53, plan-WP-08 decision 8). The server side is `App\Core\Http\ETag` and `StaleWrite` (see `app/Core/README.md`, section 6). What a page does:

- The page gets the record's version as a prop (the controller sends `ETag::of(...)` or `ETag::forModel(...)`), and the form sends it back as the field `version` with the save.
- When someone else saved in between, the server answers 409 with `X-Inertia-Redirect` to the page the form is on. The Inertia client follows it by itself: the page is visited again with the fresh values and the fresh version. No code in the form is needed for that.
- After that visit the page has `errors.stale_write` (the words, in the person's language) and one error toast. A form that wants the words next to its buttons reads `errors.stale_write`; the toast shows either way.
- What the person typed is not saved and is not kept: the form shows the fresh values. A form with a lot of typing may keep its own copy, but must never send the old `version` again.
- Inertia sends the redirect visit with the options of the refused write, so a write that sends a version sets `preserveState: keepUnlessStale` (`kit/data/stale-write.ts`), never a plain `true`: the page keeps its state after a save or a refused field, and starts again from the fresh props after a stale save. `sendAction` (every `useAdminRun` write) does it. Only a page whose fields ALL live in `useVersionedForm` keeps them after a stale save too (`preserveState: true`): long typing is not lost, the form is `outdated` and its Save stays off until the fresh values are loaded.
- The values of the form and the version it sends are ONE snapshot in state (22 Dec, lost update found in review). A write that keeps the page brings fresh props under a form that still holds the old values; a version read from the props at that moment would send old values as if they were current, and the server could not refuse them. Use `useVersionedForm(fresh, equal)` (`kit/data/versioned-form.tsx`) for every form whose fields live in state: send `form.version`, never `props.version`. An untouched form goes on from the fresh record; one with typing is `outdated`, keeps its own version, and shows `ChangedElsewhere` with the way to the fresh values. Call `form.saved(stored, sent)` in the `onSuccess` of its own save. Its test: rerender with a newer version, save untouched, and the new version must not go out with the old values.
- The base added no kit component for this. WP-09 step 5 ran it in a real browser with the real Inertia client (`pages/admin-stale-save.browser.test.tsx`, the role page; the server is played by a fake HTTP client, its side is proven by `RolePermissionsTest` and `StaleWriteTest`).
