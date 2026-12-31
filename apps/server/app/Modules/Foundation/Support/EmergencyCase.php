<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Modules\Foundation\Models\EmergencyAccess;
use Carbon\CarbonImmutable;

/** One emergency access that waits for its review, as plain values: with the reason, which only a reviewer reads. */
final readonly class EmergencyCase
{
    private function __construct(
        public string $id,
        public string $userId,
        public string $actorRole,
        public string $personId,
        public string $contextType,
        public string $contextId,
        public string $reason,
        public CarbonImmutable $openedAt,
        public CarbonImmutable $expiresAt,
        public bool $isReviewed,
    ) {}

    public static function of(EmergencyAccess $row): self
    {
        return new self($row->id, $row->user_id, $row->actor_role, $row->person_id, $row->context_type, $row->context_id, $row->reason, $row->opened_at, $row->expires_at, $row->reviewed_at !== null);
    }
}
