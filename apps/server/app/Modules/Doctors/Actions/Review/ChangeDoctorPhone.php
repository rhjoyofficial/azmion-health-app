<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\PublicUrl;
use App\Core\Http\StaleWrite;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\TemplateRenderer;
use App\Core\Phone\BdPhone;
use App\Models\User;
use App\Modules\Doctors\Enums\RecoveryStep;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\RecoveryPairRule;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\RecordSecurityEvent;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The sign-in number of a doctor after a lost SIM (plan-WP-11 decision 50): the number changes and nothing else. The PIN, the
 * authenticator and the recovery codes stay, so a number somebody talked an admin into opens nothing by itself. Every device
 * is signed out. The new number gets a text, the old one the link that locks the account when it was not the doctor.
 */
final class ChangeDoctorPhone
{
    private const string OLD_NUMBER_TEXT = 'security.phone_change_not_me';

    public function __construct(
        private readonly ReviewGuard $guard,
        private readonly RecoveryPairRule $pair,
        private readonly ConsumeTicket $tickets,
        private readonly DeviceSessionRevoker $devices,
        private readonly RecordSecurityEvent $events,
        private readonly IssueTicket $issue,
    ) {}

    /**
     * @param  string|null  $expected  RecoveryPairRule::version of this step, as the page showed it
     * @return bool whether another admin reset the PIN just before
     *
     * @throws DoctorProblem|StaleWrite|AuthProblem|AuthorizationException|ModelNotFoundException
     */
    public function handle(User $actor, string $doctorId, string $phone, string $reason, ?string $expected): bool
    {
        $this->guard->check($actor, RecoveryStep::Phone->key());
        $reason = ReviewGuard::reason($reason);
        $new = BdPhone::tryParse($phone) ?? throw self::refuse('phone_wrong', 422);
        // Without a public address there is no link for the old number: refused before anything is written.
        PublicUrl::base();

        try {
            return DB::transaction(function () use ($actor, $doctorId, $new, $reason, $expected): bool {
                [$doctor, $isPaired] = $this->pair->open($actor, $doctorId, RecoveryStep::Phone, $expected);
                $account = User::query()->findOrFail($doctor->user_id);
                $old = $account->phone_enc;
                $this->move($actor, $account, $new);
                $this->pair->close($actor, $doctor, RecoveryStep::Phone, $isPaired, $reason, [
                    'old_phone_masked' => $old === null ? null : BdPhone::mask($old), 'new_phone_masked' => BdPhone::mask($new),
                ]);
                if ($old !== null) {
                    $this->tellOldNumber($account, $old);
                }

                return $isPaired;
            }, 3);
        } catch (UniqueConstraintViolationException $taken) {
            // Somebody signed up with the number between the look and the write.
            throw str_contains($taken->getMessage(), 'users_phone_hash_kind_unique') ? self::refuse('phone_in_use', 409) : $taken;
        }
    }

    private function move(User $actor, User $account, string $new): void
    {
        $hash = BlindIndex::of(BlindIndex::PHONE, $new);
        $holders = DB::table('users')->where('phone_hash', Bytea::literal($hash));
        if ((clone $holders)->where('id', $account->id)->exists()) {
            throw self::refuse('phone_same', 422);
        }
        if ((clone $holders)->where('id', $actor->id)->exists()) {
            throw self::refuse('phone_own', 422);
        }
        if ((clone $holders)->where('account_kind', $account->account_kind)->exists()) {
            throw self::refuse('phone_in_use', 409);
        }

        $account->forceFill(['phone_enc' => $new, 'phone_hash' => $hash])->save();
        $this->tickets->voidAll($account->id);
        $this->devices->revokeAll($account->id, revokedBy: $actor->id);
        $this->events->handle($account, 'phone_changed', 'security.phone_changed');
    }

    /** The single-use link to lock the account, to the number that was just replaced, in the language of the doctor. */
    private function tellOldNumber(User $account, string $old): void
    {
        $link = PublicUrl::to('/freeze/'.$this->issue->handle(TicketKind::Freeze, Surface::PatientWeb,
            BlindIndex::of(BlindIndex::PHONE, $old), $account->account_kind, $account->id)->ticket);
        $locales = $account->locale === 'en' ? ['en', 'bn'] : ['bn', 'en'];

        DB::afterCommit(static function () use ($old, $link, $locales): void {
            $sms = app(SmsSender::class);
            $template = NotificationTemplate::query()->publishedFor(self::OLD_NUMBER_TEXT, NotifyChannel::Sms, $locales[0])->first()
                ?? NotificationTemplate::query()->publishedFor(self::OLD_NUMBER_TEXT, NotifyChannel::Sms, $locales[1])->first();
            if ($template === null || ! $sms->available()) {
                return;
            }
            try {
                $sms->send($old, app(TemplateRenderer::class)->render((string) $template->body, ['link' => $link]), self::OLD_NUMBER_TEXT);
            } catch (SmsUnavailable) {
                // No gateway: the change stands, the doctor still has the notice in the app.
            }
        });
    }

    private static function refuse(string $problem, int $status): DoctorProblem
    {
        return new DoctorProblem($problem, $status, 'phone', 'doctors_admin');
    }
}
