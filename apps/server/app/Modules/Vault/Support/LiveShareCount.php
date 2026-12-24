<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Time\Clock;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Accounts\Support\DoctorShares;
use Carbon\CarbonImmutable;

/**
 * The line on the vault list about shares with doctors (plan-WP-18 decision 41), for the own side only: "Shared with 2
 * doctors now", and for some days after the last share began "A paper was shared with a doctor on ...", also when it was
 * stopped within a minute. No PIN was asked, so a share must leave something to see.
 */
final readonly class LiveShareCount
{
    /** "My shares" shows an ended share for this long. */
    public const int ENDED_DAYS = DoctorShares::ENDED_DAYS;

    /** The line stays for this long after the last share began. */
    public const int LINE_DAYS = 7;

    private function __construct(
        public int $doctorsNow,
        public ?CarbonImmutable $lastSharedAt,
    ) {}

    public static function for(string $personId): self
    {
        $shares = app(DoctorShares::class);
        $live = $shares->live($personId);
        $since = app(Clock::class)->now()->subDays(self::LINE_DAYS);
        $last = collect([...$live, ...$shares->ended($personId)])
            ->map(fn (DoctorShare $share): CarbonImmutable => $share->startedAt)
            ->filter(fn (CarbonImmutable $at): bool => $at->greaterThan($since))
            ->sortBy(fn (CarbonImmutable $at): string => $at->format('Uu'))
            ->last();

        return new self(collect($live)->unique(fn (DoctorShare $share): string => $share->doctorId)->count(), $last);
    }
}
