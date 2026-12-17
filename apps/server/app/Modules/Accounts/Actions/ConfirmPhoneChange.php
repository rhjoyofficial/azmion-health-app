<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\PublicUrl;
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
 * ticket. The two codes are checked TOGETHER (VerifyCode::handleTogether, B-N10): they are spent only when both are
 * right; a wrong one is counted on its own code and named (`errors.old_code` / `errors.new_code`), and the right one
 * beside it stays good, so a typo never forces a new start. When a code can no longer pass (expired, replaced, out
 * of tries) the move is closed: 422 `phone_change_expired`, start again. Only when BOTH codes are right may the
 * answer say the number already has an account (409 `number_taken`; the move is closed then too). Then in one transaction:
 * the ticket is spent, the phone switched, every other device signed out (their tokens die), the request completed,
 * `phone_changed` written, audit; after the commit the notice to the account and the "this was not me" SMS with a
 * single-use freeze link (72 hours) to the OLD number. The link's address is the configured public one (PublicUrl,
 * B-N2), never the host the request named.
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
        // B-N2: the freeze link is built from the configured public address. If that cannot be used, refuse here,
        // before a code is looked at: nothing is spent and the move works once the address is set.
        PublicUrl::base();

        $check = $this->verifyCode->handleTogether($surface, [
            'old_code' => ['phone' => $old, 'purpose' => 'phone_change_old', 'code' => $oldCode],
            'new_code' => ['phone' => $new, 'purpose' => 'phone_change_new', 'code' => $newCode],
        ]);
        if ($check->dead !== []) {
            $this->close($user, $surface, $ticket, $requestId, 'a code expired or ran out of tries');
            throw CodeProblem::phoneChangeExpired();
        }
        if (! $check->passed) {
            throw CodeProblem::codesInvalid($check->wrong);
        }

        $newHash = BlindIndex::of(BlindIndex::PHONE, $new);
        if (User::query()->where('phone_hash', Bytea::literal($newHash))->where('account_kind', $user->account_kind)->exists()) {
            $this->close($user, $surface, $ticket, $requestId, 'the new number already has an account');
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
            // B-N2: its address is the configured one (PublicUrl), never the host this request named.
            return PublicUrl::to('/freeze/'.$this->issue->handle(TicketKind::Freeze, Surface::PatientWeb,
                (string) $request->getAttribute('old_phone_hash'), $user->account_kind, $user->id)->ticket);
        });

        $locale = $user->locale;
        DB::afterCommit(static fn () => self::tellOldNumber($old, $freeze, $locale));
    }

    /**
     * This move can never finish (B-N10): its request is rejected and its ticket spent, committed before the refusal
     * is thrown, so no page or app screen stays open on a move that cannot succeed. A new move starts from the form.
     */
    public function close(User $user, Surface $surface, string $ticket, string $requestId, string $note): void
    {
        DB::transaction(function () use ($user, $surface, $ticket, $requestId, $note): void {
            $request = PhoneChangeRequest::query()->where('id', $requestId)->where('user_id', $user->id)
                ->where('status', 'pending')->lockForUpdate()->first();
            if ($request !== null) {
                $request->forceFill(['status' => 'rejected', 'check_note' => $note])->save();
                $this->audit->audit('phone_change.cancelled', $request, after: ['status' => 'rejected']);
            }
            try {
                $this->tickets->consume($ticket, TicketKind::PhoneChange, $surface, null, $user->id);
            } catch (CodeProblem) {
                // Already expired or spent: nothing left to close.
            }
        });
    }

    /** The "this was not me" SMS to the number that was just replaced (no account holds it any more). */
    private static function tellOldNumber(string $old, string $freezeLink, string $locale): void
    {
        $template = NotificationTemplate::query()->publishedFor('security.phone_change_not_me', NotifyChannel::Sms, $locale)->first()
            ?? NotificationTemplate::query()->publishedFor('security.phone_change_not_me', NotifyChannel::Sms, $locale === 'bn' ? 'en' : 'bn')->first();
        $sms = app(SmsSender::class);
        if ($template === null || ! $sms->available()) {
            return;
        }
        try {
            $sms->send($old, app(TemplateRenderer::class)->render((string) $template->body, ['link' => $freezeLink]), 'security.phone_change_not_me');
        } catch (SmsUnavailable) {
            // No gateway: the account owner still has the in-app notice and the device list.
        }
    }
}
