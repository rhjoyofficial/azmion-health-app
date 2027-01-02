<?php

use App\Core\Queues\QueueName;
use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug((string) env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    'defaults' => [
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => [QueueName::Default->value],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],

        // Sign-in codes, a dangerous value, a ring (plan-WP-15 decision 44): workers of their own, so nothing stands before them. They go on
        // in maintenance mode: the escalation of a dangerous value runs then too, and its SMS must not wait (plan-WP-18 decision 35).
        'supervisor-critical' => [
            'connection' => 'redis',
            'queue' => [QueueName::Critical->value],
            'force' => true,
            'balance' => false,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],

        // Ordinary SMS and mail: a thousand reminders in one minute wait here, and hold up nobody else.
        'supervisor-messages' => [
            'connection' => 'redis',
            'queue' => [QueueName::Messages->value],
            'balance' => false,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],

        // Slow clean-up work: one worker of its own, so it never takes a worker from the sign-in codes on `default`.
        // A supervisor listed here runs in every environment below. How to add a queue: App\Core\Queues\QueueName.
        'supervisor-maintenance' => [
            'connection' => 'redis',
            'queue' => [QueueName::Maintenance->value],
            'balance' => false,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],

        // "My data" exports: long work with one worker of its own. Its connection waits 330 seconds before it hands a job to
        // another worker, longer than the 300 an export may take (tests/Architecture/QueuesTest.php).
        'supervisor-reports' => [
            'connection' => 'redis-reports',
            'queue' => [QueueName::Reports->value],
            'balance' => false,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 300,
            'nice' => 0,
        ],

        // Reports of the staff as files (plan-WP-24 decision 11): the same shape as "my data", and a worker of its own beside it.
        'supervisor-report-files' => [
            'connection' => 'redis-reports',
            'queue' => [QueueName::ReportFiles->value],
            'balance' => false,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 300,
            'nice' => 0,
        ],

        // Films: one worker, because there is one film cutter and one folder for it (plan-WP-23 decisions 6 and 7).
        'supervisor-media' => [
            'connection' => 'redis-media',
            'queue' => [QueueName::Media->value],
            'balance' => false,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 900,
            'nice' => 0,
        ],

        // The payment company (plan-WP-13 decision 12). One job is one question, with 5 and 10 seconds to answer. A slow bank holds up
        // these workers and nobody else.
        'supervisor-payments' => [
            'connection' => 'redis',
            'queue' => [QueueName::Payments->value],
            'balance' => false,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],

        // The AI service (plan-WP-20 decision 3). No worker waits for a long answer: the job goes back and asks again. How many calls
        // go at once is a matter of the machine the service stands on, so it is a value of the environment.
        'supervisor-ai' => [
            'connection' => 'redis',
            'queue' => [QueueName::Ai->value],
            'balance' => false,
            'maxProcesses' => max(1, (int) env('AI_WORKERS', 2)),
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 192,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],

        // A patient waits at the helper (plan-WP-21): the same way of working, with workers of its own.
        'supervisor-ai-chat' => [
            'connection' => 'redis',
            'queue' => [QueueName::AiChat->value],
            'balance' => false,
            'maxProcesses' => max(1, (int) env('AI_CHAT_WORKERS', 2)),
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 192,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],

        // The video call (plan-WP-16): looks at rooms, rings, and ends that nobody decided. One look asks the call server once.
        'supervisor-calls' => [
            'connection' => 'redis',
            'queue' => [QueueName::Calls->value],
            'balance' => false,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 30,
            'nice' => 0,
        ],

        // Recordings (plan-WP-16 decision 27). How many workers is a number of each server: one more machine needs only its number.
        'supervisor-recordings' => [
            'connection' => 'redis-recordings',
            'queue' => [QueueName::Recordings->value],
            'balance' => false,
            'maxProcesses' => (int) env('RECORDINGS_WORKERS', 2),
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 600,
            'nice' => 0,
        ],

        // Uploaded files at the scanner (plan-WP-25 decision 25): one worker for the line of every minute, one for the file somebody waits for.
        'supervisor-scans' => [
            'connection' => 'redis-reports',
            'queue' => [QueueName::Scans->value],
            'balance' => false,
            'maxProcesses' => 2,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 200,
            'nice' => 0,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-1' => [
                'maxProcesses' => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            'supervisor-critical' => ['maxProcesses' => 4],
            'supervisor-messages' => ['maxProcesses' => 3],
            'supervisor-payments' => [
                'maxProcesses' => 4,
            ],
            'supervisor-calls' => ['maxProcesses' => 4],
        ],

        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
