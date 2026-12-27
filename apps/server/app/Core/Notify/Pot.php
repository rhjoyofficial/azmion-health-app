<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Queues\QueueName;

/** What an SMS is paid from (plan-WP-15 decision 6): seven pots of parts a day; one never takes from another. */
enum Pot: string
{
    case CodeStaff = 'code_staff';
    case CodeKnown = 'code_known';
    case CodeNew = 'code_new';

    /** A dangerous value, nothing else. */
    case Critical = 'critical';

    /** "Your doctor is calling", warnings about the account, money that leaves the wallet. */
    case Urgent = 'urgent';

    /** The alarm for danger words, nothing else. */
    case NightAlarm = 'night_alarm';
    case Normal = 'normal';

    public function isCode(): bool
    {
        return in_array($this, [self::CodeStaff, self::CodeKnown, self::CodeNew], true);
    }

    /** Doctors, staff and partners always get their code: this pot counts and alarms, it never refuses. */
    public function onlyAlarms(): bool
    {
        return $this === self::CodeStaff;
    }

    /** Sent once more when nobody can say whether it went out (decision 2); the database holds the same list. */
    public function mayGoAgainAfterUnknown(): bool
    {
        return in_array($this, [self::Critical, self::Urgent, self::NightAlarm], true);
    }

    /** Seconds after which a worker that took the message counts as dead. A job may run 40. */
    public function lookAfterSeconds(): int
    {
        return $this->mayGoAgainAfterUnknown() ? 45 : 120;
    }

    /** Ordinary messages have workers of their own, so a thousand reminders never stand before a code or a ring. */
    public function queue(): QueueName
    {
        return $this === self::Normal ? QueueName::Messages : QueueName::Critical;
    }
}
