<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/**
 * What a consent row is for, when it is for one thing (`consent_records.target_type` and `target_id`, a pair): the
 * invitation or the caregiver link of plan-WP-08 decision 21, later a referral or a pharmacy send.
 */
final readonly class ConsentTarget
{
    public function __construct(public string $type, public string $id) {}
}
