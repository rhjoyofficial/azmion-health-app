<?php

declare(strict_types=1);

namespace App\Core\Settings;

/**
 * Settings of spec/08 that no code reads yet. They keep their row, and they stand on no page of the office: a switch that says "saved"
 * and changes nothing is a lie (plan-WP-26 decision 4). Whoever builds the part that reads one takes it out of this list;
 * SettingsOnThePageTest fails until that is done, and also when a setting on the page is read by nobody.
 */
final class SettingsWithoutEffect
{
    public const array KEYS = [
        // Every doctor says for each of their times whether it is video or sound.
        'consult.types',
        // The patient gets everything back and we carry the fee; the specification knows no other way.
        'payments.gateway_fee_on_refund',
        // No clock runs for the first answer of support; complaints have one of their own.
        'support.first_reply_hours',
        // Push messages come with the phone apps, and the second version of their interface is far away.
        'notifications.lock_screen_detail', 'api.v1_sunset_days',
        // The AI that listens while the call runs, and the one that reads pictures of papers, are not built.
        'doctor.live_transcript', 'doctor.live_prompts', 'ai.prompt_min_gap_seconds', 'ai.live_batch_ms', 'ai.adapter.stt_live', 'ai.adapter.ocr', 'vault.ocr',
    ];

    public static function has(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }
}
