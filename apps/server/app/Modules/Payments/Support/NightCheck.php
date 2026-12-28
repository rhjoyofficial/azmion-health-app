<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Health\HealthCheck;
use RuntimeException;

/** Red when the nightly comparison of the money did not get done by the evening (plan-WP-13 decision 42). The words stand on the page of finance. */
final class NightCheck implements HealthCheck
{
    public function __construct(private readonly NightLine $line) {}

    public function name(): string
    {
        return 'money_night';
    }

    public function run(): void
    {
        if ($this->line->isRed()) {
            throw new RuntimeException('the nightly comparison of the money is not done');
        }
    }
}
