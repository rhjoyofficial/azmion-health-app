<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;

/**
 * What is recorded of a call now (plan-WP-16 decisions 22, 24 and 37). Nothing before the doctor's "Start", nothing without a yes, and
 * nothing before "Patient agreed" when the yes is given by voice.
 */
final class RecordingWish
{
    public const string OFF = 'off';

    public function __construct(private readonly ConsentHolds $consent, private readonly PracticeLock $door) {}

    /** Does this machine have a recorder? Only a practice machine may do without. */
    public function hasRecorder(): bool
    {
        return ! $this->door->isWithoutRecorder();
    }

    /** @return list<'audio'|'video'> */
    public function kinds(Consult $consult, CallSession $session): array
    {
        if (! $this->hasRecorder() || $session->started_at === null || $session->ended_at !== null || ! in_array($consult->status, ConsultStatus::OPEN, true)) {
            return [];
        }
        if ($session->consent_agreed_at !== null && $session->consent_confirmed_at === null) {
            // The yes by voice is always recorded, also when the talk after it is not: it is the proof.
            return self::ofMode($consult->recording_mode === self::OFF ? 'audio_only' : $consult->recording_mode);
        }
        if (! $this->consent->holds($consult->booking_id, $consult->consent_record_id) || $this->consent->passIsOffered($consult->booking_id)) {
            return [];
        }

        return self::ofMode($consult->recording_mode);
    }

    /** @return list<'audio'|'video'> */
    private static function ofMode(string $mode): array
    {
        return match ($mode) {
            self::OFF => [],
            'audio_only' => ['audio'],
            default => ['audio', 'video'],
        };
    }
}
