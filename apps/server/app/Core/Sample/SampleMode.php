<?php

declare(strict_types=1);

namespace App\Core\Sample;

use App\Core\Settings\SettingsService;
use App\Core\Settings\UnknownSetting;
use Illuminate\Contracts\Foundation\Application;

/**
 * The sample-mode guard (spec/01 section 6.1, FR-FND-11, RT-07, RT-14), read from the setting system.sample_mode.
 *
 *   $sample->isOn()                                  badges, the OTP log screen (a cached read)
 *   $sample->assertOn('Single-person rule publish')  a decision: the committed value, or SampleModeRefusal
 *   $sample->assertBmdcAllowed($bmdc, $isSample)     no real-looking BMDC number in test data
 *   $sample->commandRefusal()                        why sample:seed / sample:reset may not run here, or null
 */
final class SampleMode
{
    public const string BMDC_PREFIX = 'SAMPLE-';

    /** Container tag of the SampleData classes (one per module, WP-05 onward). */
    public const string DATA = 'core.sample.data';

    /** RT-07: the only places a seed or a reset may ever run. */
    private const array COMMAND_ENVIRONMENTS = ['local', 'testing'];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly Application $app,
    ) {}

    public function isOn(): bool
    {
        return $this->settings->bool('system.sample_mode');
    }

    /** @throws SampleModeRefusal */
    public function assertOn(string $what): void
    {
        if (! $this->isOnCommitted()) {
            throw SampleModeRefusal::modeOff($what);
        }
    }

    public static function isSampleBmdc(string $bmdc): bool
    {
        return str_starts_with($bmdc, self::BMDC_PREFIX);
    }

    /**
     * A sample doctor (spec/02 doctors CHECK), or any doctor added while sample mode is on (spec/01 6.1: "blocks
     * real-looking BMDC numbers"), must carry a SAMPLE- number.
     *
     * @throws SampleModeRefusal
     */
    public function assertBmdcAllowed(string $bmdc, bool $isSample): void
    {
        if (! self::isSampleBmdc($bmdc) && ($isSample || $this->isOnCommitted())) {
            throw SampleModeRefusal::realBmdc();
        }
    }

    /** Null when sample:seed and sample:reset may run here; otherwise the reason (RT-07). */
    public function commandRefusal(): ?string
    {
        $environment = $this->app->environment();
        if (! in_array($environment, self::COMMAND_ENVIRONMENTS, true)) {
            return "APP_ENV is {$environment}; they run only when APP_ENV is local or testing.";
        }

        try {
            return $this->isOnCommitted() ? null : 'the setting system.sample_mode is off.';
        } catch (UnknownSetting) {
            return 'the setting system.sample_mode is not defined yet (run the settings seed first).';
        }
    }

    /** Straight from the database: a decision must not trust a cached value. */
    private function isOnCommitted(): bool
    {
        return $this->settings->fresh('system.sample_mode') === true;
    }
}
