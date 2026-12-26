<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Calls\Models\RecordingModeRule;

/**
 * How a new consult is recorded (FR-CALL-09, CR-10, plan-WP-12 decision 26): the rule for the speciality and the kind, else for
 * the speciality, else for the kind, else the setting `recordings.default_mode`. An audio consult is audio only, whatever the
 * rules say (consults_audio_consult_check). The answer is copied onto the consult; WP-16 asks again when the call starts.
 */
final class RecordingModeFor
{
    public function __construct(private readonly SettingsService $settings) {}

    /** @return array{mode: string, source: string} the values of `consults.recording_mode` and `recording_mode_source` */
    public function consult(string $specialityId, string $bookingKind, string $mode): array
    {
        if ($mode === 'audio') {
            return ['mode' => 'audio_only', 'source' => 'audio_consult'];
        }
        $rules = RecordingModeRule::query()->where('is_active', true)
            ->where(fn ($query) => $query->where('speciality_id', $specialityId)->orWhereNull('speciality_id'))
            ->where(fn ($query) => $query->where('booking_kind', $bookingKind)->orWhereNull('booking_kind'))
            ->get(['speciality_id', 'booking_kind', 'mode']);
        // The most exact rule wins; a speciality says more than a kind.
        $rule = $rules->sortByDesc(fn (RecordingModeRule $rule): int => ($rule->speciality_id === null ? 0 : 2) + ($rule->booking_kind === null ? 0 : 1))->first();

        return match (true) {
            $rule === null || ($rule->speciality_id === null && $rule->booking_kind === null) => ['mode' => $this->settings->enum('recordings.default_mode'), 'source' => 'default'],
            $rule->speciality_id === null => ['mode' => $rule->mode, 'source' => 'rule_kind'],
            $rule->booking_kind === null => ['mode' => $rule->mode, 'source' => 'rule_speciality'],
            default => ['mode' => $rule->mode, 'source' => 'rule_speciality_kind'],
        };
    }
}
