<?php

declare(strict_types=1);

namespace App\Core\Notify;

/** One row of the table "which notice goes where" (plan-WP-15 decision 10). */
final readonly class NoticeRule
{
    /**
     * @param  string|null  $switch  its name in the setting `notifications.sms_by_notice`; null: the SMS can never be switched off
     * @param  int|null  $mark  only for a reminder: the minutes before the consult, looked up in the list `reminder_minutes`
     * @param  string|null  $words  the key of the SMS words, when several notices share one neutral text
     */
    public function __construct(
        public ?string $switch,
        public Pot $pot = Pot::Normal,
        public Circle $circle = Circle::Login,
        public NoticeNight $night = NoticeNight::Goes,
        public bool $mustArrive = false,
        public ?int $mark = null,
        public ?string $words = null,
    ) {}
}
