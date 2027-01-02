<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Fraud;

/** One rule the night asks (plan-WP-25 decision 21). It writes through RaiseFraudSignal and does nothing else: no rule locks anybody. */
interface FraudRule
{
    public const string TAG = 'foundation.fraud_rules';

    public function look(): void;
}
