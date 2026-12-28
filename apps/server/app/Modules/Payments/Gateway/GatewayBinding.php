<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

use App\Core\Sample\SampleMode;
use App\Modules\Payments\Contracts\PaymentGateway;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * Which payment company the app talks to (plan-WP-13 decision 2), decided at every call, so a change of sample mode counts at once.
 *
 * - current(): the one for NEW payments, from PAYMENTS_GATEWAY. `practice` only when APP_ENV is local or testing AND sample mode is on,
 *   the two locks of the log-only SMS sender. Everything else, `off` and a wrong word included, is null: nothing new starts.
 * - for(): the one that stands on a payment of before. Its checks and refunds go on while nothing new starts.
 *
 * SSLCommerz: SslCommerzAccount says whether our store may be used here, and at which of its two hosts. When not, its name answers with
 * GatewayOff.
 */
final class GatewayBinding
{
    public const string PRACTICE = 'practice';

    public const string SSLCOMMERZ = 'sslcommerz';

    /** The facts of SSLCommerz; the practice bank answers the same. */
    public const int MINIMUM_TAKA = 10;

    public const string CLEARING = '1100-gateway-clearing';

    public const array PRACTICE_ENVIRONMENTS = ['local', 'testing'];

    public function __construct(private readonly Application $app, private readonly SslCommerzAccount $sslcommerz) {}

    public function current(): ?PaymentGateway
    {
        if (config('payments.gateway') === self::SSLCOMMERZ) {
            $this->sslcommerz->reportShut();

            return $this->sslcommerz->gateway();
        }

        return match (config('payments.gateway')) {
            self::PRACTICE => $this->practiceIsAllowed() ? $this->app->make(PracticeGateway::class) : null,
            default => null,
        };
    }

    public function for(string $name): PaymentGateway
    {
        $gateway = match ($name) {
            self::PRACTICE => $this->practiceIsAllowed() ? $this->app->make(PracticeGateway::class) : null,
            self::SSLCOMMERZ => $this->sslcommerz->gateway(),
            default => null,
        };

        return $gateway ?? new GatewayOff($name);
    }

    /** Fail closed: a sample-mode setting that cannot be read counts as off. */
    public function practiceIsAllowed(): bool
    {
        if (! in_array($this->app->environment(), self::PRACTICE_ENVIRONMENTS, true)) {
            return false;
        }

        try {
            return $this->app->make(SampleMode::class)->isOn();
        } catch (Throwable) {
            return false;
        }
    }
}
