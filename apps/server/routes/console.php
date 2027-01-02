<?php

declare(strict_types=1);

use App\Core\Audit\SealAuditDay;
use App\Core\DataRights\Retention\RetentionNight;
use App\Core\Files\Jobs\EndRefusedFilesJob;
use App\Core\Files\Jobs\ScanWaitingFilesJob;
use App\Core\Http\Models\IdempotencyKey;
use App\Modules\Accounts\Jobs\CloseOldNumberMovesJob;
use App\Modules\Accounts\Jobs\ConsentVersionCheckJob;
use App\Modules\Accounts\Jobs\ExpireCaregiverLinksJob;
use App\Modules\Accounts\Jobs\ExpireInvitationsJob;
use App\Modules\Accounts\Jobs\LookAgainAtStoppedDeletionsJob;
use App\Modules\Accounts\Jobs\NoteInvitationTextedJob;
use App\Modules\Accounts\Jobs\NoteOwnerWarnedJob;
use App\Modules\Accounts\Jobs\OwnAccountAgeJob;
use App\Modules\Accounts\Jobs\PruneExportsJob;
use App\Modules\Accounts\Jobs\PurgePhoneMoveEvidenceJob;
use App\Modules\Accounts\Jobs\RunDueDeletionsJob;
use App\Modules\Admin\Actions\Recordings\RecordingRequests;
use App\Modules\Admin\Jobs\DailyMetricsJob;
use App\Modules\Admin\Jobs\DrawSampleJob;
use App\Modules\Admin\Jobs\EndReportFilesJob;
use App\Modules\Admin\Jobs\PromoteScheduledCms;
use App\Modules\AI\Jobs\AiWatchman;
use App\Modules\AI\Jobs\DueBriefsJob;
use App\Modules\AI\Jobs\DueDraftsJob;
use App\Modules\AI\Jobs\EndOldAiWordsJob;
use App\Modules\AI\Jobs\EndOldTalksJob;
use App\Modules\Booking\Jobs\EndOldAssistSessionsJob;
use App\Modules\Booking\Jobs\ExpireReferralsJob;
use App\Modules\Booking\Jobs\NoShowCheckJob;
use App\Modules\Booking\Jobs\PassOfferLapseJob;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Jobs\TickInstantQueueJob;
use App\Modules\Calls\DataRights\ForgetWishes;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Jobs\ClearReplaysJob;
use App\Modules\Calls\Jobs\DecideOverdueJob;
use App\Modules\Calls\Jobs\DeleteOldRecordingsJob;
use App\Modules\Calls\Jobs\ForgetInvitedNumbersJob;
use App\Modules\Calls\Jobs\LookAtRoomsJob;
use App\Modules\Calls\Jobs\RingJob;
use App\Modules\DoctorPortal\Jobs\DailyStatsJob;
use App\Modules\DoctorPortal\Jobs\EndUnpaidChatsJob;
use App\Modules\DoctorPortal\Jobs\GiveBackChatsJob;
use App\Modules\DoctorPortal\Jobs\LateEmergencyReviewsJob;
use App\Modules\DoctorPortal\Jobs\TellOfEmergencyAccessJob;
use App\Modules\Doctors\Jobs\ExpireCredentialsJob;
use App\Modules\Doctors\Jobs\GenerateSlotsJob;
use App\Modules\Doctors\Jobs\PruneDoctorDraftsJob;
use App\Modules\Doctors\Jobs\PruneRejectedApplicationsJob;
use App\Modules\Doctors\Jobs\PruneSlotsJob;
use App\Modules\Doctors\Jobs\ShiftTickJob;
use App\Modules\Doctors\Jobs\WarnCredentialsJob;
use App\Modules\Education\Jobs\CleanVideoFilesJob;
use App\Modules\Education\Jobs\CountViewsJob;
use App\Modules\Education\Jobs\EndOldUploadsJob;
use App\Modules\Education\Jobs\RemoveShownFilmsJob;
use App\Modules\Education\Jobs\StartFilmRunsJob;
use App\Modules\Foundation\Jobs\FraudScanJob;
use App\Modules\Foundation\Jobs\PruneAuthRecords;
use App\Modules\Foundation\Jobs\ShipDeletionLogJob;
use App\Modules\Foundation\Jobs\StaffWithoutNumberJob;
use App\Modules\Foundation\Jobs\TwoStepRoleGuardJob;
use App\Modules\Foundation\Jobs\WatchBackupsJob;
use App\Modules\Foundation\Jobs\WatchTheWatchJob;
use App\Modules\Payments\Jobs\AskOpenPaymentsJob;
use App\Modules\Payments\Jobs\CountLatePapersJob;
use App\Modules\Payments\Jobs\DueRefundsJob;
use App\Modules\Payments\Jobs\IssueMissingPapersJob;
use App\Modules\Payments\Jobs\NightlyCompareJob;
use App\Modules\Payments\Jobs\NightlySumsJob;
use App\Modules\Payments\Jobs\PayoutDueJob;
use App\Modules\Payments\Jobs\PayShiftJob;
use App\Modules\Payments\Jobs\RefuseOldHeldPaymentsJob;
use App\Modules\Payments\Jobs\ReleaseEarningsJob;
use App\Modules\Payments\Jobs\RenderPaperJob;
use App\Modules\Payments\Jobs\SettleBookingDebtsJob;
use App\Modules\Payments\Jobs\SettleSaleDebtsJob;
use App\Modules\Payments\Jobs\SweepMoneyJob;
use App\Modules\Payments\Jobs\TellLateHeldMoneyJob;
use App\Modules\Payments\Jobs\WipePayoutAccountsJob;
use App\Modules\Payments\Support\NightRuns;
use App\Modules\Perks\Jobs\CountPerksJob;
use App\Modules\Perks\Jobs\EndLotsJob;
use App\Modules\Perks\Jobs\FillCreditsJob;
use App\Modules\Perks\Jobs\PayInvitesJob;
use App\Modules\Perks\Jobs\RecountLoyaltyJob;
use App\Modules\Prescriptions\Jobs\ChaseUnsignedJob;
use App\Modules\Prescriptions\Jobs\DropOldChangesJob;
use App\Modules\Prescriptions\Jobs\FillPatientRowsJob;
use App\Modules\Prescriptions\Jobs\MakePapersJob;
use App\Modules\Prescriptions\Jobs\PlanMedicineTimesJob;
use App\Modules\Prescriptions\Jobs\TellVisitDueJob;
use App\Modules\Services\Jobs\EndUnpaidOrdersJob;
use App\Modules\Services\Jobs\SilentPartnersJob;
use App\Modules\Services\Jobs\StopOrdersOfEndedPapersJob;
use App\Modules\Support\Jobs\AlarmClockJob;
use App\Modules\Support\Jobs\AskForReviewsJob;
use App\Modules\Support\Jobs\CloseQuietThreadsJob;
use App\Modules\Support\Jobs\ComplaintClockJob;
use App\Modules\Support\Jobs\CountReviewsJob;
use App\Modules\Support\Jobs\EndContactMessagesJob;
use App\Modules\Support\Jobs\LateReviewsJob;
use App\Modules\Vault\Jobs\ExpireUploadSessionsJob;
use App\Modules\Vault\Jobs\PurgeDeletedVaultFilesJob;
use App\Modules\Vault\Jobs\SweepVaultFilesJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// A lock without a time lasts a day, also when the scheduler was killed while it held it. So what runs every one to ten minutes names one
// that is a minute longer than the job may last (tests/Architecture/ScheduleLocksTest.php).
// Everything else names one that ends before its next turn: 50 minutes for every hour, 720 for every day. A day is too long for a daily line
// too: the lock is taken some seconds after the minute, so it would still be there when the next day begins. A line that only hands a job to
// the queue holds its lock for that moment; what must not run twice at once has to say so itself.

// Audit (spec/01 section 7, NFR-09): seal yesterday's Dhaka day at 00:10 Dhaka, then re-check every seal.
// The job works out "yesterday" when it runs, not when this file is loaded.
Schedule::job(new SealAuditDay)->dailyAt('00:10')->timezone('Asia/Dhaka');
Schedule::command('audit:verify-seals')->dailyAt('00:40')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// A database that came back from a copy still holds who was deleted since: the app shuts itself until restore:replay has run (decision 14).
Schedule::command('restore:door')->everyMinute()->withoutOverlapping(5);

// What was deleted goes out of the database, so that a restore can take it away again (plan-WP-25 decision 13).
Schedule::job(new ShipDeletionLogJob)->hourlyAt(5)->withoutOverlapping(30);

// New files go to the second place every hour (decision 3): the database comes back to the last minutes, and its files with it. The
// copies of the database and the restores start from outside the app (infra/local/backup/nightly.sh), where the key is.
Schedule::job(new WatchBackupsJob)->everyTenMinutes()->withoutOverlapping(10);
// Foundation (plan-WP-26 part 26g): the sign of this clock for the watch over the services, and a look at the watch itself. The watch is no
// line here: it is a process of its own (infra/server/app/start.sh watch), because nothing in this file runs while Valkey is away.
Schedule::call(static fn (): bool => touch(config()->string('health.watch.clock')))->name('services:clock')->everyMinute()->withoutOverlapping(2)->evenInMaintenanceMode();
Schedule::job(new WatchTheWatchJob)->everyMinute()->withoutOverlapping(2);
// A copy that takes longer than its lock is not joined by a second one: BackupBook refuses it.
Schedule::command('backup:files')->hourlyAt(20)->withoutOverlapping(50)->runInBackground();

// Partitions (plan-WP-02): keep this month and the next ones (core.partitions.months_ahead) ready for every partitioned table.
// On a server only the owner account can make them, with a release; there this run makes nothing and the health page tells (`table_parts`).
Schedule::command('core:partitions')->monthlyOn(1, '01:00')->timezone('Asia/Dhaka')->withoutOverlapping();

// Idempotency (spec/05 1.6): forget keys past api.idempotency_hours.
Schedule::command('model:prune', ['--model' => [IdempotencyKey::class]])->hourly()->withoutOverlapping(50);

// Sign-in (plan-WP-07): prune spent codes, tickets and old auth events; re-apply the two-step role list (R11).
Schedule::job(new PruneAuthRecords)->dailyAt('03:30')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new TwoStepRoleGuardJob)->dailyAt('03:15')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new StaffWithoutNumberJob)->dailyAt('08:10')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// CMS (plan-WP-09 decision 41): fold due schedules into the published pointer; the reader already serves them.
Schedule::job(new PromoteScheduledCms)->everyMinute()->withoutOverlapping(2);

// Messages (plan-WP-15 decision 2): what waits, what was lost, what has no answer.
Schedule::command('messages:run')->everyMinute()->withoutOverlapping(5);
// The reminders (plan-WP-15 decisions 12 and 15): what is due this minute goes to the queue.
Schedule::command('reminders:run')->everyMinute()->withoutOverlapping(5);

// Accounts (plan-WP-08 decision 15): tidy up passed invitations and caregiver links, and repair the FAD and CG roles.
Schedule::job(new ExpireInvitationsJob)->hourly()->withoutOverlapping(50);
Schedule::job(new ExpireCaregiverLinksJob)->hourly()->withoutOverlapping(50);

// WP-08 group C (consent), plan-WP-08 decision 25: ask again whoever a lost publish job missed.
Schedule::job(new ConsentVersionCheckJob)->dailyAt('03:45')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// WP-08 group D1 (rights), plan-WP-08 decision 30: exports past their hour expire; their files go after retention.exports.days.
Schedule::job(new PruneExportsJob)->hourly()->withoutOverlapping(50);
// Accounts, group D2 (plan-WP-08 decision 37): close the lost-number requests nobody decided for 14 days.
Schedule::job(new CloseOldNumberMovesJob)->hourly()->withoutOverlapping(50);
// Messages (plan-WP-15 decision 1): a warning that left later, or whose worker died before the next step.
Schedule::job(new NoteOwnerWarnedJob)->everyFiveMinutes()->withoutOverlapping(2);
Schedule::job(new NoteInvitationTextedJob)->everyFiveMinutes()->withoutOverlapping(2);

// Accounts, group D2 (plan-WP-08 decision 37): delete the ID photos of lost-number requests past accounts.phone_move_evidence_days.
Schedule::job(new PurgePhoneMoveEvidenceJob)->dailyAt('03:45')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// Accounts, group F (plan-WP-08 decisions 51 and 38). A cron line, not `between`: the run of 17:00 starts a second after it.
// The stopped ones are looked at once a day, on a line of its own, so that a late queue skips no day.
Schedule::job(new LookAgainAtStoppedDeletionsJob)->dailyAt('10:00')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new RunDueDeletionsJob)->cron('0 10-17 * * *')->timezone('Asia/Dhaka')->withoutOverlapping(50);
Schedule::job(new OwnAccountAgeJob)->dailyAt('06:00')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// Bookable times (plan-WP-11 decision 37): the new last day for every doctor, then the old free ones go.
Schedule::job(new GenerateSlotsJob)->dailyAt('01:00')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new PruneSlotsJob)->dailyAt('02:30')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// Applications nobody finished, and rejected ones (plan-WP-11 decision 11): erased on the day their page names.
Schedule::job(new PruneDoctorDraftsJob)->dailyAt('03:45')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new PruneRejectedApplicationsJob)->dailyAt('03:50')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// Doctors' documents (plan-WP-11 decision 17): one ends with its last day in Dhaka. Every hour, so a run that failed at midnight is
// made good before the morning; the reminders go out at eight.
Schedule::job(new ExpireCredentialsJob)->hourlyAt(5)->timezone('Asia/Dhaka')->withoutOverlapping(50);
Schedule::job(new WarnCredentialsJob)->dailyAt('08:00')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// Bookings (plan-WP-12 decision 23): a time that was held and not paid goes back on sale.
Schedule::job(new ReleaseUnpaidBookingsJob)->everyMinute()->withoutOverlapping(2);
// Decision 38, "a doctor now": the line is looked at every five seconds. The job is unique, so a slow look is not joined by a second.
Schedule::job(new TickInstantQueueJob)->everyFiveSeconds();
// Decision 31: a doctor who cannot come, or who can after all, and the bookings nobody answered for.
Schedule::job(new TellPatientsDoctorIsOutJob)->everyFiveMinutes()->withoutOverlapping(3);
// Plan-WP-19 decision 17: the offer of a dearer doctor that nobody answered in time.
Schedule::job(new PassOfferLapseJob)->everyMinute()->withoutOverlapping(2);
// Decision 41: who did not come. While nobody can say who was in a call, nobody is judged.
Schedule::job(new NoShowCheckJob)->everyMinute()->withoutOverlapping(2);
// Decision 43: a referral nobody answered or booked in its days.
Schedule::job(new ExpireReferralsJob)->hourlyAt(35)->withoutOverlapping(50);
// plan-WP-24 decision 22: the sessions of health workers whose hour has come.
Schedule::job(new EndOldAssistSessionsJob)->everyFiveMinutes()->withoutOverlapping(10);

// Payments (plan-WP-13 decisions 14 and 21): baskets past their end let go, and what a booking owes back becomes a refund.
Schedule::job(new SweepMoneyJob)->everyFiveMinutes()->withoutOverlapping(2);
Schedule::job(new SettleBookingDebtsJob)->everyFiveMinutes()->withoutOverlapping(2);
Schedule::job(new SettleSaleDebtsJob)->everyFiveMinutes()->withoutOverlapping(2);
// plan-WP-22: orders at partners whose time to pay is over.
Schedule::job(new EndUnpaidOrdersJob)->everyMinute()->withoutOverlapping(2);
// plan-WP-21 point 17: talks for a doctor on duty that nobody paid.
Schedule::job(new EndUnpaidChatsJob)->everyMinute()->withoutOverlapping(2);
// Decision 14: a partner that does not answer is reminded, and then its order ends with the money back.
Schedule::job(new SilentPartnersJob)->everyFiveMinutes()->withoutOverlapping(2);
// plan-WP-22 decision 6: an order at a pharmacy whose prescription was replaced or cancelled.
Schedule::job(new StopOrdersOfEndedPapersJob)->everyTenMinutes()->withoutOverlapping(2);
// Decisions 15 and 24: refunds that leave or are asked about, and held payments nobody decided about in time.
Schedule::job(new DueRefundsJob)->everyFiveMinutes()->withoutOverlapping(2);
Schedule::job(new RefuseOldHeldPaymentsJob)->everyFiveMinutes()->withoutOverlapping(2);
// Decision 15: held money of another sum has no such clock, so finance is told again.
Schedule::job(new TellLateHeldMoneyJob)->hourlyAt(50)->withoutOverlapping(50);
// Decision 12: the bank is asked about every payment that has no answer yet, by the plan of the setting.
Schedule::job(new AskOpenPaymentsJob)->everyMinute()->withoutOverlapping(2);
// Decision 42: every night our payments are held against what the bank says.
Schedule::job(new NightlyCompareJob)->dailyAt(NightRuns::START)->timezone('Asia/Dhaka');
Schedule::job(new NightlySumsJob)->dailyAt(NightRuns::START)->timezone('Asia/Dhaka');
// Decisions 37 and 51: the shares whose days are over are ready to withdraw, and the hours of a shift whose own job was lost.
Schedule::job(new PayShiftJob)->dailyAt('02:15')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new ReleaseEarningsJob)->dailyAt('05:15')->timezone('Asia/Dhaka')->withoutOverlapping(720);
// plan-WP-24 decision 13: on a day of the payout plan finance hears that a batch is due.
Schedule::job(new PayoutDueJob)->dailyAt('09:00')->timezone('Asia/Dhaka')->withoutOverlapping(10);
// Decisions 34 and 36: papers that were never written, and papers whose file was never made.
Schedule::job(new IssueMissingPapersJob)->everyFiveMinutes()->withoutOverlapping(2);
Schedule::job(new RenderPaperJob)->everyFiveMinutes()->withoutOverlapping(2);
// Decision 48: the account that wallet money went to, when its days are over.
// Tokens (plan-WP-14): consults count, tokens end, steps are counted again, and inviters are paid in the first days of a month.
Schedule::job(new FillCreditsJob)->dailyAt('00:35')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new CountPerksJob)->hourlyAt(55)->withoutOverlapping(50);
Schedule::job(new EndLotsJob)->dailyAt('01:05')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new RecountLoyaltyJob)->dailyAt('01:45')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new PayInvitesJob)->cron('0 3 1-7 * *')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new WipePayoutAccountsJob)->dailyAt('04:35')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new CountLatePapersJob)->dailyAt('08:15')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// The video call (plan-WP-16): who is in each open room, the ring that goes on, and the ends nobody decided in time.
Schedule::job(new LookAtRoomsJob)->everyFifteenSeconds()->withoutOverlapping(2);
// plan-WP-16 decision 27: what lies in clear and what has not found its end.
Schedule::job(new BringBackupInJob)->everyMinute()->withoutOverlapping(10);
// Copies for watching that nobody plays any more, and viewings without an end (plan-WP-16 decisions 31 and 35).
Schedule::job(new ClearReplaysJob)->everyMinute()->withoutOverlapping(6);
// Old recordings and pictures go, unless somebody still needs them (plan-WP-16 decision 29); after the nightly backup.
Schedule::job(new DeleteOldRecordingsJob)->dailyAt('04:10')->timezone('Asia/Dhaka')->withoutOverlapping(720);
// One recorded call in so many is given to a medical lead (decision 38); requests whose days are over are closed (decision 36).
Schedule::job(new DrawSampleJob)->dailyAt('01:30')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::call(static fn (): int => app(RecordingRequests::class)->closeOld())->hourly()->name('recording-requests:close')->withoutOverlapping(50);
Schedule::call(static fn (): int => app(ForgetWishes::class)->afterHolds())->hourly()->name('recording-requests:after-holds')->withoutOverlapping(50);
Schedule::job(new RingJob)->everyMinute()->withoutOverlapping(5);
Schedule::job(new DecideOverdueJob)->everyMinute()->withoutOverlapping(5);
// Numbers of invited guests, some days after the consult was closed (plan-WP-16, beside the call 18).
Schedule::job(new ForgetInvitedNumbersJob)->dailyAt('03:55')->timezone('Asia/Dhaka')->withoutOverlapping(120);
// Talks with the helper: quiet ones are closed, old ones go (plan-WP-21 decision 24).
Schedule::job(new EndOldTalksJob)->dailyAt('04:05')->timezone('Asia/Dhaka')->withoutOverlapping(120);
// The duty roster (plan-WP-11 decision 44): starts and closes published shifts. Who is on duty is read by the clock, never from this.
Schedule::job(new ShiftTickJob)->everyMinute()->withoutOverlapping(2);

// The critical value alerts no doctor has answered (plan-WP-18 decision 35). In the scheduler itself, so no queue stands between an alert and
// its escalation; the lock ends after two minutes, because a run that crashed must not silence the next ones for a day. In maintenance mode too:
// nobody can open the desk or the app then, and a dangerous value waits for no release.
Schedule::command('vault:escalate-alerts')->everyMinute()->withoutOverlapping(2)->evenInMaintenanceMode();

// The vault (plan-WP-18 decisions 9 and 19): uploads whose day is over, the files of deleted papers, and files no row names. The
// sweep looks at the files of the last week; at night after Friday it looks at all of them.
Schedule::job(new ExpireUploadSessionsJob)->hourlyAt(10)->withoutOverlapping(50);
Schedule::job(new PurgeDeletedVaultFilesJob)->hourlyAt(20)->withoutOverlapping(50);
Schedule::job(new SweepVaultFilesJob)->hourlyAt(40)->withoutOverlapping(50);
Schedule::job(new SweepVaultFilesJob(null, true))->weeklyOn(6, '02:00')->timezone('Asia/Dhaka')->withoutOverlapping();

// Health videos (plan-WP-23 decision 31): films that show a person who may not be shown, when the first try or a legal hold left some.
Schedule::job(new RemoveShownFilmsJob)->hourlyAt(20)->withoutOverlapping(50);
// Decision 7: the next film that waits goes to the cutter, and a run nobody hears of any more ends.
Schedule::job(new StartFilmRunsJob)->everyMinute()->withoutOverlapping(11);
// Decisions 2 and 4: uploads whose time is over end, and their pieces go.
Schedule::job(new EndOldUploadsJob)->hourlyAt(35)->withoutOverlapping(50);
// Decision 22: the views of the last days as one number a day.
// Decisions 25 to 27: what nobody needs any more, one kind after the other.
foreach (CleanVideoFilesJob::KINDS as $number => $kind) {
    Schedule::job(new CleanVideoFilesJob($kind))->dailyAt(sprintf('02:%02d', 10 + 5 * $number))->timezone('Asia/Dhaka')->withoutOverlapping(720);
}
Schedule::job(new CountViewsJob)->dailyAt('00:40')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// Prescriptions (plan-WP-17 decisions 23, 25 and 26): a doctor who has not signed is reminded; a change nobody signed goes after a day;
// every night the seals and the cancels are looked at.
Schedule::job(new ChaseUnsignedJob)->everyFiveMinutes()->withoutOverlapping(2);
Schedule::job(new DropOldChangesJob)->hourlyAt(50)->withoutOverlapping(50);
// Decision 30: papers whose file was never made, because the PDF maker or a worker was away.
Schedule::job(new MakePapersJob)->everyFiveMinutes()->withoutOverlapping(2);
// Decision 37: the bells of the next quarter of an hour, and a week before a medicine "until the next visit" ends.
Schedule::job(new PlanMedicineTimesJob)->everyFiveMinutes()->withoutOverlapping(2);
Schedule::job(new TellVisitDueJob)->dailyAt('10:05')->timezone('Asia/Dhaka')->withoutOverlapping(720);
// Decision 8: papers signed before the patient's side stood.
Schedule::job(new FillPatientRowsJob)->dailyAt('02:35')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::command('prescriptions:verify')->dailyAt('00:50')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// Support (plan-WP-15 decisions 21 and 34): danger words nobody has looked at, and conversations nobody went on with.
Schedule::job(new AlarmClockJob)->everyMinute()->withoutOverlapping(2);
Schedule::job(new CloseQuietThreadsJob)->hourlyAt(50)->withoutOverlapping(50);
// Decision 27: the dates of the complaints.
Schedule::job(new ComplaintClockJob)->hourlyAt(5)->withoutOverlapping(50);
// Decision 40: what came through the contact page and is no complaint.
Schedule::job(new EndContactMessagesJob)->dailyAt('03:35')->timezone('Asia/Dhaka')->withoutOverlapping(720);
// Reviews (decisions 35, 36 and 38): "how was it?", what waits too long, and the public number once a month.
Schedule::job(new AskForReviewsJob)->everyMinute()->withoutOverlapping(2);
Schedule::job(new LateReviewsJob)->dailyAt('09:05')->timezone('Asia/Dhaka')->withoutOverlapping(720);
Schedule::job(new CountReviewsJob)->monthlyOn(1, '00:25')->timezone('Asia/Dhaka')->withoutOverlapping();

// The AI (plan-WP-20 decision 15): tasks whose worker was killed are taken up again.
Schedule::job(new AiWatchman)->everyMinute()->withoutOverlapping(2);
// Decision 11: the brief for the doctor, some time before the consult.
Schedule::job(new DueBriefsJob)->everyMinute()->withoutOverlapping(2);
// Decision 15: the drafts after a call that nobody has begun.
Schedule::job(new DueDraftsJob)->everyMinute()->withoutOverlapping(2);

// Decision 23: old words of calls and drafts, and old tasks.
Schedule::job(new EndOldAiWordsJob)->dailyAt('04:45')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// Uploaded files at the scanner (plan-WP-25 decision 25): is it there, and what waits. At night the content of refused files goes.
Schedule::job(new ScanWaitingFilesJob)->everyMinute()->withoutOverlapping(5);
Schedule::job(new EndRefusedFilesJob)->dailyAt('04:55')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// The list of misuse (plan-WP-25 decision 21): what the night finds, for a person to look at.
Schedule::job(new FraudScanJob)->dailyAt('04:50')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// What is past its days or years, rule by rule (plan-WP-25 decision 7). Beside the other lines of its minute, because it may take long.
Schedule::command('retention:run')->dailyAt(RetentionNight::AT)->timezone('Asia/Dhaka')->withoutOverlapping(360)->runInBackground();

// Failed jobs: a payload may hold a number or a text (sealed), and it stays when its person is erased (review W8F2, L9).
Schedule::command('queue:prune-failed --hours=720')->dailyAt('04:00')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// Messages, notices and planned reminders whose days are over (plan-WP-15 decision 40). Last in this file: nothing of its minute waits for it.
Schedule::command('messages:end-old')->dailyAt('03:20')->timezone('Asia/Dhaka')->withoutOverlapping(120);

// Doctor chats (plan-WP-19 decision 24): what a doctor left without an answer waits for the next shift.
Schedule::job(new GiveBackChatsJob)->everyMinute()->withoutOverlapping(2);
// Emergency access (plan-WP-19 decision 23): the patient's side hears of it when it has ended, and what nobody looked at in time is told each morning.
Schedule::job(new TellOfEmergencyAccessJob)->everyMinute()->withoutOverlapping(2);
Schedule::job(new LateEmergencyReviewsJob)->dailyAt('09:10')->timezone('Asia/Dhaka')->withoutOverlapping(720);
// The numbers of the doctors (plan-WP-19 decision 25): the last three days anew, after the day is over.
Schedule::job(new DailyStatsJob)->dailyAt('01:30')->timezone('Asia/Dhaka')->withoutOverlapping(720);

// The numbers of the first page of the admin panel (plan-WP-24 decision 4): the last three days anew.
Schedule::job(new DailyMetricsJob)->dailyAt('01:30')->timezone('Asia/Dhaka')->withoutOverlapping(15);
// The files of reports whose days are over.
Schedule::job(new EndReportFilesJob)->hourlyAt(40)->withoutOverlapping(15);
