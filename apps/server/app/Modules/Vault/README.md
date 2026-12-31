# Vault module (M07)

The health record vault (spec/02 section 8): vault items, upload sessions, the timeline, observations (lab values), critical value rules and critical alerts. WP-04 built the tables and plain models; Actions, Policies, listeners and routes come with the vault and alert work packages.

## What the database already refuses

- Bad kinds, sources, statuses, outcomes and escalations (CHECK lists); an observation with neither a number nor a text; a critical value rule with no limit.
- A critical value rule written, changed or removed once its rule set has left draft, or inside a rule set of another kind (`core_rule_entry_guard('critical_values')`); TRUNCATE of the rule table.
- A second alert for one observation (`critical_alerts.observation_id` UNIQUE).
- A follow-up booking that does not name its alert back (composite FK `critical_alerts (followup_booking_id, id) -> bookings (id, critical_alert_id)`).

## Measured values (plan-WP-18 decisions 25 to 29)

- `database/data/observation-types.php` is the list of what may be typed, each kind with one unit. `ObservationTypeSeeder` keeps the table equal to it at every deploy. The limits that make a value dangerous are rule data of the medical lead; a kind that needs limits and has none cannot be saved.
- `RecordObservations` is the one way in: all values of a save or none, the danger check behind the lock of the person, the alert in the same transaction. It is shut while the setting `vault.values_open` is off.
- **Who sees a value is asked for the value, also when the paper is open.** A page of the patient's side reads through `VaultAccess::values()`; a doctor of a share or a consult through `ListValues::ofPaperForDoctor()`. A value or its paper can be hidden from one reader, and no page says that something is missing. The picture of the paper still shows the number.
- A value that is taken back disappears at once; its row goes with the hourly clean-up. A value that a doctor was shown stays.

## Dangerous values (decisions 30 to 38)

- `RaiseCriticalAlert` puts the value before the doctors on duty (`DutyRoster`, read from the shifts of the doctors module), or tells the patient's side at once when nobody is there. `vault:escalate-alerts` runs every minute in the scheduler and needs no queue: who was not answered in time gets the words of the medical lead with 999, helplines and hospitals, a notice and one SMS without a word about health.
- `AlertDesk` says who may open an alert: a doctor on duty now, a supervisor, and the doctor whose name stands on it until it is finished. Every opening stands in the access log, every look at the phone number in the audit log.
- `CallAfterAlert` opens the free consult in which the doctor who has an alert calls the patient (plan-WP-19 decision 21): the booking first, because it names the alert, then `critical_alerts.followup_booking_id`. That doctor reads nothing of the record before the patient's yes (`Booking\Support\ConsentHolds`), and a call that never came about ends with the outcome.
- `not_reached` leaves an alert open. `AlertOutcome` is the one rule for "open"; the index, the lists, the count, the health page and the deletion of an account all use it.

## For later work packages

- The care call after an escalation is the listener of WP-15 on `CriticalAlertEscalated`; the live board and the push are WP-19 and WP-33.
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
