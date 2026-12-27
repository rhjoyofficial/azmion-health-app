<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\Bytea;
use App\Core\Http\RateLimits;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\MessageState;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\SmsTexts;
use App\Core\Ui\UiPreferences;
use App\Core\Ui\UiSettings;
use App\Models\User;
use App\Modules\Accounts\Jobs\NoteInvitationTextedJob;
use App\Modules\Accounts\Models\AccountInvitation;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one SMS an invitee gets (plan-WP-08 decision 14, T13): an invitation waits, sign in with this number. No inviter, no
 * relation, no code. `invite_sms` counts per invitee phone, whoever invites: over it the invitation is silent (no SMS,
 * `sms_sent_at` stays NULL) and is still there at the next sign-in. The budget of the sign-in codes is never touched.
 * An account with that number also gets the in-app notice, with the SMS only, so a silent one stays silent. A switched-off
 * account (CR-28) gets no text, the notice waits in the app for its return, and the inviter sees no difference.
 *
 * The text is a row of the transaction of the invitation (plan-WP-15). Whatever goes wrong with it is reported and never takes
 * the invitation, or its code, from the inviter (review RW8A-SEC, L9).
 */
final class InvitationTexts
{
    public const string KEY = 'accounts.invitation_received';

    public const string STOPPED = 'accounts.invitation_stopped';

    public function __construct(
        private readonly Outbox $outbox,
        private readonly SmsTexts $texts,
        private readonly UiSettings $settings,
    ) {}

    public function sendAfterCommit(string $invitationId, string $phone, string $phoneHash): void
    {
        if (! RateLimits::phoneHasRoom('invite_sms', 'per_phone', $phoneHash)) {
            return;
        }
        // Counted when it stands: a transaction that runs a second time would else find its own first run and stay silent. Two
        // invitations of the same moment can make it one text more.
        DB::afterCommit(fn () => RateLimits::hitPhone('invite_sms', 'per_phone', $phoneHash));
        $account = User::query()->where('phone_hash', Bytea::literal($phoneHash))->where('account_kind', 'patient')->whereIn('status', ['active', 'closed'])->first();
        if ($account?->status !== 'closed') {
            $this->write(self::KEY, $account->locale ?? $this->settings->oneOf('lang.patient_default', 'bn', UiPreferences::LOCALES),
                fn (string $body, int $version): OutgoingSms => OutgoingSms::toNumber($phone, self::KEY, $body, Pot::Normal, $account?->id,
                    about: new MessageAbout('invitation', $invitationId), once: self::KEY.':'.$invitationId, templateVersion: $version));
            DB::afterCommit(fn () => rescue(fn () => NoteInvitationTextedJob::dispatch($invitationId)));
        }
        if ($account !== null) {
            AccountNotices::sendAfterCommit($account, self::KEY);
        }
    }

    /**
     * One more text to whoever had the first, or may have had it: the invitation was stopped. It names nobody. An invitation keeps
     * its number only as a blind index, which cannot be read back, so this text goes to the account with that number; a number
     * without an account gets none. It needs no limit of its own: at most one follows each text that `invite_sms` let through.
     * A first text that has not left yet is not sent any more (OpenInvitationText).
     */
    public function stoppedAfterCommit(string $invitationId): void
    {
        $first = $this->outbox->lastAbout(new MessageAbout('invitation', $invitationId), templateKey: self::KEY);
        $state = $first === null ? null : MessageState::from($first->status);
        if ($state === null || ! ($state->handedOver() || $state === MessageState::Sending || $state === MessageState::Unknown)) {
            return;
        }
        $account = User::query()->where('account_kind', 'patient')->where('status', 'active')
            ->whereIn('phone_hash', AccountInvitation::query()->whereKey($invitationId)->select('phone_hash'))->first();
        if ($account !== null) {
            $this->write(self::STOPPED, $account->locale, fn (string $body, int $version): OutgoingSms => OutgoingSms::toLogin($account->id, self::STOPPED, $body, Pot::Normal, templateVersion: $version));
        }
    }

    /** @param  callable(string, int): OutgoingSms  $sms  the words and their version */
    private function write(string $key, ?string $locale, callable $sms): void
    {
        // A transaction of its own inside that of the caller, so an error here ends only this text.
        rescue(fn () => DB::transaction(function () use ($key, $locale, $sms): void {
            $text = $this->texts->of($key, $locale) ?? throw new LogicException("no published text for {$key}");
            $this->outbox->sms($sms($text->body, $text->version));
        }));
    }
}
