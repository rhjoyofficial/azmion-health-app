<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Settings\SettingsService;

/** A word, never a number: nobody can read "73 %" as anything but a promise (plan-WP-20 decision 17). */
final readonly class HowSure
{
    public function __construct(private SettingsService $settings) {}

    /** @return 'high'|'medium'|'low' */
    public function word(int $basisPoints): string
    {
        $bands = $this->settings->json('ai.confidence_bands');

        return match (true) {
            $basisPoints >= $bands['high'] => 'high',
            $basisPoints >= $bands['medium'] => 'medium',
            default => 'low',
        };
    }
}
