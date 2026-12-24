# verify-C (WP-08 group C, consent): text for verify-WP-08.md

Branch `wp/08-c-consent`. Every output named here is in `H:/WORK/AZMION/wp08-scratch/out/`.

| Decision | What was shown | Test |
|---|---|---|
| 23 | One writer for every module: published patient texts only; the person, a family manager, or a caregiver with `consult_on_behalf` for a consult; one append-only row with the device; `consent.given` / `consent.withdrawn`, no proof in it | `RecordConsentTest` |
| 21, 23 | The consent of a caregiver invitation is repeated for its link: same text, giver and device, also when a new version was published since | `RecordConsentLinkTest` |
| 24 | Withdrawing tick 2 and tick 1; tick 1 needs a step-up and stops at the deletion-request contract, taken back when accepted again; the row of one purpose is not the whole text | `WithdrawConsentTest` |
| 24 | AI listening off and on alone, the service kept, event after commit, kept across a new version, never on while the required text is not given | `AiListeningTest` |
| 24, 25, 28 | What stays open while the consent is not current; consent history; the text of a row, a draft is 404; the flag cleared once the person is current; no query a row | `ConsentReachTest`, `ConsentGateRoutesTest` |
| 50 | Consent due for a dependant, given again by the family manager, offered after the own one | `DependantReConsentTest` |
| 25 | Drafts, one open version a key, no purpose dropped, both languages with their own text, publish with step-up and reason, old version retired, everybody asked again by a job, repaired by the daily check, doctor texts ask no patient | `ConsentTextPublishTest` |
| 28 (AD-57) | Search by POST with a reason for operations, patient accounts only, nobody named before the reason, logged and counted for admins too, other roles 403 | `ConsentLogTest` |
| Review W8E1 (H2, M10, d) | "Read the text" as paragraphs, cut by the same helper as the sign-up page; the way to agree again for the own person and a dependant; the sign-in gate tells a guest only that AI listening is off: no link, no dependant | `ConsentReachTest`, `DependantReConsentTest`, `AuthPagesWiringTest` |
| 24, 25 | Races with real commits at READ COMMITTED and REPEATABLE READ: withdraw against accept again (both orders), two publishes, two drafts | `AccountsConsentRaceTest`; without the locks: `W8C-red-race2.txt`, `W8C-race-publish-nolock.txt`, `W8C-race-publish-noretry.txt` |

## Fix round after the independent review (review-W8C/REPORT.md)

| Point | What was shown | Test |
|---|---|---|
| 23 to 25, 50 (H1) | Every request that gives a sign-up consent carries `shownLocale` beside `versions`; the row names exactly that key, version and language, whatever the language of the account, the request or a switch between the tick page and the details page. Missing, unknown or not published = 422, no row | `ShownLocaleTest`, `AccountsConsentRaceTest` |
| 24 (M1) | While a new required version waits AI listening is not allowed and cannot be turned on (409 `consent_required_for_person`); off is always open; the choice stays stored and counts again after the renewal | `AiListeningAnswerTest` |
| 24 (M2) | `AiListeningChanged` once, after the commit, whenever the answer or the stored choice changed, also through a withdrawal or a renewal, own and dependant; none when nothing changed, none for a publish | `AiListeningAnswerTest` |
| 24, 25 (M3, L4) | Publish against answer (own, dependant), withdrawal or publish against the request that clears the flag: both orders, both isolation levels, two real connections. The one who accepted the old text is asked again. No deadlock with the publisher | `AccountsConsentRaceTest` |
| 8, 25 (M4; review W8E2 H2) | Each language carries the version of its row, the page `draftVersion` of both drafts; a stale save or publish = 409 `stale_write`, nothing written; saving one language leaves an open page of the other one valid, new purposes do not. Trigger `zz_row_version` on `consent_documents` (migration 003055) | `ConsentTextPublishTest`, `AccountsConsentRaceTest`, `RowVersionTest` |
| 25 (M5) | No publish while the two languages hold the same title or the same text, spaces apart | `ConsentTextPublishTest` |
| 24, 50 (L2) | The optional tick can be given back from the consent page, own person and dependant | `OptionalConsentTest` |
| 24, 50 (L3) | With no required text published nobody is current and no answer is taken | `OptionalConsentTest` |
| 28 (L6; review W8E2 M5) | The no-match words of AD-57 name what was typed; the page gets every known text key for its filter | `ConsentLogTest` |
| Eight guards no test saw | One case each, red with the guard out (`W8CF-mut-*.txt`) | `ConsentGuardsTest`, `AccountsConsentRaceTest` |

Not joined yet: the deletion request behind `Consent\DeletionOnWithdrawal` (group F, CR-28; until then a tick-1 withdrawal
fails closed: nothing is written), and in step 4 (the lead) the callers of `Support/ConsentRows` and `Support/DependantOffers`, the pages of AD-36 and AD-57.

Numbers after the fix round (23 Dec, `W8CF-final-*.txt`): group files 208 passed; sign-up, re-consent, sign-in gates, routes, page contracts, Ui with
LangPlaceholders, RowVersion, AccountsSchema, OpenAPI and Architecture 553 passed; races 34 passed; vitest of `pages/patient/auth` 41 passed; Larastan, Pint,
types:check and vp fmt clean. Guards taken out one by one: 32 of 32 seen by a test (`W8CF-mut-race.txt`, `-feat.txt`,
`-feat2.txt`, `-dep.txt`): the eight of the review, the four it had no time for, twenty of this round. After the group run one more case came
into `ShownLocaleTest` (a dependant, page and request in two languages), run with its file: 35 passed (`W8CF-L1.txt`).
Not run by this group: the whole PHP suite, browser tests (`auth.browser.test.tsx` got the new prop, not run), the publish job on 100,000 accounts.
