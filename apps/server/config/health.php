<?php

use App\Core\DataRights\Retention\RetentionCheck;
use App\Core\Health\Checks\AiServiceCheck;
use App\Core\Health\Checks\CacheCheck;
use App\Core\Health\Checks\CallServerCheck;
use App\Core\Health\Checks\DatabaseCheck;
use App\Core\Health\Checks\DatabaseLogCheck;
use App\Core\Health\Checks\MailCheck;
use App\Core\Health\Checks\QueueCheck;
use App\Core\Health\Checks\RealtimeCheck;
use App\Core\Health\Checks\ScannerCheck;
use App\Core\Health\Checks\SchedulerCheck;
use App\Core\Health\Checks\StorageCheck;
use App\Core\Health\Checks\TablePartsCheck;
use App\Core\Health\Checks\WebCheck;
use App\Modules\Booking\Support\QueueRunnerCheck;
use App\Modules\Calls\Support\CallsCheck;
use App\Modules\Calls\Support\RecordingsCheck;
use App\Modules\Education\Support\FilmCutterCheck;
use App\Modules\Education\Support\StorageRoomCheck;
use App\Modules\Foundation\Backups\BackupsCheck;
use App\Modules\Payments\Support\NightCheck;
use App\Modules\Prescriptions\Support\SealListsCheck;
use App\Modules\Support\Support\DangerWordsCheck;
use App\Modules\Support\Support\LateComplaintsCheck;
use App\Modules\Vault\Support\FileReferencesCheck;
use App\Modules\Vault\Support\OverdueAlertsCheck;

return [

    // Checks run by GET /health and GET /api/v1/health (NFR-05), in this order.
    'checks' => [
        DatabaseCheck::class,
        DatabaseLogCheck::class,
        CacheCheck::class,
        QueueCheck::class,
        StorageCheck::class,
        ScannerCheck::class,
        MailCheck::class,
        RealtimeCheck::class,
        CallServerCheck::class,
        FileReferencesCheck::class,
        OverdueAlertsCheck::class,
        StorageRoomCheck::class,
        FilmCutterCheck::class,
        NightCheck::class,
        DangerWordsCheck::class,
        LateComplaintsCheck::class,
        AiServiceCheck::class,
        CallsCheck::class,
        RecordingsCheck::class,
        QueueRunnerCheck::class,
        RetentionCheck::class,
        BackupsCheck::class,
        SealListsCheck::class,
        TablePartsCheck::class,
    ],

    // Each network check gives up after this many seconds.
    'timeout_seconds' => 2,

    // The file store disk the storage check writes to.
    'storage_disk' => env('HEALTH_STORAGE_DISK', 's3'),

    // Per IP, callers with the right token.
    'rate_limit_per_minute' => 30,

    // Per IP, wrong tokens before every token from that IP gets 404 for a minute.
    'failed_tokens_per_minute' => 10,

    // Where the two counts above live: never Valkey, so a Valkey outage cannot break /health
    // or lift the guessing limit. Tests use the array store (fresh per test).
    'limiter_store' => env('HEALTH_LIMITER_STORE', 'file'),

    // Callers must send this in the X-Health-Token header. Empty = only local and tests may call.
    'token' => env('HEALTH_TOKEN'),

    // Results are reused for this many seconds, so repeated calls do not re-run the checks.
    'cache_seconds' => 10,

    // The watch (`services:watch`, app/Modules/Foundation/Watch): every check above but `not`, and these two.
    'watch' => [
        'more' => [WebCheck::class, SchedulerCheck::class],
        // They tell by themselves (WatchBackupsJob).
        'not' => [BackupsCheck::class],
        // Also by SMS to the phones of `support.alarm_phones`: without these three no patient reaches a doctor.
        'by_sms' => ['calls', 'database', 'web'],
        // Work that waits for somebody, not a service that has stopped: told once a day, not every half hour.
        'once_a_day' => ['database_log', 'file_references', 'film_room', 'money_night', 'danger_words', 'late_complaints', 'retention', 'seal_lists', 'table_parts'],
        // What a dead service takes along is no alarm of its own.
        'needs' => [
            'queue' => ['cache'],
            'scheduler' => ['cache'],
            'ai' => ['cache', 'queue', 'scheduler'],
            'instant_queue' => ['cache', 'queue', 'scheduler'],
            'calls_look' => ['cache', 'queue', 'scheduler'],
            'critical_alerts' => ['cache', 'scheduler'],
            'recordings' => ['cache', 'queue', 'scheduler', 'storage'],
            'film_cutter' => ['cache', 'queue', 'scheduler'],
            // A worker asks it every minute and leaves the answer in the cache.
            'scanner' => ['cache', 'queue', 'scheduler'],
            'film_room' => ['cache', 'storage'],
            // These read a setting, and the settings are read through the cache.
            ...array_fill_keys(['file_references', 'money_night', 'danger_words', 'late_complaints', 'retention'], ['cache']),
        ],
        // The app as the other containers reach it, by a name that stands in TRUSTED_HOSTS.
        'web' => [env('HEALTH_APP_URL', 'http://app:8000').'/up', env('HEALTH_APP_URL', 'http://app:8000').'/bn'],
        'web_seconds' => 5,
        // `name:port` of the web server in front (infra/server/compose.yaml); empty on a PC, which has none.
        'front' => env('HEALTH_FRONT', ''),
        // On the disk that all parts share: the sign of the clock of our jobs, and what the watch must know without a database.
        'clock' => storage_path('framework/clock'),
        'folder' => storage_path('framework/watch'),
    ],

];
