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
        // audit_seals.day is a calendar day in this zone (spec/01 section 7: AuditSealJob 00:10 Dhaka seals the previous day).
        'seal_timezone' => 'Asia/Dhaka',
    ],

    // What a browser may do on our pages (Core PagePolicy): `strict` stops what is not allowed, anything else only tells.
    'page_policy' => env('PAGE_POLICY', 'report'),

    // Blind indexes (`*_hash` next to `*_enc`, spec/02 section 1): HMAC-SHA256 with this key, separate from APP_KEY
    // and from the audit key (WP-03). Rotating it means re-hashing every row from its decrypted value.
    'blind_index' => [
        'key' => env('BLIND_INDEX_KEY'),
    ],

    // Partitioned tables (monthly, spec/02): core:partitions keeps this many future months ready.
    'partitions' => [
        // One more than `alarm_below`: the monthly run is on the last day of a month in UTC, so one month is used up before the next run.
        'months_ahead' => 4,
        // The health page is red (`table_parts`) when a table has fewer future months than this.
        'alarm_below' => 3,
        // The migration that creates a partitioned table makes every month from here on (no row is older than the product).
        'first_month' => '2026-12',
        // table => partition column. Each tool that owns a partitioned table adds its line.
        'tables' => [
            'audit_logs' => 'occurred_at',
            'access_logs' => 'occurred_at',
            'notifications' => 'created_at',
            'call_quality_stats' => 'minute',
            'message_logs' => 'created_at',
            'health_video_events' => 'occurred_at',
        ],
    ],

    // Lists (ListQuery): ?limit default and hard ceiling, whatever the client asks (spec/05 1.5: 20 and 100).
    'pagination' => [
        'default_size' => 20,
        'max_size' => 100,
    ],

    // Settings and rule sets: how long a cached read may live. A change replaces the cache token at commit,
    // so this only bounds the cost of a lost token update (for example a crash right after the commit).
    'settings' => [
        'cache_seconds' => 300,
    ],

    // Idempotency-Key: fallback before the setting api.idempotency_hours exists, and how long a running request
    // holds its key. The hold must outlast the longest request (web server timeout); after it, a retry may take over.
    'idempotency' => [
        'fallback_hours' => 24,
        'lock_seconds' => 120,
    ],

    // Sample data (sample:seed / sample:reset): the version written to sample_data_runs.seed_version.
    // Bump it whenever the seed content changes (WP-05 set the first real one). wp09-1: the AdminSample part
    // (plan-WP-09 decision 51). wp10-1: the WebsiteSample part (plan-WP-10 decision 25); wp11-1: the sample doctors
    // under the rules of WP-11 (pictures in the vault, the publish mark of the shift). wp11-2: the two joined, one value for both.
    // wp11-wp18-1 and 2: the papers of the sample patient and the sample child (plan-WP-18 decision 55), PAT with the family role.
    // wp11-wp18-3: the website, the videos and the papers joined, one value for all of them.
    // wp11-wp12a-wp23-wp18-1: the bookings beside them (plan-WP-12): the consent of a consult, the notices about bookings, the general form.
    // wp11-wp12a-wp23-wp18-1: the videos of the sample doctors in every state (plan-WP-23).
    // wp11-wp12a-wp13a-wp15b-wp23-wp18-2: something for every desk of support (plan-WP-15): conversations, a call to make, complaints, messages.
    // wp18-2: the measured values of the sample patient (plan-WP-18, part 18b).
    'sample' => [
        'seed_version' => 'wp11-wp12a-wp13a-wp15b-wp23-wp18-2',
        // The sample login PIN (plan-WP-05 decision 24, plan-WP-07 decision 41 and R27: no password any more): only from
        // the environment, never in git. scripts/setup-local.ps1 draws one the PIN rules accept into apps/server/.env;
        // phpunit.xml carries a throwaway test value. The seed refuses a missing or too-easy PIN and stores it only as
        // the PIN hash.
        'login_pin' => env('SAMPLE_LOGIN_PIN'),
    ],

    // The seal of a signed prescription (plan-WP-17 decision 23): the number of the key and the 32 secret bytes in base64, only from the
    // environment. Its public part stands in database/data/rx-seal-keys.php. Without both nobody signs on a real website.
    'rx_seal' => [
        'key_id' => env('RX_SEAL_KEY_ID'),
        'secret' => env('RX_SEAL_SECRET'),
        // Where the hashes of each day are written down, outside the database (prescriptions:verify).
        'list_disk' => env('RX_SEAL_LIST_DISK', 'local'),
    ],

    // Backups (plan-WP-25). Where the deletion log lies outside the database, and the folders of the copies: names of disks and folders only.
    // The key of the copies is an environment value of the containers that use it and never comes near the app.
    'backup' => [
        'outside_disk' => env('BACKUP_OUTSIDE_DISK', 'backup'),
    ],

    // The scanner of uploaded files, clamd of ClamAV (plan-WP-25 decision 25). Only horizon stands in its network. No host = no scanner:
    // uploaded files wait, and the health page says so.
    'scanner' => [
        'host' => env('SCANNER_HOST', ''),
        'port' => (int) env('SCANNER_PORT', 3310),
        'connect_seconds' => 2,
        // Longer than MaxScanTime of the container (60 s), shorter than the time of the job (FileScans::MOST_SECONDS).
        'answer_seconds' => 90,
    ],

    // Files: our bucket names (spec/02 files.bucket) mapped to the S3 bucket that holds them.
    'files' => [
        // Which store (config/filesystems.php) each bucket lies in, one line for each. Recordings fill the disk, so they may move to
        // another store alone (plan-WP-16 decision 27, with the way to move). A bucket without a line stops the start of the app.
        'disks' => [
            'vault' => env('FILES_DISK_VAULT', 's3'),
            'clinical-docs' => env('FILES_DISK_CLINICAL_DOCS', 's3'),
            'recordings' => env('FILES_DISK_RECORDINGS', 's3'),
            'replay-cache' => env('FILES_DISK_REPLAY_CACHE', 's3'),
            'staging' => env('FILES_DISK_STAGING', 's3'),
            'exports' => env('FILES_DISK_EXPORTS', 's3'),
            'public-media' => env('FILES_DISK_PUBLIC_MEDIA', 's3'),
            'backups' => env('FILES_DISK_BACKUPS', 's3'),
            'health-videos' => env('FILES_DISK_HEALTH_VIDEOS', 's3'),
            'intake' => env('FILES_DISK_INTAKE', 's3'),
        ],
        // What anybody may read without signing in (FileStore::play() and servePublic(): at most 1 MB of a video, a picture)
        // waits this long for the storage and is asked for once, so a dead storage cannot hold every worker. Private files
        // have no such limit: a long recording may take its time.
        'public_read' => [
            'connect_seconds' => 2,
            'total_seconds' => 10,
        ],
        // How much room is left (FreeRoom): Garage's page of numbers, with a token that opens nothing else (plan-WP-23 decision 4).
        'free_room' => [
            'metrics_url' => env('GARAGE_METRICS_URL', 'http://garage:3903/metrics'),
            'token' => env('GARAGE_METRICS_TOKEN'),
        ],
        'buckets' => [
            'vault' => env('FILES_BUCKET_VAULT', 'dorodi-vault'),
            'clinical-docs' => env('FILES_BUCKET_CLINICAL_DOCS', 'dorodi-clinical-docs'),
            'recordings' => env('FILES_BUCKET_RECORDINGS', 'dorodi-recordings'),
            'replay-cache' => env('FILES_BUCKET_REPLAY_CACHE', 'dorodi-replay-cache'),
            'staging' => env('FILES_BUCKET_STAGING', 'dorodi-staging'),
            'exports' => env('FILES_BUCKET_EXPORTS', 'dorodi-exports'),
            'public-media' => env('FILES_BUCKET_PUBLIC_MEDIA', 'dorodi-public-media'),
            'backups' => env('FILES_BUCKET_BACKUPS', 'dorodi-backups'),
            'health-videos' => env('FILES_BUCKET_HEALTH_VIDEOS', 'dorodi-health-videos'),
            // Where the recorder puts its files in clear, with a key that can only write; no row of `files` lies here (Intake).
            'intake' => env('FILES_BUCKET_INTAKE', 'dorodi-intake'),
        ],
        // Uploads worked on at the same time, all servers together: pictures redrawn (about 36 MiB each) and original PDFs
        // checked (about 19 MiB for a scan of 10 MB, more for a hostile file). Each one holds a PHP worker.
        'reencode_parallel' => (int) env('FILES_REENCODE_PARALLEL', 2),
    ],

    // The container that makes a PDF of our own pages (plan-WP-13 decision 36, service `pdf` of infra/local/compose.yaml).
    'pdf' => [
        'url' => env('PDF_MAKER_URL', 'http://pdf:3000'),
        'connect_seconds' => 2,
        // Longer than the container works on one page (--api-timeout), shorter than the job that waits for it.
        'total_seconds' => 20,
    ],

    // The container `ai` (services/ai; plan-WP-20 decisions 1 to 3): it knows nothing and reaches nobody.
    'ai' => [
        'url' => env('AI_SERVICE_URL', 'http://ai:8000'),
        // One secret for each direction, 32 characters or more (scripts/setup-local.ps1 makes them).
        'request_secret' => env('AI_REQUEST_SECRET'),
        'answer_secret' => env('AI_ANSWER_SECRET'),
        'connect_seconds' => 2,
        // Longer than the service holds a task back before it says "still running" (10), shorter than the job that waits for it.
        'total_seconds' => 15,
        'delete_seconds' => 5,
    ],

    // The folder PHP and the film cutter share: `in`, `out` and `signs` (plan-WP-23 decision 6, infra/local/compose.yaml).
    'films' => [
        'folder' => env('FILM_FOLDER', '/var/films'),
    ],

    // The same for the film joiner, in memory: the pieces of one recording lie there in clear for seconds (plan-WP-16 decision 32).
    'recordings' => [
        'folder' => env('RECORDINGS_FOLDER', '/var/recordings'),
    ],

];
