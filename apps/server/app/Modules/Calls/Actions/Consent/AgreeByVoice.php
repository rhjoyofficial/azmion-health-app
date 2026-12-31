<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Consent;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Room\LookAtRoom;
use App\Modules\Calls\Events\ConsultMoved;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsentTalk;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\StorageRoom;
use Illuminate\Support\Facades\DB;

/**
 * "Patient agreed" (plan-WP-16 decision 24): the patient may be recorded now, so the recorder begins, and a clock of
 * `calls.spoken_consent_seconds` runs in which the doctor asks once more on the recording.
 */
final class AgreeByVoice
{
    public function __construct(
        private readonly MayEnter $mayEnter,
        private readonly ConsentHolds $consent,
        private readonly ConsentTalk $talk,
        private readonly ConsultRows $rows,
        private readonly StorageRoom $room,
        private readonly LookAtRoom $look,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @throws CallProblem no_consent_talk, consent_no_giver, recorder_not_ready (409), call_service_unavailable (503) */
    public function handle(User $doctor, string $consultId): void
    {
        EndCall::assertDoctor($this->mayEnter->assert($doctor, Consult::query()->findOrFail($consultId)));
        $hasRoom = $this->room->isEnough();
        $sessionId = DB::transaction(function () use ($doctor, $consultId, $hasRoom): string {
            $consult = $this->rows->lock($consultId);
            EndCall::assertDoctor($this->mayEnter->assert($doctor, $consult));
            $session = $this->rows->openSession($consultId);
            $now = $this->clock->now();
            if ($session === null || ! ConsentTalk::runs($session) || $session->consent_until?->greaterThan($now) !== true
                || $this->consent->holds($consult->booking_id, $consult->consent_record_id)) {
                throw new CallProblem('no_consent_talk');
            }
            if ($session->consent_agreed_at !== null) {
                // Pressed twice: the clock of the first time goes on.
                return $session->id;
            }
            if ($this->talk->giver($consult, $this->rows->participants($session->id)->where('connected', true)) === null) {
                throw new CallProblem('consent_no_giver');
            }
            if (! $hasRoom) {
                // Without a recording there is no proof, so this way is shut until there is room.
                throw new CallProblem('recorder_not_ready');
            }
            $session->forceFill(['consent_agreed_at' => $now, 'consent_until' => $now->addSeconds($this->settings->int('calls.spoken_consent_seconds'))])->save();
            $this->audit->audit('call.consent_agreed', $session);
            ConsultMoved::after($consult);

            return $session->id;
        }, 3);
        if (! $this->look->handle($sessionId)) {
            throw CallProblem::away();
        }
    }
}
