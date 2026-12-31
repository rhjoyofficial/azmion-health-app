<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use Carbon\CarbonImmutable;

/** What a replay did and what is left. Ids and numbers only. */
final readonly class ReplayResult
{
    /**
     * @param  int  $lost  deletions of the time after the copy
     * @param  list<string>  $held  people a legal hold keeps
     * @param  list<string>  $failed  people who could not be erased
     * @param  array<string, int>  $left  table => rows that should be gone
     * @param  list<string>  $broken  jobs that broke
     * @param  CarbonImmutable|null  $unknownFrom  from here to $stoppedAt nobody knows what was deleted; null: everything is known
     */
    public function __construct(
        public int $lost,
        public int $erased,
        public array $held,
        public array $failed,
        public array $left,
        public array $broken,
        public ?CarbonImmutable $unknownFrom,
        public CarbonImmutable $stoppedAt,
        public bool $opens = false,
    ) {}

    public function isClean(): bool
    {
        return $this->mayBeConfirmed() && $this->held === [] && $this->left === [] && $this->broken === [] && $this->unknownFrom === null;
    }

    /** An admin may take the rest on themselves (a job that broke runs again tonight), but never a person who was erased and stands here again. */
    public function mayBeConfirmed(): bool
    {
        return $this->failed === [];
    }

    public function thatOpens(bool $opens): self
    {
        return new self($this->lost, $this->erased, $this->held, $this->failed, $this->left, $this->broken, $this->unknownFrom, $this->stoppedAt, $opens);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['lost' => $this->lost, 'erased' => $this->erased, 'held' => $this->held, 'failed' => $this->failed, 'left' => $this->left, 'broken' => $this->broken,
            'unknown_from' => $this->unknownFrom?->toIso8601ZuluString(), 'stopped_at' => $this->stoppedAt->toIso8601ZuluString()];
    }
}
