<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Accounts\Support\DoctorShare;
use Carbon\CarbonImmutable;

/** What "Share with a doctor" has done: the live share of each chosen paper with its real end, and the end that was asked for. */
final readonly class SharedPapers
{
    /** @param  list<DoctorShare>  $shares  the soonest end first */
    public function __construct(public array $shares, public CarbonImmutable $until) {}

    /**
     * The papers that keep a later end from before (plan-WP-18 decision 39). To the minute, as the pages print an end: seconds are no
     * later end to anybody who reads it.
     *
     * @return list<DoctorShare>
     */
    public function kept(): array
    {
        $asked = $this->until->startOfMinute();

        return array_values(array_filter($this->shares, fn (DoctorShare $share): bool => $share->endsAt->startOfMinute()->greaterThan($asked)));
    }
}
