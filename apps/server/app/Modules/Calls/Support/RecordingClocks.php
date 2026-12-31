<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** How long a recording is kept, counted from the end of the call (plan-WP-16 decision 29, BR-07). */
final class RecordingClocks
{
    public static function soundUntil(SettingsService $settings, CarbonImmutable $end): CarbonImmutable
    {
        return $end->addYears($settings->int('retention.recordings.years'));
    }

    /** The picture may go earlier than the sound, never later. */
    public static function pictureUntil(SettingsService $settings, CarbonImmutable $end): CarbonImmutable
    {
        return $end->addYears(min($settings->int('retention.recordings.years'), $settings->int('retention.recordings_video.years')));
    }

    public static function patientUntil(SettingsService $settings, CarbonImmutable $end): CarbonImmutable
    {
        return $end->addDays($settings->int('recordings.patient_replay_days'));
    }
}
