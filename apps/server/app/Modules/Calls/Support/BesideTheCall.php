<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * When the lines and the papers beside a call may be read and written (plan-WP-16 decision 19): from `calls.chat_before_minutes` before
 * the start until the consult is closed. After that they are only read, and by a guest not even that: they were asked into one call. For a
 * guest it is over `calls.guest_read_after_minutes` after the end already, because nobody may ever close the consult. A guest also sees only what was sent since their own yes (since()).
 *
 * Who asks is somebody MayEnter let in. One thing more counts for the doctor: a consult that was passed on shows the next doctor nothing
 * before the patient has said yes to them (plan-WP-19 decision 16). And neither a doctor nor a guest reads anything once the account of
 * the patient is switched off, removed or erased (plan-WP-18 decision 63); the own side does not get past MayEnter then.
 */
final class BesideTheCall
{
    public function __construct(
        private readonly CallBooking $bookings,
        private readonly ConsentHolds $consent,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    public function mayRead(Consult $consult, CallRole $role): bool
    {
        // What patient and doctor write and send each other is not for whoever helps with the phone (plan-WP-24 decision 23).
        if ($role === CallRole::HealthWorker) {
            return false;
        }
        if (($role === CallRole::Doctor || $role->isGuest())
            && ! DB::table('persons as p')->where('p.id', $consult->person_id)->whereRaw(SwitchedOff::openSql('p'))->exists()) {
            return false;
        }
        if ($role->isGuest()) {
            return $this->isTime($consult) && ($consult->ended_at === null
                || $this->clock->now()->lessThan($consult->ended_at->addMinutes($this->settings->int('calls.guest_read_after_minutes'))));
        }
        if ($role !== CallRole::Doctor || $this->consent->holds($consult->booking_id, $consult->consent_record_id)) {
            return true;
        }

        // Somebody of the family booked for the patient, and the yes is given by voice in the call: they may write before it. Not after a
        // pass, and not beside a health worker (ConsentHolds).
        return $this->bookings->facts($consult->booking_id)->actingFor && $this->consent->forId($consult->booking_id);
    }

    public function isOpen(Consult $consult, CallRole $role): bool
    {
        return $this->isTime($consult) && $this->mayRead($consult, $role);
    }

    /**
     * From when on this reader sees what was sent: a guest since they took the invitation, everybody else from the first line (null).
     *
     * @throws NotFoundHttpException the invitation was taken back in this moment
     */
    public function since(User $reader, Consult $consult, CallRole $role): ?CarbonImmutable
    {
        if (! $role->isGuest()) {
            return null;
        }
        $invite = CallInvite::query()->where('consult_id', $consult->id)->where('invited_user_id', $reader->id)
            ->whereNotNull('accepted_at')->whereNull('revoked_at')->first(['id', 'accepted_at']);

        return $invite->accepted_at ?? throw new NotFoundHttpException;
    }

    private function isTime(Consult $consult): bool
    {
        if (! in_array($consult->status, [...ConsultStatus::OPEN, ConsultStatus::Ended->value], true)) {
            return false;
        }
        // "A doctor now" without a doctor yet: nobody would read it.
        $from = $this->bookings->facts($consult->booking_id)->from;

        return $from !== null && $this->clock->now()->greaterThanOrEqualTo($from->subMinutes($this->settings->int('calls.chat_before_minutes')));
    }

    /** @throws CallProblem */
    public function assertOpen(Consult $consult, CallRole $role): void
    {
        if (! $this->isOpen($consult, $role)) {
            throw new CallProblem('chat_closed');
        }
    }
}
