<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

use App\Core\Sample\SampleMode;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * Which SmsSender the app gets (plan-WP-07 decision 8, R27, K6), decided at every resolve so a change of sample mode
 * applies with no restart:
 * - the log-only sender ONLY when APP_ENV is local or testing AND `system.sample_mode` is on;
 * - everywhere else the unavailable sender: a code request answers 503 `sms_unavailable` and nothing is stored;
 * - either way wrapped in the sample guard, so a message to sample data stays in the log even with a real gateway.
 * A real gateway (a later WP) replaces only the "everywhere else" branch.
 *
 * Wired by a provider: `SmsBinding::register($this->app);` (it overrides Core's fail-closed singletonIf default).
 */
final class SmsBinding
{
    private const array LOG_ONLY_ENVIRONMENTS = ['local', 'testing'];

    public static function register(Application $app): void
    {
        $app->bind(SmsSender::class, fn (Application $app): SmsSender => self::resolve($app));
    }

    public static function resolve(Application $app): SmsSender
    {
        $logOnly = $app->make(LogOnlySmsSender::class);
        $inner = self::logOnlyAllowed($app) ? $logOnly : new UnavailableSmsSender;

        return new SampleSafeSmsSender($inner, $logOnly);
    }

    /** Fail closed: an unreadable sample-mode setting (not seeded yet, database down) counts as off. */
    private static function logOnlyAllowed(Application $app): bool
    {
        if (! in_array($app->environment(), self::LOG_ONLY_ENVIRONMENTS, true)) {
            return false;
        }

        try {
            return $app->make(SampleMode::class)->isOn();
        } catch (Throwable) {
            return false;
        }
    }
}
