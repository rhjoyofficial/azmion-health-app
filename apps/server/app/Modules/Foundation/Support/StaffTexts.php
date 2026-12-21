<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Http\PublicUrl;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\TemplateNotFound;
use App\Core\Notify\TemplateRenderer;
use App\Core\Settings\SettingsService;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The text messages of the staff pages (plan-WP-09 decisions 36 and 54): the invite, and the two notices of a phone
 * change (to the old number and to the new one). Their words are SMS templates (NotificationTemplateSeeder::STAFF_SMS,
 * editable like every template), in the staff language (lang.staff_default, the language the admin panel speaks to
 * every staff account), else the other one; no code, PIN or phone number ever goes in.
 * Sent after the save commits, so a rolled-back save texts nobody. No gateway here: nothing is sent, the save stands.
 * The invite also goes by email when an email was given (decision 36, verifier round 1 R1-L1): mailAfterCommit().
 */
final class StaffTexts
{
    public const string INVITE = 'staff.invite';

    public const string PHONE_CHANGED_OLD = 'staff.phone_changed_old';

    public const string PHONE_CHANGED_NEW = 'staff.phone_changed_new';

    /** The sign-in address of the admin panel, as the texts give it. */
    public static function signInLink(): string
    {
        return PublicUrl::to('/admin/sign-in');
    }

    /** The staff language (lang.staff_default): `en` or `bn`. */
    public static function staffLocale(): string
    {
        return app(SettingsService::class)->get('lang.staff_default') === 'bn' ? 'bn' : 'en';
    }

    /** @param  array<string, string|int>  $values */
    public static function sendAfterCommit(string $phone, string $key, array $values = []): void
    {
        $locale = self::staffLocale();
        DB::afterCommit(static function () use ($phone, $locale, $key, $values): void {
            $template = NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $locale)->first()
                ?? NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $locale === 'bn' ? 'en' : 'bn')->first();
            if ($template === null) {
                return;
            }
            try {
                app(SmsSender::class)->send($phone, app(TemplateRenderer::class)->render((string) $template->body, $values), $key);
            } catch (SmsUnavailable) {
                // No SMS gateway here: the admin sees the account on the staff page and can reopen the invite later.
            }
        });
    }

    /**
     * The same text by email to the account's own address (users.email), after the save commits: through the Core
     * Notifier's email channel only (its mail log before a real provider; the SMS stays with sendAfterCommit()), in the
     * account's language (users.locale, set from lang.staff_default at invite), its words in NotificationTemplateSeeder::
     * STAFF_MAIL. The Notifier also keeps the in_app row every key has. The address goes into the mail, nowhere else.
     *
     * @param  array<string, string|int>  $values
     */
    public static function mailAfterCommit(User $user, string $key, array $values = []): void
    {
        DB::afterCommit(static function () use ($user, $key, $values): void {
            try {
                app(Notifier::class)->notify($user, $key, $values, channels: [NotifyChannel::Email]);
            } catch (TemplateNotFound) {
                // Not seeded here: the invite stands, the SMS has gone, the admin can reopen the invite later.
            }
        });
    }
}
