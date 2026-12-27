<?php

declare(strict_types=1);

namespace App\Core\Queues;

/**
 * Every queue the app sends work to (spec/01 section 7). A job says `$this->onQueue(QueueName::Maintenance)`; a job
 * that names none goes to Default.
 *
 * To add a queue (`critical` for urgent alerts comes next): add its case here, then let a supervisor under `defaults`
 * in config/horizon.php read it. Work that may not wait, or that may take long, gets a supervisor of its own, so no
 * other queue can hold its workers. tests/Architecture/QueuesTest.php fails while a name in use is read by nobody.
 */
enum QueueName: string
{
    case Default = 'default';
    case Maintenance = 'maintenance';

    /** "My data" exports: up to 5 minutes each, read through the connection `redis-reports` (its longer retry_after). */
    case Reports = 'reports';

    /** Films of the health videos: up to 15 minutes a job, one at a time, through the connection `redis-media`. */
    case Media = 'media';

    /** Everything that talks to the payment company (plan-WP-13 decision 12): it may keep a job waiting for 15 seconds, so it has workers of its own. */
    case Payments = 'payments';
}
