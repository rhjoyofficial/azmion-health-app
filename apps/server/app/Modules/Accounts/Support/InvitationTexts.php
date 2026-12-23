<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\Bytea;
use App\Core\Http\RateLimits;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\TemplateRenderer;
use App\Core\Time\Clock;
use App\Core\Ui\BrandTheme;
use App\Core\Ui\UiPreferences;
use App\Core\Ui\UiSettings;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The one SMS an invitee gets (plan-WP-08 decision 14, T13): an invitation waits, sign in with this number. No inviter, no
 * relation, no code. `invite_sms` counts per invitee phone, whoever invites: over it the invitation is silent (no SMS,
 * `sms_sent_at` stays NULL) and is still there at the next sign-in. The budget of the sign-in codes is never touched.
 * An account with that number also gets the in-app notice, with the SMS only, so a silent one stays silent. A switched-off
 * account (CR-28) gets no text, the notice waits in the app for its return, and the inviter sees no difference.
 */
final class InvitationTexts
{
    public const string KEY = 'accounts.invitation_received';

    public function __construct(
        private readonly SmsSender $sms,
        private readonly TemplateRenderer $renderer,
        private readonly UiSettings $settings,
        private readonly Clock $clock,
    ) {}

    public function sendAfterCommit(string $invitationId, string $phone, string $phoneHash): void
    {
        DB::afterCommit(function () use ($invitationId, $phone, $phoneHash): void {
            if (RateLimits::hitPhone('invite_sms', 'per_phone', $phoneHash) !== null) {
                return;
            }
            $account = User::query()->where('phone_hash', Bytea::literal($phoneHash))->where('account_kind', 'patient')->whereIn('status', ['active', 'closed'])->first();
            $locale = $account->locale ?? $this->settings->oneOf('lang.patient_default', 'bn', UiPreferences::LOCALES);
            $template = NotificationTemplate::query()->publishedFor(self::KEY, NotifyChannel::Sms, $locale)->firstOrFail();
            try {
                if ($account?->status === 'closed') {
                    AccountNotices::sendAfterCommit($account, self::KEY);

                    return;
                }
                $this->sms->send($phone, $this->renderer->render((string) $template->body, ['brand' => BrandTheme::for(Request::create('/'))->name($template->locale)]), self::KEY);
                AccountInvitation::query()->whereKey($invitationId)->update(['sms_sent_at' => $this->clock->now()]);
            } catch (SmsUnavailable) {
                // No gateway here: the invitation waits for the next sign-in, as a silent one does.
            } catch (Throwable $e) {
                // The invitation is committed and its code not shown yet: whatever goes wrong with a gateway is reported,
                // and never takes the code from the inviter (review RW8A-SEC, L9).
                report($e);
            }
            if ($account !== null) {
                AccountNotices::sendAfterCommit($account, self::KEY);
            }
        });
    }
}
