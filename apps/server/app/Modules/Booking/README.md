# Booking module (M04)

From "is there a danger sign" to a paid consult that can be moved and cancelled (WP-12a; tables of WP-03, extended by migrations 012000 to 012020). The line of "a doctor now" is 12b (tables extended by migrations 2026_12_28_012030 and 012040); referrals are 12c (migration 2026_12_30_012050).

## Order of the locks

Whoever writes takes the rows in this order and leaves out what it does not need. Another order is a deadlock.

1. the family and the person: `PersonGuard::hold()`
2. the login that books: `StillSignedIn::assert()`
3. the slot, two slots by their ids: `SlotDesk::lock()`, or `SlotDesk::hold()` for a new one
4. the seat of the duty doctor: `DutySeats::lock()`, or `takeFree()` for whoever is free
5. the booking: `lockForUpdate()`, then `transitionTo()`
6. the place in the line (`queue_entries`), or the referral
7. the consult: `MoveConsult`
8. new rows
9. money (WP-13)

The rows of 1 to 3 are WRITTEN without a change, not only locked: at REPEATABLE READ a row that was only locked lets the later transaction go on with what it read before. Everything stands in `DB::transaction(..., 3)`, what was read before the locks is read again under them, and nothing leaves the house before the commit.

| Action                                  | Takes                                              |
| --------------------------------------- | -------------------------------------------------- |
| `BookConsult`                           | 1, 2, 3, 8                                         |
| `ConfirmBooking`                        | 1, 3, 5, 7                                         |
| `ReleaseUnpaidBookingsJob`              | 3, 5                                               |
| `CancelBooking`                         | 2, 3, 5, 7                                         |
| `MoveBooking`                           | 1, 2, 3 twice, 5                                   |
| `GiveBookingConsent` (through Accounts) | 1, the text, 7                                     |
| `JoinQueue`                             | 1, 2, 8; free: 5 to 7                              |
| `RunQueue`, one offer                   | 4, 6                                               |
| `AcceptOffer`                           | 4, 5, 6, 7                                         |
| `PatientLine` (every end, back in line) | what the caller locks first, 4, 5, 6, 7            |
| `DeclineOffer`                          | 6                                                  |
| `OfferByHand`                           | 4, 6                                               |
| `TakePatientBack`, `FinishPatient`      | as `PatientLine`                                   |
| `ActForDoctor`                          | 1, 2, the calendar of the doctor, 3 twice, 5, 7, 8 |
| `AnswerPass` (through `PassDesk`)       | 1, 2, 3, 5, 7, the held time of the new doctor     |
| `AgreeToNewTime`                        | 1, 2, 5                                            |
| `AnswerReferral`                        | 1, 6, the text                                     |
| `BookReferral`                          | 1, 6, then as `BookConsult`                        |
| `ExpireReferrals`, `ProposeReferral`    | 1, 6                                               |

Everybody who writes a referral holds the person first, so its place after them can wait for nobody.

The seat stands before the booking, and only the place in the line says which seat it is. So `PatientLine` reads the place without a lock, takes the rows in order, reads again, and begins anew when the doctor changed in between.

## The one place for each thing

- `Actions/Booking/ConfirmBooking`: the only door to "confirmed". Whoever learns that a booking is paid calls it, once or ten times. Every answer gives the consult or writes what is owed back.
- `Doctors/Support/SlotDesk`: the only writer of a slot on the patient's side. `free()` says "open"; the database makes of it what the slot must be by now.
- `Support/BookingAccess`: who may do what with a booking. Every no is a 404 with the same body as an id that does not exist.
  A consult that the person hid from the viewer does not exist for them, and a reader sees only what was confirmed once. A list starts from `visible()`, one booking from `find()` or `openAs...()`, never from the model.
- `Doctors/Support/ApprovedDoctor`: the doctor behind a login, while approved. `BookingPolicy::readAsDoctor()` and the list of the console ask it at every read, before the states of `BookingAccess::doctorMayRead()`.
- `Support/BookingAccess::formSide()`: who may read and fill in the form, hear and make the recording. The side, but a caregiver only when the text of their own link named them (`Accounts/Support/CaregiverAgreement`, purpose `consult_form`). An older link hears `form_not_agreed` with the way out: end the link and invite again. Pages show `BookingParts::formClosed()` in place of the two parts.
- `Http/Support/ChosenPerson`: whom an address without a person means (the two menu entries, the button of the website).
- `Support/DangerGate`: does a clear danger check count now. A sign ticked later for the person, by any login, ends it, and also closes the way that is open while no list is published. A page asks `isDue()`.
- `Support/RefundRule` with `Support/RuleSnapshot`: what a cancel gives back, from the rules the booking was sold with, never from today's settings.
- `Actions/DoctorOut/ActForDoctor`: the only door for a doctor who cannot come (WP-19b): cancel, another doctor at the same moment, another own time. One tap has one key; the second tap gets the answer of the first. `BookingPolicy::actForDoctor()` says who may: the doctor of the booking, a supervisor whose shift runs, the office.
- `Actions/DoctorOut/AnswerPass`: every answer of the patient to a dearer doctor, and the end of the time to answer. The time of the new doctor stays held until `Support/OpenOffer::end()`, the only place that lets it go.
- `Support/PassDesk`: what Payments may ask about a pass (`Payments/Contracts/PassDeals`). Payments calls the money, Booking moves the consult.
- `DoctorPortal/Support/Interventions`: the only reader and writer of `booking_interventions`. The words of the reason leave it through `reasonOf()` only, for a login with the right of the office.
- `Support/ConsentHolds`: is the yes to the consult a yes to the doctor who has it now. Whoever opens the form, the papers or the call asks it (WP-16a too).
- `Support/DoctorsMove`: the causes `doctor_moved` and `doctor_passed` of `booking_moves`. They never count as a move of the patient. A patient who misses a time the doctor chose and never said that it fits gets everything back (`CheckNoShows`, setting `noshow.free_after_doctor_move`).
- `Doctors/Support/CannotCome`: "the doctor cannot come" is decided by its cause, never by the mark of the reconcile.
- `Support/YesBeforePaying`: who may say yes to the consult has said it before a payment starts. Every checkout asks it; `ConfirmBooking` never does.
- `Contracts/PaymentDoor`: is anything for sale at all. Payments binds `GatewayDoor`; the practice bank behind it is open only on a developer's computer with sample mode on.
- `Support/BookingNotices`: who is told what; sent after the commit, to those who stand on the person's side at that moment. `whoIsTexted()` alone says which login gets the one SMS.
- `Support/BookingsToRemind`: the bookings that begin between two moments, and many of them at once with their people, for the reminders. It locks them `FOR SHARE` (step 5): a cancel or a move waits until they were told, or is seen.
- `Support/DutyPost`: the shift behind a login that runs now, as a duty doctor or as its supervisor, and which duty doctor is free. A supervisor of no running shift gets a 404, also with the right to assign.
- `Support/WholeLine`: the only query of the whole line, twenty rows after a cursor. Each half reads its own index.
- `Support/LineReads`: the access log of the two pages of the line. They ask again every ten seconds, so one reader of one patient is one line in 15 minutes. The log itself decides that, never the browser.
- `Calls/Actions/EndPracticeConsult`: the end of a consult on a machine of ours ("practice: end"). It is there only while calls are switched off; otherwise the end of the real call does it, through `CallBooking::finish()`.
- `Http/Support/BookingParts`: the parts of a page that more than one page shows.
- `Accounts/Support/WhoToCall`: whose number the office calls about a person.

## The line of "a doctor now"

- `Actions/Queue/RunQueue`: one look at the line, every 5 seconds and after each change (`TickInstantQueueJob`). The only one that offers by itself; two at once are harmless. `QueuePulse` keeps the time of the last look, and the health page is red after a minute without one while a shift runs.
- `Support/PatientLine`: the one door that ends a patient of the line, puts them back into it, and frees the seat. Nobody else calls `DutyAvailabilityPort::markFree()`. `LineEnd` holds each way it can end, with its refund and its notice.
- `Support/InstantDesk`: can it be bought now, for this person and this priority. `JoinQueue` asks it again under the lock of the person.
- `Support/NotTheirDoctor`: a doctor of the patient's own side is never offered the patient, also not by the supervisor. A pass to another doctor asks it twice: when it is offered (`ActForDoctor`) and at each yes (`PassDesk::isOpen()`).
- `Support/RunningInstant`: the one instant consult of a person, paid or not yet. A unique index holds it to one.
- `Support/OwnOffer`: whose offer is it. Another doctor's is a 404.
- Before the yes a doctor learns no name, no age and no sign of the patient. The live events carry ids only and say "ask again".
- `queue:close` ends the wait of everybody and owes the whole fee. End the shift first.

## Referrals

- `Support/ReferralStates`: where a referral stands. Its status alone says too little: the last day counts at once, and a booking that ended without a consult counts as none.
- `Support/ReferralAccess`: only the person and a manager of the family. A caregiver gets the 404 of an unknown id.
- `Support/ReferralTargets`: to whom it leads, and never back to the doctor who asked.
- `Actions/Referrals/ProposeReferral`: the only way a referral begins. It asks `Calls\Contracts\ServesConsult`; the form in the workspace (`Http/Controllers/Console/ConsultReferralController`) and the app call it.
- `Support/ReferralOffer`: may this doctor ask now, and for which kinds. For the page only; the Action asks everything again.
- `Actions/Referrals/BookReferral`: `BookConsult` with the right to the kind `referral`. No route takes a kind.
- The reason is a health word: encrypted, never in the audit, a notice, a title or an address.

## A health worker beside a patient

Plan-WP-24 decisions 20 to 23. The page is `/hw`, on the surface of our people.

- `Actions/Assist/LookUpPatient`: one whole number, "somebody" or "nobody". A locked, closed or switched-off account, the worker and everybody near them answer as a number nobody has.
- `Accounts/Support/HelpedPeople`: whom a number speaks for: its holder and the children that login looks after. An adult with an account of their own needs their own phone.
- `Http/Support/HelpSteps`: number and step stand in the login's own session on the server, never in an address, a page or a log.
- `Actions/Assist/AskAssistCode`: the code belongs to the worker who asked. In other hands it is a wrong code.
- `Actions/Assist/OpenAssistSession` and `EndAssistSession`: one open session of a patient, a newer one ends the older. An end is final. `PersonAccess` reads the session at every request, so nothing waits for the job.
- `Actions/Assist/RegisterAndHelp` (decision 27): the worker types who the patient is, the patient ticks the two texts and reads a code out. A number without an account becomes the login of the patient; on a number that has one, the person joins the family of its holder. Until the code is right the page is the same for both.
- The worker sets no PIN. `RegisterHelpedPatient` marks the new login with "a new PIN is due": the first sign-in on the patient's own phone sends a code there and asks for a PIN. What was typed wrongly the patient changes in their own profile.
- `Support/EndedHelp`: an ended session keeps a day, a reason and first letters. The access is gone, so the name is too.
- Known limit: the own family of a worker is found by the families in the app and by the phone number of the worker. A relative who has no account, or whose family is not in the app, is not recognised. The rule for the people: a worker does not register or help relatives, they ask another worker.
- `/app/people/{person}/assist/{session}`: where the patient sees who helps and ends it. The notice `assist.started` leads there.

## Rules for a page or an answer

- The props of every page and the fields of every answer stand in `resources/js/types/booking-pages.d.ts` and, for the line, `queue-pages.d.ts`, each with why, who and basis. `Tests\Support\BookingPagesContract` compares a page with it.
- The form, the recording and the ticked signs go to the patient's side and the doctor of the booking only. Never to the office, never to somebody the booking was shared with.
- No search word and no field of medicine in an address that holds the id of a person: headers `X-Dorodi-Search` and `X-Dorodi-Filter`.
- Money is whole taka, a share is basis points, a moment is UTC, a day is a Dhaka day. Time comes from `Clock`.

- A service that remembers what it read (`BookingAccess`, `PersonAccess`) comes as an argument of the controller method, not of its constructor: Laravel keeps the controller on its route, so the next request in the same process would ask the old memory.
- Inside a session (decisions 24 to 27, `routes/hw.php`): `Support/HelpSessions::open()` proves the session at every request and gives an `OpenHelp`: the worker, the session, and the LOGIN OF THE PATIENT, to which everything belongs. `Core/Auth/HelpedLogin` remembers for that request who stands in for that login, so `StillSignedIn` asks for the device of the worker and holds the session to the end of each write. The Actions of the patient stay as they are.
- `Http/Support/BookPages` makes the pages from "is my area served" to a free time for both; `HelpPages::twin()` gives them the addresses of the session and leaves out every address that has no twin.
- `Actions/Assist/AskForYes`: the yes to a consult is a code. Its row says which booking, language and version it is a yes to; `GiveConsultConsent::byCode` writes `patient_otp` with that code as the proof. There is no tick for the worker. Without it the doctor asks at the start of the call.
- The form is written once by the worker and never read back. A worker sees and joins only bookings that were made with help.

## Sample data

`booking_status_history` and `booking_moves` are append-only. `sample:reset` alone may delete them, only for a sample PERSON, and before their booking.
