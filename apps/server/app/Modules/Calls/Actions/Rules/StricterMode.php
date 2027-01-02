<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Rules;

use App\Core\Audit\AuditLogger;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\RecordingModeFor;
use Illuminate\Support\Facades\DB;

/**
 * Asked once, at the first "Start" (plan-WP-16 decision 37): the rules may have changed since the consult was booked. The stricter of the
 * two answers counts, so a patient never gets more recorded than they were told. The caller holds the locked consult.
 */
final class StricterMode
{
    /** The less is recorded, the stricter. */
    private const array ORDER = ['off' => 0, 'audio_only' => 1, 'audio_video' => 2];

    public function __construct(private readonly RecordingModeFor $rules, private readonly AuditLogger $audit) {}

    public function apply(Consult $consult): void
    {
        $booking = DB::table('bookings')->where('id', $consult->booking_id)->first(['speciality_id', 'kind']);
        if ($booking === null || ! is_string($booking->speciality_id)) {
            return;
        }
        $now = $this->rules->consult($booking->speciality_id, (string) $booking->kind, $consult->mode);
        if (self::ORDER[$now['mode']] >= self::ORDER[$consult->recording_mode]) {
            return;
        }
        $before = $consult->recording_mode;
        $consult->forceFill(['recording_mode' => $now['mode'], 'recording_mode_source' => $now['source']])->save();
        $this->audit->audit('consult.recording_mode_changed', $consult, ['recording_mode' => $before], ['recording_mode' => $now['mode']], 'a stricter rule since the booking');
    }
}
