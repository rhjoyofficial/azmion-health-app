<?php

declare(strict_types=1);

use App\Modules\Accounts\Jobs\PruneExportsJob;
use App\Modules\Accounts\Jobs\RunDueDeletionsJob;
use App\Modules\AI\Jobs\EndOldAiWordsJob;
use App\Modules\AI\Jobs\EndOldTalksJob;
use App\Modules\Booking\Jobs\PurgeIntakeAfterYearsJob;
use App\Modules\Calls\Jobs\DeleteOldRecordingsJob;
use App\Modules\Doctors\Jobs\PruneRejectedApplicationsJob;
use App\Modules\Education\Jobs\CleanVideoFilesJob;
use App\Modules\Foundation\Jobs\PruneAuthRecords;
use App\Modules\Payments\Jobs\WipePayoutAccountsJob;
use App\Modules\Support\Jobs\EndContactMessagesJob;

/*
 * Which `retention.*` setting is answered by what (plan-WP-25 decision 7). The rules of the nightly run name their setting themselves;
 * here stand the others. Read by App\Core\DataRights\Retention\RetentionPlan; RetentionSettingsTest fails when a setting has no answer.
 *
 * jobs:     a job or command of its own ends it, and it stands in the schedule.
 * made_with: the arguments of a job that has some.
 * not_yet:  nothing ends it (or not all of it) yet, because no row can be old enough. The day it can first come due is worked out from
 *           the setting; the health line goes red well before that day, so none of these is forgotten.
 */

return [
    'jobs' => [
        // A closed account is one that waits for its deletion, and that comes within days, not after the year of this setting.
        'retention.accounts.years_after_close' => RunDueDeletionsJob::class,
        'retention.health_records.years_after_last_activity' => PurgeIntakeAfterYearsJob::class,
        'retention.recordings.years' => DeleteOldRecordingsJob::class,
        'retention.recordings_video.years' => DeleteOldRecordingsJob::class,
        'retention.transcripts.years' => EndOldAiWordsJob::class,
        'retention.ai_jobs.days' => EndOldAiWordsJob::class,
        'retention.ai_chat.days' => EndOldTalksJob::class,
        'retention.ai_chat_danger.years' => EndOldTalksJob::class,
        'retention.auth_events.days' => PruneAuthRecords::class,
        'retention.video_reports.years' => CleanVideoFilesJob::class,
        'retention.notifications.days' => 'messages:end-old',
        'retention.message_logs.days' => 'messages:end-old',
        'retention.exports.days' => PruneExportsJob::class,
        'retention.doctor_applications.rejected_days' => PruneRejectedApplicationsJob::class,
        'retention.doctor_applications.max_keep_years' => PruneRejectedApplicationsJob::class,
        'retention.payout_accounts.days' => WipePayoutAccountsJob::class,
        'retention.contact_messages.days' => EndContactMessagesJob::class,
        // The files here; the copies of the database go with the program that makes them, which asks for the same days.
        'retention.backups.days' => 'backup:files',
    ],
    // What a job is made with when a restore runs it again (App\Modules\Foundation\Backups\Replay); the others need nothing.
    'made_with' => [
        CleanVideoFilesJob::class => ['kind' => 'reports'],
    ],
    'not_yet' => [
        'retention.health_records.years_after_last_activity' => 'the forms, recordings of voice notes and messages of a call go; notes, prescriptions, papers, values and chats wait for their doors',
        'retention.consent_records.years_after_close' => 'consents',
        'retention.audit_logs.years' => 'the audit trail, by whole months',
        'retention.access_logs.years' => 'who opened a record, by whole months',
        'retention.finance.years' => 'payments, ledger and papers; the accountant is asked first',
        'retention.complaints.years' => 'complaints, through SupportRetentionDoor',
        'retention.support.years' => 'chats and tasks of support, through SupportRetentionDoor',
        'retention.incidents.years' => 'incidents, through IncidentRetentionDoor',
        'retention.reviews.years' => 'reviews, through SupportRetentionDoor',
        'retention.stats.years' => 'the numbers of the day',
        'retention.quality.years' => 'quality reviews',
        'retention.perks.years' => 'codes, invites and steps',
        'retention.operations.years' => 'rosters, tasks and staff who left',
        'retention.doctors.years_after_leave' => 'doctors who left',
        'retention.data_rights.years' => 'requests about personal data',
        'retention.deletion_logs.years' => 'the log of what was deleted',
    ],
];
