<?php

declare(strict_types=1);

namespace App\Modules\Booking\Defaults;

use App\Core\Sample\SampleMode;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Contracts\PaymentStep;
use App\Modules\Support\Actions\DangerSignsNow;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * "Practice: paid" and "practice: failed", until WP-13 brings real payments (plan-WP-12 decisions 11 and 23). Open only when
 * APP_ENV is local or testing AND sample mode is on, the two locks of the log-only SMS sender (Core\Notify\Sms\SmsBinding), AND
 * a danger list was published. On a real website the answer is no, so no time is held for a payment that cannot come.
 */
final class PracticePayments implements PaymentDoor
{
    private const array ENVIRONMENTS = ['local', 'testing'];

    public function __construct(
        private readonly Application $app,
        private readonly SampleMode $sample,
        private readonly DangerSignsNow $signs,
    ) {}

    public function isOpen(): bool
    {
        if (! in_array($this->app->environment(), self::ENVIRONMENTS, true)) {
            return false;
        }

        // Fail closed: a setting that cannot be read (not seeded yet) counts as off.
        try {
            return $this->sample->isOn() && $this->signs->everPublished();
        } catch (Throwable) {
            return false;
        }
    }

    public function next(string $bookingId): PaymentStep
    {
        return PaymentStep::practice();
    }
}
