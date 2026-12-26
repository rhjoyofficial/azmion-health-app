<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Accounts\Support\CurrentConsent;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\RecordingModeFor;

/**
 * Opens the consult of a new booking (plan-WP-12 decision 26). The row belongs to Calls and is written here only, inside the
 * transaction that writes the booking. How it is recorded and whether the AI may listen are copied as they are now; WP-16 asks
 * both again when the call starts. $doctorId is null for an instant booking nobody has taken yet. $consent: whoever has just asked
 * for the consent of this person hands the answer on; null asks.
 */
final class OpenConsult
{
    /** What handle() reads, for SettingsService::readAhead(). */
    public const array SETTINGS = ['recordings.default_mode'];

    public function __construct(private readonly RecordingModeFor $recording, private readonly AiListeningStatus $listening) {}

    public function handle(
        string $bookingId,
        string $personId,
        ?string $doctorId,
        string $specialityId,
        string $bookingKind,
        string $mode,
        string $label,
        ?string $assistedByUserId = null,
        ?CurrentConsent $consent = null,
    ): string {
        $consent?->assertOf($personId);
        $recording = $this->recording->consult($specialityId, $bookingKind, $mode);

        return Consult::query()->create([
            'booking_id' => $bookingId,
            'person_id' => $personId,
            'doctor_id' => $doctorId,
            'mode' => $mode,
            'label' => $label,
            'assisted_by_user_id' => $assistedByUserId,
            'status' => 'pending_payment',
            'recording_mode' => $recording['mode'],
            'recording_mode_source' => $recording['source'],
            'ai_listening_allowed' => $this->listening->allowed($personId, $consent),
        ])->id;
    }
}
