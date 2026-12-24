<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\TemplateNotFound;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A notice of this module, sent after the commit and never by a rolled back change (plan-WP-11 decision 51). A template
 * that is not seeded yet is skipped: the change itself stands. $values never hold a reason typed by staff, a document, a
 * phone number or the BMDC number.
 */
final class DoctorNotices
{
    /** @param  array<string, string|int>  $values */
    public static function sendAfterCommit(string $userId, string $key, array $values = [], ?NotificationLink $link = null): void
    {
        DB::afterCommit(static fn () => self::sendNow($userId, $key, $values, $link));
    }

    /**
     * Written with the change itself: only for a notice that is looked for under a lock before it is told, because the lock
     * must not go before the notice is there. Its delivery still waits for the commit (Notifier).
     *
     * @param  array<string, string|int>  $values
     */
    public static function sendNow(string $userId, string $key, array $values = [], ?NotificationLink $link = null): void
    {
        $user = User::query()->find($userId);
        if ($user === null) {
            return;
        }
        try {
            app(Notifier::class)->notify($user, $key, $values, $link);
        } catch (TemplateNotFound) {
            // See the class comment.
        }
    }
}
