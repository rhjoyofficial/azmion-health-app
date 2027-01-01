# Verify: WP-24c The health worker who helps a patient at their side

- Reads `plan-WP-24.md`, decisions 20 to 27. Built in steps: the door, the look-up with code and session, the registration; the booking inside a session follows.
- Everything ran on made-up data, on test databases whose names begin with `dorodi_test`. No real text message was sent and nothing is live.

## Known limits and open points

| What | Why it is open | Who closes it |
|---|---|---|
| **The own family of a worker is not always recognised** | The app knows a relative by the families in it and by the phone number of the worker. A relative without an account, or whose family is not in the app, looks like anybody else | the instruction for health workers: nobody registers or helps a relative, they ask another worker |
| A worker with a second phone | The code goes to the number that is typed. Whoever holds both phones can register somebody who is not there | the instruction, and the audit log, which names the worker of every registration |
| The new Bangla, also of the text messages | Not read by a native reader | a person |
| Safari and Firefox | Only Chromium was used | a person |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| A look-up says "found" with first letters or "not found", whatever the reason, and is written down | `LookUpTest` |
| A code opens only for the worker who asked, for this number and this purpose | `CodeOfTheAskerTest`, `SessionTest`, `RegisterTest` |
| One open session of a patient, one session of a code, also when two workers or two clicks meet | `Wp24cSessionRaceTest`, `Wp24cSchemaTest` |
| The session ends by the worker, the patient, the consult, the hour or a newer one, and the right to see ends with it | `EndingTest`, `PersonAccess` tests |
| Whoever helps a patient stands on their side in the lists of the office | `PatientIdsTest` |
| The new login holds the number of the patient; the worker gets neither login nor device nor PIN of it | `RegisterTest` |
| The first sign-in is the patient's: a code to their phone, then a PIN of their own; afterwards they change name, birth date and sex | `RegisterTest` "lets the patient in for the first time" |
| Both consents are ticked by the patient and proved by the code; nothing is ticked before | `RegisterTest`, `index.test.tsx` of the page |
| A code is a yes to what its text said. When the number got or lost an account since, it opens nothing and a new one is needed | `RegisterTest`, `Wp24cSchemaTest` |
| Until the code is right, a number with an account, without one and with a locked one get the same page | `RegisterTest` "answers a number with an account as one without" |
| Two workers or two clicks make one login | `Wp24cRegisterRaceTest`, at both levels |
| The pages fit a phone of 360, also with large text, in both languages, light and dark | `hw.browser.test.tsx` |

## Found while testing, and repaired

- The test "opens nothing for a second worker" proved nothing: its worker was signed out. It is signed in now.
- At REPEATABLE READ a second click heard that the number was taken instead of getting the session of the first.
- A code that said "wants to register you" was good for adding a person to a family when the number got an account meanwhile (found by review).
