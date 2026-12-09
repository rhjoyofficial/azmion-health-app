<?php

use App\Core\Health\Checks\CacheCheck;
use App\Core\Health\Checks\CallServerCheck;
use App\Core\Health\Checks\DatabaseCheck;
use App\Core\Health\Checks\MailCheck;
use App\Core\Health\Checks\QueueCheck;
use App\Core\Health\Checks\RealtimeCheck;
use App\Core\Health\Checks\StorageCheck;

return [

    // Checks run by GET /health and GET /api/v1/health (NFR-05), in this order.
    'checks' => [
        DatabaseCheck::class,
        CacheCheck::class,
        QueueCheck::class,
        StorageCheck::class,
        MailCheck::class,
        RealtimeCheck::class,
        CallServerCheck::class,
    ],

    // Each network check gives up after this many seconds.
    'timeout_seconds' => 2,

    // The file store disk the storage check writes to.
    'storage_disk' => env('HEALTH_STORAGE_DISK', 's3'),

    // Requests per minute per IP address.
    'rate_limit_per_minute' => 30,

];
