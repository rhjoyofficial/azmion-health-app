<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Events\ConsultRing;
use App\Modules\Calls\Models\CallRing;
use App\Modules\Calls\Models\Consult;
use Illuminate\Support\Facades\DB;

/**
 * "Your doctor is calling" (plan-WP-16 decision 16 and Interfaces, WP-15): one row in `call_rings` for each ring, the bell on the open
 * page at once, and one notice, whose SMS leaves after `calls.sms_fallback_seconds` only while the doctor still waits. A person in the
 * room is not rung.
 */
final class RingPatient
{
    public function __construct(
        private readonly MayEnter $mayEnter,
        private readonly ConsultRows $rows,
        private readonly Sides $sides,
        private readonly CallNotices $notices,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** Rings when nobody of the patient's side is in the room; false when somebody is, or it rings already. */
    public function ifMissing(string $consultId, User $doctor): bool
    {
        $ring = DB::transaction(function () use ($consultId, $doctor): ?CallRing {
            $consult = $this->rows->lock($consultId);
            // On the locked row: only the doctor of this moment rings.
            EndCall::assertDoctor($this->mayEnter->assert($doctor, $consult));
            $session = $this->rows->openSession($consultId);
            if ($session === null || $this->sides->patient($this->rows->participants($session->id)->where('connected', true), $consult)->isNotEmpty()) {
                return null;
            }
            // A bell that nobody has ended yet although its time is over (the job comes every minute) makes room for this one.
            $now = $this->clock->now();
            CallRing::query()->where('call_session_id', $session->id)->whereNull('ended_at')
                ->where('rung_at', '<=', $now->subSeconds($this->settings->int('calls.ring_seconds')))->update(['ended_at' => $now, 'updated_at' => $now]);
            if (CallRing::query()->where('call_session_id', $session->id)->whereNull('ended_at')->exists()) {
                return null;
            }

            return CallRing::query()->create(['call_session_id' => $session->id, 'rung_by' => $doctor->id, 'rung_at' => $now]);
        }, 3);
        if ($ring === null) {
            return false;
        }
        $consult = Consult::query()->findOrFail($consultId);
        ConsultRing::dispatch($consultId, $ring->id);
        $this->notices->ringing($consult, $ring);

        return true;
    }
}
