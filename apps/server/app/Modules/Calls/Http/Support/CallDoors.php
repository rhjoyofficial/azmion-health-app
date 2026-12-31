<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Support;

use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\Consult;
use LogicException;

/** Which way somebody came to a call: from the page of their person, with a code, or from the desk of the doctor. It knows the addresses. */
enum CallDoors
{
    case Side;
    case Guest;
    case Doctor;
    /** A health worker with the patient beside them: only what the call itself needs. */
    case Helper;

    /** @return array<string, string|null> name => address; null: not for this person */
    public function urls(Consult $consult, CallRole $role, bool $isPatientSide, ?string $helpId = null): array
    {
        $at = $this === self::Helper ? "/hw/sessions/{$helpId}/consults/{$consult->id}/call" : $this->base($consult);
        $isHelper = $this === self::Helper;
        $isDoctor = $this === self::Doctor;
        $only = static fn (bool $may, string $path): ?string => $may ? $at.$path : null;
        $mayInvite = $this === self::Side && ($role === CallRole::Patient || $role === CallRole::Guardian);

        return [
            'token' => $at.'/token',
            'state' => $at.'/state',
            'tried' => $at.'/tried',
            'published' => $at.'/published',
            'leave' => $at.'/leave',
            'numbers' => $at.'/numbers',
            'messages' => $only(! $isHelper, '/messages'),
            'papers' => $only(! $isHelper, '/papers'),
            'ringAnswer' => $only($isPatientSide && ! $isDoctor && ! $isHelper, '/ring/answer'),
            'ringDecline' => $only($isPatientSide && ! $isDoctor && ! $isHelper, '/ring/decline'),
            'invitations' => $only($mayInvite, '/invitations'),
            'start' => $only($isDoctor, '/start'),
            'ring' => $only($isDoctor, '/ring'),
            'end' => $only($isDoctor, '/end'),
            'checklist' => $only($isDoctor, '/checklist'),
            'enough' => $only($isDoctor, '/enough'),
            'callAgain' => $only($isDoctor, '/call-again'),
            'spokenConsent' => $only($isDoctor, '/spoken-consent'),
            'withoutRecording' => $only($isDoctor, '/without-recording'),
            'takeConsentBack' => $only($isDoctor || ($isPatientSide && $this === self::Side), '/consent/take-back'),
            // After the call the doctor writes, or closes without a prescription: in the workspace (plan-WP-19), which asks for its own right.
            'prescription' => $isDoctor ? "/console/consults/{$consult->id}/work" : null,
            // Where the page leads back to. The page behind it asks for its own right.
            'back' => match ($this) {
                self::Side => "/app/people/{$consult->person_id}/bookings/{$consult->booking_id}",
                self::Guest => '/app',
                self::Helper => "/hw/sessions/{$helpId}/bookings/{$consult->booking_id}",
                // A patient of "a doctor now" came from the desk, and there the next one waits.
                self::Doctor => $consult->duty_shift_id === null ? "/console/bookings/{$consult->booking_id}" : '/console/duty',
            },
        ];
    }

    private function base(Consult $consult): string
    {
        return match ($this) {
            self::Side => "/app/people/{$consult->person_id}/consults/{$consult->id}/call",
            self::Guest => "/app/calls/{$consult->id}/call",
            self::Doctor => "/console/consults/{$consult->id}/call",
            self::Helper => throw new LogicException('the way of a helper names their session'),
        };
    }
}
