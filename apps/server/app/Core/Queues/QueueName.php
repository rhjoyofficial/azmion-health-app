<?php

declare(strict_types=1);

namespace App\Core\Queues;

/**
 * Every queue the app sends work to (spec/01 section 7). A job says `$this->onQueue(QueueName::Maintenance)`; a job
 * that names none goes to Default.
 *
 * To add a queue: add its case here, then let a supervisor under `defaults`
 * in config/horizon.php read it. Work that may not wait, or that may take long, gets a supervisor of its own, so no
 * other queue can hold its workers. tests/Architecture/QueuesTest.php fails while a name in use is read by nobody.
 */
enum QueueName: string
{
    case Default = 'default';

    /** Sign-in codes and what cannot wait: a dangerous value, a ring, a warning about the account (plan-WP-15 decision 44). */
    case Critical = 'critical';

    /** Ordinary SMS and mail, with workers of their own: reminders never stand before a payment job. */
    case Messages = 'messages';
    case Maintenance = 'maintenance';

    /** "My data" exports: up to 5 minutes each, read through the connection `redis-reports` (its longer retry_after). */
    case Reports = 'reports';

    /** Reports of the staff as files (plan-WP-24 decision 11): a worker of its own, so a year of money never stands before the own data of a patient. */
    case ReportFiles = 'report-files';

    /** Films of the health videos: up to 15 minutes a job, one at a time, through the connection `redis-media`. */
    case Media = 'media';

    /** Everything that talks to the payment company (plan-WP-13 decision 12): it may keep a job waiting for 15 seconds, so it has workers of its own. */
    case Payments = 'payments';

    /** The talk with the AI service (plan-WP-20): a call may keep a job waiting for 15 seconds, so it has workers of its own. */
    case Ai = 'ai';

    /** Questions of patients who wait at the helper (plan-WP-21): never behind a recording of five minutes. */
    case AiChat = 'ai-chat';

    /** Everything that asks the call server (plan-WP-16): 15 seconds between two looks, so nothing of another kind may stand before it. */
    case Calls = 'calls';

    /**
     * Sealing the pieces of recordings and putting copies together (plan-WP-16 decision 27): never behind a film of 15 minutes, because a
     * piece lies in clear until it is sealed. Through the connection `redis-recordings`.
     */
    case Recordings = 'recordings';

    /** Uploaded files at the scanner (plan-WP-25 decision 25): a slow or lost scanner holds up these workers and nobody else. Through `redis-reports`. */
    case Scans = 'scans';
}
