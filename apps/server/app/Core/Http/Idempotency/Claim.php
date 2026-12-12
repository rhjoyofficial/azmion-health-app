<?php

declare(strict_types=1);

namespace App\Core\Http\Idempotency;

/**
 * What IdempotencyKeys::claim() found. Only a Run claim may call the handler; it carries the row id and the
 * locked_until value that proves the claim is still ours when we complete or release it.
 */
final readonly class Claim
{
    private function __construct(
        public ClaimOutcome $outcome,
        public ?string $rowId = null,
        public ?string $lockToken = null,
        public ?int $status = null,
        public ?string $body = null,
    ) {}

    public static function run(string $rowId, string $lockToken): self
    {
        return new self(ClaimOutcome::Run, $rowId, $lockToken);
    }

    public static function replay(int $status, ?string $body): self
    {
        return new self(ClaimOutcome::Replay, status: $status, body: $body);
    }

    public static function inProgress(): self
    {
        return new self(ClaimOutcome::InProgress);
    }

    public static function reused(): self
    {
        return new self(ClaimOutcome::Reused);
    }
}
