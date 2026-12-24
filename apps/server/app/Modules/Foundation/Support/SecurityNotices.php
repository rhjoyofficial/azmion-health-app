<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\TemplateNotFound;
use App\Core\Notify\TemplateRenderer;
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
    /**
     * The notices spec/03 also sends by SMS: 5.2 the PIN lock ("told by SMS log"), 6.2 a new sign-in ("push + SMS log"),
     * 6.4 the phone move ("both numbers get a notice": this one reaches the account's number, which is the NEW one by
     * the time the move has committed; the old number gets the freeze link from ConfirmPhoneChange). And the reset of a
     * doctor's PIN by an admin (plan-WP-11 decision 50): it signs every device out, so the app alone would tell nobody.
     * Their text goes through the bound SmsSender (the message log on a developer PC in sample mode; the R15 sample
     * guard keeps sample data on the log whatever sender is bound), never through the Notifier's log channel.
     */
    public const array BY_SMS = ['security.pin_locked', 'security.new_sign_in', 'security.phone_changed', 'security.own_second_step_reset'];

    /** @param array<string, string|int> $values */
    public static function sendAfterCommit(User $user, string $key, array $values = []): void
    {
        DB::afterCommit(static function () use ($user, $key, $values): void {
            // plan-WP-08 decision 33: an account erased in the same transaction is told nothing (re-read after commit).
            $user = User::query()->find($user->id);
            if ($user === null || $user->status === 'erased') {
                return;
            }
            $bySms = in_array($key, self::BY_SMS, true);
            try {
                // An SMS notice keeps its in-app row; its text goes by text() below, not by the Notifier's channels.
                app(Notifier::class)->notify($user, $key, $values, channels: $bySms ? [] : null);
            } catch (TemplateNotFound) {
                // Template not seeded yet (see the class comment): the security change itself stands.
            }
            if ($bySms) {
                self::text($user, $key, $values);
            }
        });
    }

    /**
     * The SMS of a notice to the account's own number, in the account's language (else Bangla). No gateway (outside a
     * developer PC) leaves the in-app notice only; sample data still lands on the log through the guard.
     *
     * @param  array<string, string|int>  $values
     */
    private static function text(User $user, string $key, array $values): void
    {
        $phone = $user->phone_enc;
        if (! is_string($phone) || $phone === '') {
            return;
        }
        $locale = ($user->getAttributes()['locale'] ?? null) === 'en' ? 'en' : 'bn';
        $template = NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $locale)->first()
            ?? NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $locale === 'bn' ? 'en' : 'bn')->first();
        if ($template === null) {
            return;
        }
        try {
            app(SmsSender::class)->send($phone, app(TemplateRenderer::class)->render((string) $template->body, $values), $key);
        } catch (SmsUnavailable) {
            // No SMS gateway here: the owner still has the in-app notice.
        }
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
