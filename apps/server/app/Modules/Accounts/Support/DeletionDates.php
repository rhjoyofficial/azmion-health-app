<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;

/**
 * Every date of the wait between the accept of a deletion and the erasure (CR-28, plan-WP-08 decisions 33 and 51). A date is
 * the last second of a day in Dhaka, so the day we name to a person is the last full day to come back. The end can only
 * move later: a database trigger refuses an earlier one, whatever is asked here.
 */
final class DeletionDates
{
    /** The last notice goes out this many days before the end. Not a setting; it is below the lowest wait (14 days). */
    public const int LAST_NOTICE_DAYS = 7;

    public function __construct(private readonly SettingsService $settings) {}

    /** The end of an accept made at this moment: the end of that day in Dhaka plus `data_rights.deletion_wait_days`. */
    public function eraseAfter(CarbonImmutable $acceptedAt): CarbonImmutable
    {
        return self::endOfDay($acceptedAt, $this->settings->int('data_rights.deletion_wait_days'));
    }

    /** From this moment on the last notice is due. */
    public function noticeFrom(CarbonImmutable $eraseAfter): CarbonImmutable
    {
        return $eraseAfter->subDays(self::LAST_NOTICE_DAYS);
    }

    /** The end once the last notice was sent at this moment: 7 full days stay after it, and never fewer than were promised. */
    public function afterNotice(CarbonImmutable $eraseAfter, CarbonImmutable $sentAt): CarbonImmutable
    {
        $full = self::endOfDay($sentAt, self::LAST_NOTICE_DAYS);

        return $full->greaterThan($eraseAfter) ? $full : $eraseAfter;
    }

    /** Bangladesh has no summer time, so a day is 24 hours. */
    private static function endOfDay(CarbonImmutable $moment, int $daysLater): CarbonImmutable
    {
        return DhakaTime::dayEnd($moment)->addDays($daysLater)->subSecond();
    }
}
