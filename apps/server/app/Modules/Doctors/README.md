# Doctors module (M03)

Doctors from the application to the calendar: application, documents, approval, profile, specialities and fees, weekly schedule and slots, duty roster (WP-11; tables of WP-03, extended by migrations 011000 to 011050). The offer thread and the prices are tables of the Payments module; Doctors reaches them through `Payments/Contracts` and `Payments/Actions`, never through its models.

## Where a group puts its work

| Part                               | Route file                             | Words (`lang/json`) | Pages                                                                                                                                             |
| ---------------------------------- | -------------------------------------- | ------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------- |
| A, application and own credentials | `web-apply`                            | `doctors`           | `console/sign-up`, `console/application`, `console/credentials`, `console/consent`, `console/profile`                                             |
| B, review                          | `web-review`                           | `doctors_admin`     | `admin/doctor-applications`, `admin/doctor-document-types`, `admin/doctors/tabs/{profile,credentials,history}`, `admin/doctors/cards/status-card` |
| C, specialities and fees           | `web-catalogue`, `api-public`, `media` | `fees`              | `admin/specialities`, `console/fee-offers`, `admin/doctors/tabs/fees`                                                                             |
| D, schedule and slots              | `web-schedule`                         | `schedule`          | `console/schedule`, `admin/doctors/tabs/schedule`                                                                                                 |
| E1, roster and duty status         | `web-roster`                           | `roster`            | `admin/roster`, `console/shifts`, `admin/doctors/tabs/duty`                                                                                       |
| E2, swaps                          | `web-roster-swaps`                     | `roster_swaps`      | `console/shifts/swap-request`, `swap-answer`, `admin/roster/swap-requests`                                                                        |

Shared, and edited by the lead alone: `routes/api-doctor.php` (rows of D and E1), `DoctorsServiceProvider` (binds, tags, policies, route files), `lang/json/doctors_common`, `admin/doctors/{index,show,marks}.tsx`, `admin/doctors/tabs/registry.tsx`, `resources/js/types/doctors-pages.d.ts` (the props of every page; `Tests\Support\DoctorsPagesContract` compares a page with it).

## Shared pieces

- `Support/NotSelfRule`: `assertNotSelf($user, $doctorId)` in every Action that decides over a doctor. Nobody decides over their own record: 403 `own_record`.
- `Support/RecoveryPairRule`: the number of a doctor and the reset of the PIN, both inside the window, need two different admins. Only `ChangeDoctorPhone` and `ResetDoctorSecondStep` write the marks, between its `open()` and `close()`. `UnlockDoctorLogin` asks it too (`openLocked()`): whoever changed the number never lifts the lock that followed, and does no step on that login while it stands.
- `Support/RequiredDocuments`: which document types a doctor must have and still owes: before sending in, before approval, and as the task list.
- `Support/OwnDocumentWindow` and `Http/Support/CredentialFileAnswer`: who may open a document, for how long, with which reason, and the audit line. The only way to a credential file.
- `Http/Middleware/OneUploadAtATime`: one upload at a time for a person, last on every upload address of this module, with the field that shows the words. A second one gets 409 `upload_running`.
- `Support/DutyMove`: the only way a duty status changes: the seat, its history, the audit row and `DutyStatusChanged`.
- `Support/WorkingSeats`: which seats have a doctor who cannot work, and which roles a shift lacks then. For staff only, never for a supervisor. `Support/EmptySeats` tells operations, once for one event.
- `Support/ListedDoctors`: whom a guest may see. Every public read asks it.
- `Support/SwapRequests`: closes the open swap requests of a member or a shift. Call it before a seat is taken away or a shift is cancelled. While one is open on a shift, planners do not put themselves on it (`isOpenOn`).
- `Support/PractisingDoctors`, `Support/BmdcNumber`, `Support/DoctorDisplayName`: the doctors who work now, the number as it is compared, the name as others see it.
- `Support/DoctorProblem`: an error of a rule; its words are `<namespace>.problem.<code>`.
- `Contracts/BookableCheck` and `Contracts/SlotOffer`: what booking asks this module.

## Rules that are easy to break

- A status changes only through `transitionTo()`; the history row is written with it.
- A seat with `checked_out_at` is over: it holds the doctor no longer, and every question about the seats of a running or coming shift leaves it out.
- Another module never imports a model of this one.
- An accepted document proves what the application said when it was accepted. An Action that lets the applicant change something a document proves calls `Support/PapersToCheckAgain`: the document goes back to `pending` in the same transaction. A document that was accepted once is never taken out.
- A document, a NID number and a phone number are never written to a log or an audit row in clear, and never stand in a URL.
