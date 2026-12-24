# Verify W11-3b: WP-11 group 3b on wp/11b-doctors-accounts

## Named on purpose (gaps and consequences)
1. A legal hold cannot be put on an application itself: a hold stands on a person or a consult. Only a hold on a person with the same number stops the erasure (lead answer 2). Plan gap.
2. Erasing an application deletes the live codes of its number, so a patient with the same number asks for a new sign-in code. Nothing else of the patient login goes (one test).
3. Due on the Dhaka day the page shows: erased at 03:45 or 03:50 that morning, up to a day before the exact moment.
4. When doctors.reapply_after_days equals retention.doctor_applications.rejected_days, the application is erased on the morning before the applicant may send it again.
5. A rejected doctor without a history row of the rejection (cannot happen through the Actions) has no day: it is not erased, the job reports it every night and operations are told once.
6. The words a reviewer wrote in append-only rows stay (decision 58); the person data map names them.
7. A hold also delays the removal of the working data of a doctor who leaves. The doctor leaves all the same; the 03:50 job tries again every night and operations hear once.
8. Removing class (a) of a doctor who left, after the years of retention.doctors.years_after_leave, is WP-25's step.
9. WP-13 adds "an open withdrawal of money" to what stops the removal of the payout account.
10. `mark_left` is offered now: LeftDoctorData::handle is its last step, in the same transaction (a failure undoes the whole step). While a hold on the same number keeps the data the doctor has left all the same, and the night job asks again. The page does not say that the data is still here.
11. Nothing links to /console/sign-up yet: the page "For doctors" (WB-10) is WP-10's. A link on the console sign-in page is not in the plan.
12. After a withdrawal the sign-in page says only "You are signed out".
13. After the erasure the number of a rejected applicant is free again: the same person may sign up anew. Known and accepted (lead, 23 Dec).
14. A legal hold set in the same second as the erasure may lose the race. Known and accepted (lead, 23 Dec).
15. StaffLookupsTest "ends with the session" needs SESSION_ENCRYPT=true, which the .env of this worktree does not set (environment, accepted by the lead). Green with it: `sh H:/WORK/AZMION/wp08-scratch/dcw.sh healthcare-app-base10 dorodi_test_wp11_3b_3 sh -c "SESSION_ENCRYPT=true php -d memory_limit=1G artisan test --compact tests/Feature/Accounts/StaffLookupsTest.php"` (seen with four more files: 94 passed, out/W11-3b/accounts-fix.txt).
16. The day a reviewer chooses is the day itself: "erase on 1 March" is gone on the morning of 1 March, and the page shows 1 March. Before (group B) the end of the day was stored, so the page showed the next day. From this follow: tomorrow is the earliest day (the job of today is over), the last day is the one the form names, and the day to come back must be before the day of erasing. Changed cases in ApplicationRetentionTest (decision 11, lead answer 1). Rows stored the old way keep the day the page shows for them.
17. The review page says "This application cannot be erased yet" on the day itself when something stops it, and after the day whenever it is still there (also when the job failed). Before the day it says nothing, so nobody learns of a hold early. It never says why.
18. On the day itself, between midnight and 03:50, the page of an application that is not stopped shows the day and nothing else.
