<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\TemplateRenderer;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\RecordSecurityEvent;
use App\Modules\Foundation\Actions\SignOutOtherDevices;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Support\Facades\DB;

/**
 * Phone move, confirm (FL-38 steps 3 and 4, plan-WP-07 decision 38, R2, R12): both codes on one `phone_change`
 * ticket. Each code is checked by VerifyCode (wrong ones counted and committed first). Only when the NEW number's
 * code is right may the answer say the number already has an account (409 `number_taken`). Then in one transaction:
 * the ticket is spent, the phone switched, every other device signed out (their tokens die), the request completed,
 * `phone_changed` written, audit; after the commit the notice to the account and the "this was not me" SMS with a
 * single-use freeze link (72 hours) to the OLD number.
 */
final class ConfirmPhoneChange
{
    public function __construct(
        private readonly ConsumeTicket $tickets,
        private readonly VerifyCode $verifyCode,
        private readonly IssueTicket $issue,
        private readonly SignOutOtherDevices $signOutOthers,
        private readonly RecordSecurityEvent $events,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws CodeProblem|AuthProblem */
    public function handle(User $user, Surface $surface, string $ticket, string $requestId, string $oldCode, string $newCode, ?string $keepDeviceSessionId): void
    {
        $row = $this->tickets->find($ticket, TicketKind::PhoneChange, $surface, null, $user->id);
        $state = $row->getAttribute('state_enc');
        if (! is_array($state) || ($state['request_id'] ?? null) !== $requestId || ! is_string($state['new'] ?? null)) {
            throw CodeProblem::ticketInvalid();
        }
        $old = (string) $user->phone_enc;
        $new = $state['new'];

        foreach ([['phone_change_old', $old, $oldCode], ['phone_change_new', $new, $newCode]] as [$purpose, $phone, $code]) {
            $check = $this->verifyCode->handle($phone, $purpose, $surface, $code);
            if (! $check->passed) {
                throw $check->problem();
            }
        }

        $newHash = BlindIndex::of(BlindIndex::PHONE, $new);
        if (User::query()->where('phone_hash', Bytea::literal($newHash))->where('account_kind', $user->account_kind)->exists()) {
            throw new AuthProblem('number_taken', 409);
        }

        $freeze = DB::transaction(function () use ($user, $surface, $ticket, $requestId, $new, $newHash, $keepDeviceSessionId): string {
            $this->tickets->consume($ticket, TicketKind::PhoneChange, $surface, null, $user->id);
            $now = $this->clock->now();
            $request = PhoneChangeRequest::query()->where('id', $requestId)->where('user_id', $user->id)
                ->where('status', 'pending')->lockForUpdate()->first() ?? throw CodeProblem::ticketInvalid();

            $user->forceFill(['phone_enc' => $new, 'phone_hash' => $newHash])->save();
            $request->forceFill(['status' => 'completed', 'completed_at' => $now])->save();
            $this->signOutOthers->handle($user, $keepDeviceSessionId);
            $this->events->handle($user, 'phone_changed', 'security.phone_changed');
            $this->audit->audit('phone_change.completed', $request, after: ['status' => 'completed']);

            // R12: the freeze link is a public-website ticket of its own kind (72 h, single use), whatever the surface.
            return $this->issue->handle(TicketKind::Freeze, Surface::PatientWeb, (string) $request->getAttribute('old_phone_hash'),
                $user->account_kind, $user->id)->ticket;
        });

        $locale = $user->locale;
        DB::afterCommit(static fn () => self::tellOldNumber($old, $freeze, $locale));
    }

    /** The "this was not me" SMS to the number that was just replaced (no account holds it any more). */
    private static function tellOldNumber(string $old, string $freezeToken, string $locale): void
    {
        $template = NotificationTemplate::query()->publishedFor('security.phone_change_not_me', NotifyChannel::Sms, $locale)->first()
            ?? NotificationTemplate::query()->publishedFor('security.phone_change_not_me', NotifyChannel::Sms, $locale === 'bn' ? 'en' : 'bn')->first();
        $sms = app(SmsSender::class);
        if ($template === null || ! $sms->available()) {
            return;
        }
        try {
            $sms->send($old, app(TemplateRenderer::class)->render((string) $template->body, ['link' => url('/freeze/'.$freezeToken)]), 'security.phone_change_not_me');
        } catch (SmsUnavailable) {
            // No gateway: the account owner still has the in-app notice and the device list.
        }
    }
}
