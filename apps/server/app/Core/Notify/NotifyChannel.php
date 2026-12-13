<?php

declare(strict_types=1);

namespace App\Core\Notify;

/**
 * Where a notification goes (spec/02 notification_templates.channel). The case order is the order rows list them in.
 * in_app is the notification centre (FR-NTF-02): the notifications row itself.
 */
enum NotifyChannel: string
{
    case InApp = 'in_app';
    case Push = 'push';
    case Sms = 'sms';
    case Email = 'email';

    /**
     * Unique and in case order, so the same set always gives the same list.
     *
     * @param  iterable<self>  $channels
     * @return list<self>
     */
    public static function sorted(iterable $channels): array
    {
        $asked = [];
        foreach ($channels as $channel) {
            $asked[$channel->value] = true;
        }

        return array_values(array_filter(self::cases(), fn (self $case): bool => isset($asked[$case->value])));
    }
}
