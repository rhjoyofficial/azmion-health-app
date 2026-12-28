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
- One voice: the frame of a signed-in page says 5xx, a dead line and everything behind a write on the page itself (`FailedNote`, below) and tells so (`tellOnThePage`); then no message comes. Which words belong to what stands in one place, `hooks/server-words.ts`: the toast asks it, and so does `toast-region.tsx`, which keeps the words on the website until the toast is loaded. `one-voice.test.tsx` holds every case, with and without a frame.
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

## Where the focus is

- **A busy button** (`loading`) is `aria-disabled`, not `disabled`: it keeps the focus, and every press on it is held back. A test asks for `aria-disabled`. A text field with `disabled={busy}` keeps the focus too while somebody stands in it (`forms/switched-off.ts`): it is `aria-disabled` and only to read until the focus goes on, and Enter in it sends nothing. A choice, a switch or a list with `disabled={busy}` still loses it.
- **A page that a link opens** has the focus on its heading (`lib/heading-focus.ts`, called by `SkipLink` in every frame), unless it put it somewhere itself.
- **A page that answers a write** opens at its top when it is another page (`lib/next-page.ts`). `useAdminRun`, `useAccountRun`, `usePlainRun` and `useStepUp` do it by themselves; around a bare `router.post` write `useNextPage()`, never `preserveScroll: true`.
- **A question of the tone `danger`** has "cancel" first, on a phone too. Nothing to choose.

## A write without an answer (`feedback/failed.tsx`)

The line can break after the server did the work. So a write ends in one of three ways, and no page mixes them up:

- **Saved:** `onSuccess`.
- **Not saved:** a refusal, a used-up limit (429), a page that was open too long (419: a toast, and `onError` with the key `expired`, which has no words). Each says so itself. When the session is over too, the sign-in page says that the last step was not done (`LostStep`).
- **The end of the session** (`auth/session-timeout-dialog.tsx`, in every signed-in frame): typing and choosing count as activity and are told to the server once a minute at most (`lib/page-activity.ts`). At the end the history of the browser is forgotten (`lib/forget-history.ts`, the only place). Where something may be unsaved (`hasUnsaved()`) the page stays: the window offers the sign-in in a new tab, and "I have signed in" asks the server again. A save that met the end (419) is held the same way. A page that says it in its own place calls `keepMyself()` for that visit, so that only one of them speaks. Something that is nowhere else and no field, such as a recording, says so with `holdUnsaved()` (`useUnsaved` does it).
- **We do not know yet:** no answer, a fault of the server (500 and up), a page behind the write that was refused, or the person went on before the answer came. The frame of every signed-in page (`WorkArea`) listens and says it once: in the open Dialog, ConfirmDialog or Sheet, or else at the top of the page, with a button that opens the page as it is stored now. Never write "not saved" for this case.

A page does nothing for it. Only these need a line of their own:

- A page that is only a form, and what it makes stands on another page: give `AccountPage` its `back` and `failedWrite="create"` (`VaultFrame`: `backUrl`); the words lead there first. On any other page the button opens the page itself anew, and the words say that unsaved typing goes with it; a `back` stands beside it as a link.
- A page that closes a window or empties a field in `onError`: nothing was refused when the page was only open too long, so the window stays. `sendAction`, and every `run` above it, does not call `onError` then, only `onFinish`; around a bare `router.visit` or `router.post` write `onError: unlessExpired(close)` (`kit/data/stale-write.ts`). Never close in `onFinish`: it also comes when nobody knows.
- A write with an `Idempotency-Key`: keep the key until an answer comes, send the SAME key again, and put `<FailedNote what="repeat" />` on the page while no answer is there (example: `pages/console/application/form.tsx`). The server keeps the answer of a success only: a refusal, also a 303 with errors, frees the key (`Idempotency`). When a kept answer comes back, open the page anew and tell what stands there now (`useOwnForm`).
- A write that says it in its own place (a file card): return `false` in `onNetworkError` and `onHttpException`, and the page stays silent.

What the listener keeps apart (`feedback/failed-writes.ts`): a write that another request cut off is `left`, unless the same write (method and address) was sent again; a try that was turned away at the door brings back what was not known before it; a window tells only what happened while it was open; a part of a page that did not come has words of its own. A page that has told a failure itself and sends the next write from there leaves nothing behind (`isHeard`, `lib/who-asked.ts`). A page that says itself what became of a write that was cut off marks its visit with `noteHeard` in `onCancel`, because Inertia asks no callback of it then (`kit/media/video-send.ts`).

## A list with a private search word (`X-Dorodi-Search`)

Plan-WP-18 decision 21: a search word can name an illness, so it is never in the address, the history state, the browser storage or an error. `useListVisit` and `useCursorList` (`kit/data/use-list.ts`) send it as the one header they know, `X-Dorodi-Search`; there is no option for any other header, and a list that does not ask for it behaves as before. What a page does:

- `const list = useListVisit(prop, allowed, data, { search: true })` and, for a cursor list, `useCursorList(prop, data, allowed, { search: list.shownWord })`.
- The box shows `list.word` (it changes after Back, so a box with its own text follows it, as `SearchFilter` in `filter-bar.tsx` does) and calls `list.search(text)`; `list.search('', { filters: { kind: null } })` empties the box and the filters with one request. An emptied box sends no header. `list.searchError` holds the server's words about it (`errors.search`).
- Every filter, "Load more", `retry` and Back sends the word again. After Back the list is always asked once more: the history keeps the rows of a search but not its word, so without that an empty box could stand over found rows.
- A reload, and opening the list by a link, start with an empty box and the whole list.
- The word belongs to the signed-in person (`auth.user.id`): the first page of somebody else, or of nobody, ends every remembered word, also without a page load. Two adults can share one phone.
- After another write on the same page, call `list.retry()`: the server's answer to that write knows nothing of the word.
- A search that is not an Inertia list (a JSON GET) spreads `searchHeaders(word)` from `kit/data` into its request.
