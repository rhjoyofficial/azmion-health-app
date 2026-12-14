<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Notify\Notifier;
use App\Core\Notify\TemplateNotFound;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Security notices (plan-WP-07 decision 39): sent through the Core Notifier once the change that caused them has
 * committed, so a rolled-back change never tells anyone anything. No code, PIN or full phone number ever goes into
 * the values.
 *
 * TODO(WP-07 group C): the `security.*` templates are seeded by group C (NotificationTemplateSeeder). Until a key has
 * a published in_app template the notice is skipped here instead of failing the security action; once group C has
 * seeded them, SecurityNoticesTest proves each one arrives.
 */
final class SecurityNotices
{
    /** @param array<string, string|int> $values */
    public static function sendAfterCommit(User $user, string $key, array $values = []): void
    {
        DB::afterCommit(static function () use ($user, $key, $values): void {
            try {
                app(Notifier::class)->notify($user, $key, $values);
            } catch (TemplateNotFound) {
                // Template not seeded yet (see the class comment): the security change itself stands.
            }
        });
    }

    /** The same notice to every active admin (holders of ADM, not revoked; locked accounts are not told). */
    public static function sendToAdminsAfterCommit(string $key): void
    {
        foreach (self::activeAdmins() as $admin) {
            self::sendAfterCommit($admin, $key);
        }
    }

    /** @return list<User> */
    public static function activeAdmins(): array
    {
        return array_values(User::query()->where('status', 'active')
            ->whereIn('id', DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')->select('user_roles.user_id'))
            ->get()->all());
    }
}
