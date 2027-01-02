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
use App\Core\Health\Checks\StorageCheck;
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

];
