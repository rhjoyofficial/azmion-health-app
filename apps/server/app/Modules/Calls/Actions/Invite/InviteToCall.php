<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Invite;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\RateLimits;
use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\Invitations;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\MayInvite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Invites a number into one consult (plan-WP-16 decision 6). The code of six digits goes by SMS to the account with exactly this number;
 * here stands its hash alone. A number without an account gets a row all the same and the answer is the same one: nobody learns by it
 * who has an account.
 *
 * A number that is asked again gets a new code, and the old one is dead. Under the lock of the consult: two of these at the same moment
 * leave one invitation.
 */
final class InviteToCall
{
    public const string NOTICE = 'call.invited';

    public function __construct(
        private readonly MayEnter $mayEnter,
        private readonly ConsultRows $rows,
        private readonly Invitations $invitations,
        private readonly Notifier $notifier,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $phone  E.164
     *
     * @throws CallProblem
     */
    public function handle(User $actor, string $consultId, string $phone): void
    {
        // Counted for every number alike, before anybody looks whether it has an account: so this answer says nothing about one either.
        if (RateLimits::hitPhone('otp_send', 'per_phone', $actor->id, 'call_inviter') !== null) {
            throw new CallProblem('invite_too_often', 429, 'phone');
        }
        $hash = BlindIndex::of(BlindIndex::PHONE, $phone);
        DB::transaction(function () use ($actor, $consultId, $phone, $hash): void {
            $consult = $this->rows->lock($consultId);
            MayInvite::assert($this->mayEnter->assert($actor, $consult));
            if (! in_array($consult->status, ConsultStatus::OPEN, true)) {
                throw CallProblem::over();
            }
            if ($actor->phone_hash !== null && hash_equals($actor->phone_hash, $hash)) {
                throw new CallProblem('invite_self', 422, 'phone');
            }

            $now = $this->clock->now();
            $live = CallInvite::query()->where('consult_id', $consult->id)->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->get();
            $before = $live->first(fn (CallInvite $one): bool => $one->phone_hash !== null && hash_equals($one->phone_hash, $hash));
            if ($before?->accepted_at !== null) {
                return;
            }
            $others = $live->filter(fn (CallInvite $one): bool => $one->id !== $before?->id && $this->invitations->state($one) !== 'expired');
            // The doctor and the patient have their places.
            if ($others->count() >= max(1, $this->settings->int('calls.max_people') - 2)) {
                throw new CallProblem('invite_too_many');
            }
            $before?->forceFill(['revoked_at' => $now])->save();

            $code = InviteCodeMac::newCode();
            $id = (string) Str::uuid7($now);
            $minutes = $this->settings->int('calls.invite_code.expiry_minutes');
            $invite = (new CallInvite)->forceFill([
                'id' => $id, 'consult_id' => $consult->id, 'invited_by' => $actor->id, 'phone_hash' => $hash, 'phone_last3' => substr($phone, -3),
                'code_hash' => InviteCodeMac::of($id, $code), 'expires_at' => $now->addMinutes($minutes), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $invite->save();
            $this->audit->audit('call.invited', $invite, after: ['consult_id' => $consult->id]);
            $this->tell($invite, $hash, $code, $minutes);
        }, 3);
    }

    /**
     * The code stands in the SMS alone, never in the notice of the app. As many texts to one number as codes for its sign-in, counted
     * apart from those: nobody loses a sign-in by an invitation. The number is counted here, whoever invites; the one who invites in handle().
     * A number that has had enough gets no text, and nobody is told.
     */
    private function tell(CallInvite $invite, string $hash, #[SensitiveParameter] string $code, int $minutes): void
    {
        $account = User::query()->where('phone_hash', Bytea::literal($hash))->where('account_kind', 'patient')->where('status', 'active')->first();
        if ($account === null || RateLimits::hitPhone('otp_send', 'per_phone', $hash, 'call_invite') !== null) {
            return;
        }
        BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($account, self::NOTICE, ['code' => $code, 'minutes' => $minutes],
            new NotificationLink('call_invite', $invite->id), once: implode(':', [self::NOTICE, $invite->id, 'asked', $account->id]),
            validUntil: $invite->expires_at, about: new MessageAbout('call_invite', $invite->id)));
    }
}
