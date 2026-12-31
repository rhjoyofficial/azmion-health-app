<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Rules;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Support\SensitiveAction;
use App\Modules\Calls\Models\RecordingModeRule;
use App\Modules\Calls\Support\CallProblem;
use Illuminate\Support\Facades\DB;

/**
 * How the calls of a speciality, of a kind of consult or of both are recorded from now on (CR-10, plan-WP-16 decision 37). A rule is never
 * overwritten: the old one ends and stays, with who set it and why. Consults that are open keep what they began with, unless the rule is
 * stricter (StricterMode).
 */
final class SetRecordingRule
{
    public function __construct(private readonly SensitiveAction $sensitive, private readonly AuditLogger $audit) {}

    /** @param  'off'|'audio_only'|'audio_video'  $mode */
    public function set(User $staff, ?string $specialityId, ?string $bookingKind, string $mode, string $reason): RecordingModeRule
    {
        $this->sensitive->check($staff);

        return DB::transaction(function () use ($staff, $specialityId, $bookingKind, $mode, $reason): RecordingModeRule {
            $old = $this->active($specialityId, $bookingKind);
            if ($old?->mode === $mode) {
                throw new CallProblem('rule_the_same', 409, 'mode');
            }
            if ($old !== null) {
                $old->forceFill(['is_active' => false])->save();
            }
            $new = RecordingModeRule::query()->create([
                'speciality_id' => $specialityId, 'booking_kind' => $bookingKind, 'mode' => $mode, 'reason' => $reason, 'set_by' => $staff->id, 'is_active' => true,
            ]);
            $this->audit->audit('recording_rule.set', $new, $old === null ? [] : ['mode' => $old->mode], ['mode' => $mode, 'speciality_id' => $specialityId, 'booking_kind' => $bookingKind], $reason);

            return $new;
        }, 3);
    }

    /** The calls of this speciality or kind are recorded like all others again. */
    public function end(User $staff, string $ruleId, string $reason): void
    {
        $this->sensitive->check($staff);
        DB::transaction(function () use ($ruleId, $reason): void {
            $rule = RecordingModeRule::query()->whereKey($ruleId)->lockForUpdate()->firstOrFail();
            if (! $rule->is_active) {
                return;
            }
            $rule->forceFill(['is_active' => false])->save();
            $this->audit->audit('recording_rule.ended', $rule, ['mode' => $rule->mode], ['is_active' => false], $reason);
        }, 3);
    }

    /** Two of the office at once wait for each other here, also when there is no row yet. */
    private function active(?string $specialityId, ?string $bookingKind): ?RecordingModeRule
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["recording_rule:{$specialityId}:{$bookingKind}"]);

        return RecordingModeRule::query()->where('is_active', true)->where('speciality_id', $specialityId)->where('booking_kind', $bookingKind)->lockForUpdate()->first();
    }
}
