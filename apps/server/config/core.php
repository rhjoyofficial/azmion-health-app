<?php

declare(strict_types=1);

/*
 * Core kit (WP-02) technical config. Business values are SETTINGS (spec/08), never here:
 * this file holds only keys, infrastructure names and the fallbacks used before the settings table exists.
 * One section per tool; each tool's owner edits only its own section.
 */

return [

    // Audit: personal and health values are stored only as HMAC-SHA256 with this key, separate from APP_KEY (RT-11).
    'audit' => [
        'hmac_key' => env('AUDIT_HMAC_KEY'),
    ],

    // Partitioned tables (monthly, spec/02): core:partitions keeps this many future months ready.
    'partitions' => [
        'months_ahead' => 3,
        // table => partition column. Each tool that owns a partitioned table adds its line.
        'tables' => [
            // 'audit_logs' => 'occurred_at',
            // 'access_logs' => 'occurred_at',
            // 'notifications' => 'created_at',
        ],
    ],

    // Lists: hard ceiling on page size, whatever the client asks (spec/05).
    'pagination' => [
        'default_size' => 25,
        'max_size' => 100,
    ],

    // Idempotency-Key fallback before the setting api.idempotency_hours exists.
    'idempotency' => [
        'fallback_hours' => 24,
    ],

    // Files: our bucket names (spec/02 files.bucket) mapped to the S3 bucket that holds them.
    'files' => [
        'disk' => 's3',
        'buckets' => [
            'vault' => env('FILES_BUCKET_VAULT', 'biohealth-vault'),
            'clinical-docs' => env('FILES_BUCKET_CLINICAL_DOCS', 'biohealth-clinical-docs'),
            'recordings' => env('FILES_BUCKET_RECORDINGS', 'biohealth-recordings'),
            'replay-cache' => env('FILES_BUCKET_REPLAY_CACHE', 'biohealth-replay-cache'),
            'staging' => env('FILES_BUCKET_STAGING', 'biohealth-staging'),
            'exports' => env('FILES_BUCKET_EXPORTS', 'biohealth-exports'),
            'public-media' => env('FILES_BUCKET_PUBLIC_MEDIA', 'biohealth-public-media'),
            'backups' => env('FILES_BUCKET_BACKUPS', 'biohealth-backups'),
        ],
    ],

];
