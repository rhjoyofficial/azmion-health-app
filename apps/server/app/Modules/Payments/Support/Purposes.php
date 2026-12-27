<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\CheckoutPurpose;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;

/** Finds the module that sells what a basket is for. `wallet_topup` has none and never gets one: the wallet is not loaded (decision 28). */
final class Purposes
{
    public function __construct(private readonly Application $app) {}

    public function of(string $type): CheckoutPurpose
    {
        foreach ($this->app->tagged(CheckoutPurpose::TAG) as $purpose) {
            if ($purpose instanceof CheckoutPurpose && $purpose->type() === $type) {
                return $purpose;
            }
        }

        throw new InvalidArgumentException("nothing is sold under the purpose {$type}");
    }
}
