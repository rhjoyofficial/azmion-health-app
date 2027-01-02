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
        return $this->words([$basisPoints])[0];
    }

    /**
     * The words of many lines; the setting is read once, however many there are.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, int>  $basisPoints
     * @return array<TKey, 'high'|'medium'|'low'>
     */
    public function words(array $basisPoints): array
    {
        $bands = $this->settings->json('ai.confidence_bands');

        return array_map(static fn (int $points): string => match (true) {
            $points >= $bands['high'] => 'high',
            $points >= $bands['medium'] => 'medium',
            default => 'low',
        }, $basisPoints);
    }
}
