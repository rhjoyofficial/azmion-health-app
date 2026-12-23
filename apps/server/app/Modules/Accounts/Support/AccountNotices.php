<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The in-app notices of Accounts (plan-WP-08 decision 42, NotificationTemplateSeeder::ACCOUNTS), sent once the change that
 * caused them has committed. $personId is the person a notice names, so that person's erasure finds it (decision 33). No
 * health word, phone or NID is ever a value.
 */
final class AccountNotices
{
    /** @param  array<string, string|int>  $values */
    public static function sendAfterCommit(User $to, string $key, array $values = [], ?NotificationLink $link = null, ?string $personId = null): void
    {
        DB::afterCommit(static function () use ($to, $key, $values, $link, $personId): void {
            $user = User::query()->find($to->id);
            if ($user === null || $user->status === 'erased') {
                return;
            }
            app(Notifier::class)->notify($user, $key, $values, link: $link, personId: $personId, channels: [NotifyChannel::InApp]);
        });
    }
}
