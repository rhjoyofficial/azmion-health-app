<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Payments\Contracts\FeeQuote;
use Carbon\CarbonImmutable;

/**
 * A price list for tests of whoever asks for a price, until group C's reader stands behind FeeLookup (plan-WP-11
 * decision 27). Nothing set = no price, like the real one. A test binds it:
 *
 *   app()->instance(FeeLookup::class, (new FakeFeeLookup)->set($specialityId, 600));
 */
final class FakeFeeLookup implements FeeLookup
{
    /** @var array<string, FeeQuote> */
    private array $quotes = [];

    public function set(string $specialityId, int $feeTaka, string $bookingKind = 'scheduled', string $mode = 'video', ?string $doctorId = null): self
    {
        $this->quotes[self::key($doctorId, $specialityId, $bookingKind, $mode)] = new FeeQuote('00000000-0000-7000-8000-'.sprintf('%012d', count($this->quotes) + 1), $feeTaka, 2000);

        return $this;
    }

    public function for(string $doctorId, string $specialityId, string $bookingKind, string $mode, CarbonImmutable $at): ?FeeQuote
    {
        return $this->quotes[self::key($doctorId, $specialityId, $bookingKind, $mode)]
            ?? $this->quotes[self::key(null, $specialityId, $bookingKind, $mode)]
            ?? null;
    }

    public function forSpeciality(string $specialityId, string $bookingKind, string $mode, CarbonImmutable $at): ?FeeQuote
    {
        return $this->quotes[self::key(null, $specialityId, $bookingKind, $mode)] ?? null;
    }

    public function hasPrice(string $specialityId, string $bookingKind, array $modes, CarbonImmutable $at): bool
    {
        return array_any($modes, fn (string $mode): bool => isset($this->quotes[self::key(null, $specialityId, $bookingKind, $mode)]));
    }

    private static function key(?string $doctorId, string $specialityId, string $bookingKind, string $mode): string
    {
        return implode('|', [$doctorId ?? '-', $specialityId, $bookingKind, $mode]);
    }
}
