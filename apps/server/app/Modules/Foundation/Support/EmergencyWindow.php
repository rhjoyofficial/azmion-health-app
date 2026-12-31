<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Modules\Foundation\Models\EmergencyAccess;
use Carbon\CarbonImmutable;

/** One emergency access as plain values, for the modules that open a record by it: whose it is, on whom, where it came from, until when. */
final readonly class EmergencyWindow
{
    private function __construct(
        public string $id,
        public string $personId,
        public string $actorRole,
        public string $contextType,
        public string $contextId,
        public CarbonImmutable $openedAt,
        public CarbonImmutable $expiresAt,
    ) {}

    public static function of(EmergencyAccess $row): self
    {
        return new self($row->id, $row->person_id, $row->actor_role, $row->context_type, $row->context_id, $row->opened_at, $row->expires_at);
    }
}
