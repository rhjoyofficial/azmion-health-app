# W11-A, how to check it (plan-WP-11 group A: apply, documents, own profile)

Tree `H:/WORK/AZMION/healthcare-app-wp11-1kb`, branch `wp/11-a-apply`, databases `dorodi_test_wp11_a` and `dorodi_test_wp11_a2`.

## Server
- `php artisan test --compact tests/Feature/Doctors/Apply tests/Feature/Doctors/Privacy/ApplyPagesPrivacyTest.php tests/Feature/Doctors/DoctorPoliciesTest.php`
- Races: `tests/Feature/Schema/Concurrency/Wp11ARaceTest.php`; with `WP11A_LOCK=without` the race of a removal against the sending is red on purpose.
- Neighbours: `tests/Architecture`, `RouteCoverageTest`, `LangPlaceholdersTest`, `tests/Feature/Doctors/*Test.php`.

## What to try by hand
1. An applicant (doctor login, no role) lands on `/console/application`; every other console and admin page is 403 or 404.
2. Another doctor, staff and a patient ask for a file link of the applicant: 404 or 403, also with a signed link that was copied.
3. A PDF opens to its owner for `doctors.own_document_open_hours`, a picture never says it closes; after the time only reviewers open it.
4. A HEIC, a locked PDF, a PDF with a script, a file whose name says jpg and whose bytes say pdf: each refused in words, nothing stored.
5. Send twice: one history row, one consent row. The same `Idempotency-Key` again gives the first answer again.
6. Profile change with a photo, then one with a text only: the photo still waits. `remove_photo` takes it away and deletes both files. Taking everything back leaves nothing waiting and tells no reviewer.
7. `doctor_consent.give`: only for the own record, after the approval (policy test over every role with an account, another doctor, and a foreign `doctor_id` in the form).

## Changed existing test
`tests/Feature/Doctors/DoctorPoliciesTest.php`: the loop "answers no to everybody" over the abilities of `DoctorApplicationPolicy` is replaced by the real rules (plan decisions 4, 7, 9, 11).

## Red until the lead patch is in
`CredentialFileAnswerTest` (12) and `DoctorPrivacyRulesTest` (1), files of 1K-b: their stand-in routes use the names that the real routes now carry. The patch gives the real route another name inside the test. The staff route of group B would meet the same.

## Pictures
`node_modules/.cache/dorodi-evidence/wp-09/A-*.png`. In the pictures of steps 2 to 5 the step line says step 1: the test only uncovers the step, the page hands the real step over (form.tsx, `current={step}`).
