<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Models\User;
use App\Modules\Support\Models\ContactMessage;

/** Who of ours hears about a message of the contact page (plan-WP-15 decision 32). The one who wrote it never hears from here: the page sends nothing. */
final class ContactNews
{
    public const string SPAM = 'staff.contact_spam';

    public const string LATE = 'staff.contact_late';

    public function __construct(private readonly Notifier $notifier, private readonly StaffAlarm $alarm) {}

    /** A complaint, or one that operations handed over. */
    public function waits(ContactMessage $message): void
    {
        $this->tell(ContactReaders::leads($message), ComplaintNews::WAITING, $message);
    }

    /** Operations have the list; whoever reads in their place is told by name of the thing. */
    public function danger(ContactMessage $message): void
    {
        $this->tell(ContactReaders::leads($message), StaffAlarm::TEXT, $message, ['count' => $this->alarm->waiting()]);
    }

    /** So that nobody makes a complaint disappear alone. */
    public function spam(ContactMessage $message, User $by): void
    {
        $this->tell(array_filter(ContactReaders::leads($message, 'ADM'), fn (User $one): bool => $one->id !== $by->id), self::SPAM, $message);
    }

    public function late(ContactMessage $message): void
    {
        $this->tell(ContactReaders::leads($message, 'ADM'), self::LATE, $message);
    }

    /**
     * @param  array<array-key, User>  $staff
     * @param  array<string, int>  $values
     */
    private function tell(array $staff, string $key, ContactMessage $message, array $values = []): void
    {
        foreach ($staff as $one) {
            $this->notifier->notify($one, $key, $values, new NotificationLink('contact_message', $message->id));
        }
    }
}
