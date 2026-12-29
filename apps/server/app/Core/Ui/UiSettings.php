<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Settings\SettingsService;
use App\Core\Settings\UnknownSetting;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads a setting for the UI with a built-in default (plan-WP-06 decision 9, R13). The definitions
 * are seeded by WP-05; until then, and for any value the UI cannot use (wrong type, null, out of
 * range), the default is used. A missing definition is logged at debug level (expected before WP-05),
 * an unusable value as one warning line naming the key only, never the value.
 */
final class UiSettings
{
    /** @param  SettingsService|null  $settings  null: nothing is asked, the built-in defaults are used */
    public function __construct(private readonly ?SettingsService $settings) {}

    /** For a page that must come without a database and without a cache (UiPreferences::fromRequestAlone). */
    public static function builtIn(): self
    {
        return new self(null);
    }

    /**
     * @template T
     *
     * @param  T  $default
     * @param  Closure(mixed): bool  $usable
     * @return T|mixed
     */
    public function get(string $key, mixed $default, Closure $usable): mixed
    {
        if ($this->settings === null) {
            return $default;
        }

        try {
            $value = $this->settings->get($key);
        } catch (UnknownSetting) {
            Log::debug("ui: no setting definition for {$key}, built-in default used");

            return $default;
        } catch (Throwable) {
            // The database is gone or broken (for example while an error page renders): the page
            // still shows with the design defaults (verifier round 1, LOW 4). Key only, no value.
            Log::warning("ui: the settings could not be read ({$key}), built-in default used");

            return $default;
        }

        if (! $usable($value)) {
            Log::warning("ui: the stored value of {$key} cannot be used, built-in default used");

            return $default;
        }

        return $value;
    }

    /** @param  list<string>  $allowed */
    public function oneOf(string $key, string $default, array $allowed): string
    {
        $value = $this->get($key, $default, fn (mixed $v): bool => is_string($v) && in_array($v, $allowed, true));

        return is_string($value) ? $value : $default;
    }

    public function bool(string $key, bool $default): bool
    {
        return $this->get($key, $default, fn (mixed $v): bool => is_bool($v)) === true;
    }
}
