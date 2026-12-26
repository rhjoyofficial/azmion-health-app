<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;

/**
 * One moment of the Clock for everything a share Action reads and writes (plan-WP-18 decision 41). A longer share is a stop and
 * a new grant; DoctorShares shows the two as one share only when they lie at most five seconds apart, so they are written on
 * the same moment, however long the server takes. Taken inside the transaction, after its locks.
 */
final readonly class ShareMoment
{
    private function __construct(
        public CarbonImmutable $now,
        public DoctorShares $shares,
        private GrantAccess $grant,
    ) {}

    public static function take(): self
    {
        $now = app(Clock::class)->now();
        $clock = new class($now) implements Clock
        {
            public function __construct(private readonly CarbonImmutable $now) {}

            public function now(): CarbonImmutable
            {
                return $this->now;
            }
        };

        return new self(
            $now,
            app()->make(DoctorShares::class, ['clock' => $clock, 'revoke' => app()->make(RevokeAccess::class, ['clock' => $clock])]),
            app()->make(GrantAccess::class, ['clock' => $clock]),
        );
    }

    /** Gives one paper to one doctor until then; the shorter share it replaces is stopped first. */
    public function give(User $actor, string $personId, string $doctorId, string $itemId, CarbonImmutable $until, ?DoctorShare $instead): void
    {
        if ($instead !== null) {
            $this->shares->endOne($personId, $instead->id, 'extended');
        }
        $this->grant->handle($actor, $personId, 'doctor_share', 'doctor', $doctorId, Scope::VaultItem, validUntil: $until, itemType: 'vault_item', itemId: $itemId);
    }

    /** The live share of this paper with this doctor. */
    public function liveOf(string $personId, string $doctorId, string $itemId): ?DoctorShare
    {
        foreach ($this->shares->live($personId) as $share) {
            if ($share->doctorId === $doctorId && $share->itemId === $itemId && $share->scope === Scope::VaultItem->value) {
                return $share;
            }
        }

        return null;
    }
}
