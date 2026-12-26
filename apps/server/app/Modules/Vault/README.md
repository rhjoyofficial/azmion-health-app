# Vault module (M07)

The health record vault (spec/02 section 8): vault items, upload sessions, the timeline, observations (lab values), critical value rules and critical alerts. WP-04 built the tables and plain models; Actions, Policies, listeners and routes come with the vault and alert work packages.

## What the database already refuses

- Bad kinds, sources, statuses, outcomes and escalations (CHECK lists); an observation with neither a number nor a text; a critical value rule with no limit.
- A critical value rule written, changed or removed once its rule set has left draft, or inside a rule set of another kind (`core_rule_entry_guard('critical_values')`); TRUNCATE of the rule table.
- A second alert for one observation (`critical_alerts.observation_id` UNIQUE).
- A follow-up booking that does not name its alert back (composite FK `critical_alerts (followup_booking_id, id) -> bookings (id, critical_alert_id)`).

## For later work packages

- The alert escalation job (RT-35) and the follow-up booking Action set `bookings.critical_alert_id` and `critical_alerts.followup_booking_id` in one transaction: the booking first (it names the alert), then the alert.
- `critical_alerts.rule_id` may point at a rule of a rule set that is no longer active (carried, plan-WP-04 R8): the alert keeps the rule it was raised under.
- `timeline_entries.ref_type` has no CHECK list; the timeline listeners own the set of source types.

## Whose records a page shows

Every page of the patient side sends `barName` (`Support/VaultPages::barName()`): the person of the PAGE for a family manager and a caregiver, null for the own records and for an adult who only reads. `VaultFrame` requires it and puts it into the bar "acting for", without "Back to me". Only the menu entry follows the person who is picked on the home page. A new page of the vault sends `barName` too: under a wrong name a paper is saved for the wrong person, and that cannot be changed later.

## The rights of the person (plan-WP-18 decisions 51 to 53)

`DataRights/VaultSection` is the one section of the vault (`vault.items`): `VaultCopy` puts the papers with their files and the values into the copy of the data, and `erase()` empties what the person's side gave and keeps what a doctor or a lab made or rested a decision on. It deletes no file itself: `DeleteErasedFilesJob` does, and what that job leaves behind is finished by the purge (files of papers) and the sweep (files no paper names). `ItemTombstone::free()` is the one rule for which paper may be emptied; the purge and the erasure both ask it.

## Shares with a doctor (plan-WP-18 decisions 39 to 41)

- A share never shortens anything: a paper that this doctor can read until later keeps the later end. Only a stop ends it earlier.
- So nobody may take the end that was asked for as the end that holds. `ShareItemsWithDoctor` gives back `SharedPapers`: the live share of every chosen paper with its real end, and `kept()`, the papers that kept a later one (compared to the minute, as the pages print it).
- Web: before a share the page asks `readsUrl` of the chosen doctor (`SharesController::reads()`, behind the same guard as the form) and names the real ends in the question. After it, "My shares" says what the server did (`justShared`).
- API: `POST .../shares` answers with the real `ends_at` of every chosen paper, also of one that kept its later end. An app shows these ends and not the one it sent. `GET .../shares` gives the same ends before a share.
