<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // No address of the framework's own: what people may have goes out through FileStore.
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        // What leaves the database for a second place: the deletion log and the copies of the files (plan-WP-25). On a server its own volume.
        'backup' => [
            'driver' => 'local',
            'root' => env('BACKUP_ROOT', storage_path('app/backup')),
            'throw' => true,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        // The nightly lists of the seals of prescriptions, with RX_SEAL_LIST_DISK=seal_lists (release.md, B5): a store of another company or on
        // another machine, with keys of its own, whose bucket was made with object lock. Our own Garage has none.
        'seal_lists' => [
            'driver' => 's3',
            'key' => env('SEAL_LISTS_ACCESS_KEY'),
            'secret' => env('SEAL_LISTS_SECRET_KEY'),
            'region' => env('SEAL_LISTS_REGION', 'us-east-1'),
            'bucket' => env('SEAL_LISTS_BUCKET'),
            'endpoint' => env('SEAL_LISTS_ENDPOINT'),
            'use_path_style_endpoint' => env('SEAL_LISTS_PATH_STYLE', true),
            'http' => ['connect_timeout' => 5, 'timeout' => 60],
            // Each list is written with a day before which nobody can change or delete it (Prescriptions\Support\SealListStore).
            'object_lock' => true,
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
