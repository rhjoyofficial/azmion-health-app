<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Consent;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\HearConsultConsent;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Room\LookAtRoom;
use App\Modules\Calls\Actions\Room\OpenGate;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\GateReason;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsentTalk;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\RecordingWish;
use Illuminate\Support\Facades\DB;

/**
 * "Confirmed" (plan-WP-16 decision 24): the yes is on the recording. The evidence, its name on the consult and the beginning of the
 * consult are one transaction under the locks of the booking, so there is never a consent on a consult that the clock has cancelled
 * (race C5). When the talk itself is not recorded, the recorder stops now and only the consent is kept.
 */
final class ConfirmSpokenConsent
{
    public function __construct(
        private readonly MayEnter $mayEnter,
        private readonly ConsentHolds $holds,
        private readonly ConsentTalk $talk,
        private readonly HearConsultConsent $consent,
        private readonly ConsultRows $rows,
        private readonly OpenGate $gate,
        private readonly LookAtRoom $look,
        private readonly Clock $clock,
    ) {}

    /** @throws CallProblem no_consent_talk, consent_no_giver, consent_not_heard, consent_text_missing, call_over (409) */
    public function handle(User $doctor, string $consultId): void
    {
        EndCall::assertDoctor($this->mayEnter->assert($doctor, Consult::query()->findOrFail($consultId)));
        $session = DB::transaction(fn (): ?CallSession => $this->confirm($doctor, $consultId), 3);
        if ($session !== null) {
            // What is recorded from now on is what the rule of this consult says.
            $this->look->handle($session->id);
        }
    }

    private function confirm(User $doctor, string $consultId): ?CallSession
    {
        $consult = $this->rows->lockWithBooking($consultId);
        EndCall::assertDoctor($this->mayEnter->assert($doctor, $consult));
        $session = $this->rows->openSession($consultId);
        $now = $this->clock->now();
        if ($session?->consent_confirmed_at !== null) {
            // Pressed twice.
            return null;
        }
        if ($session === null || ! ConsentTalk::runs($session) || $session->consent_agreed_at === null || $session->consent_until?->greaterThan($now) !== true
            || $consult->status !== ConsultStatus::Waiting->value || $consult->doctor_id === null || $this->holds->passIsOffered($consult->booking_id)) {
            throw new CallProblem('no_consent_talk');
        }
        $there = $this->rows->participants($session->id)->where('connected', true);
        $giver = $this->talk->giver($consult, $there) ?? throw new CallProblem('consent_no_giver');
        $from = $this->talk->heardFrom($session, $consult, $there) ?? throw new CallProblem('consent_not_heard');
        try {
            $record = $this->consent->given($giver, $consult->person_id, $consult->id, $consult->doctor_id, $from);
        } catch (AccountsProblem $problem) {
            throw new CallProblem($problem->problem === 'consent_text_missing' ? $problem->problem : 'no_consent_talk');
        }
        $consult->setAttribute('consent_record_id', $record->id)->syncOriginalAttribute('consent_record_id');
        $session->forceFill(['consent_confirmed_at' => $now])->save();
        $isKept = $consult->recording_mode !== RecordingWish::OFF;
        if (! $isKept) {
            Recording::query()->where('consult_id', $consult->id)->update(['keep_from_ms' => $from, 'updated_at' => $now]);
        }
        if (! $this->gate->begin($session, $consult, $isKept ? GateReason::Recording : GateReason::ModeOff)) {
            throw CallProblem::over();
        }

        return $session;
    }
}
