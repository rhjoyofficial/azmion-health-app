<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Core\Settings\SettingsService;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * How often one login may ask (`rate_limits.ai_helper`: for an hour and for a day). Counted here and not on the route, because a route
 * would answer "too often" to somebody who writes "I cannot breathe" (plan-WP-21 decision 4).
 */
final readonly class HelperLimit
{
    private const array SECONDS = ['hour' => 3600, 'day' => 86400];

    public function __construct(private SettingsService $settings) {}

    /**
     * Counts one more.
     *
     * @return int|null the seconds to wait; null: go on
     */
    public function wait(User $user): ?int
    {
        $most = $this->settings->json('rate_limits.ai_helper');
        $wait = null;
        foreach (self::SECONDS as $name => $seconds) {
            $key = "ai_helper:{$name}:{$user->id}";
            if (RateLimiter::hit($key, $seconds) > max(1, (int) ($most[$name] ?? 1))) {
                $wait = max($wait ?? 1, RateLimiter::availableIn($key));
            }
        }

        return $wait;
    }
}
