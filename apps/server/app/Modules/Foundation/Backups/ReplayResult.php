<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use Carbon\CarbonImmutable;

/** What a replay did and what is left. Ids and numbers only. */
final readonly class ReplayResult
{
    /**
     * @param  int  $lost  deletions of the time after the copy
     * @param  int  $erased  people, applications and logins that were buried again
     * @param  list<string>  $held  what a legal hold keeps
     * @param  list<string>  $waiting  who is switched off until something of theirs has ended; the ordinary run erases them then
     * @param  list<string>  $byHand  what is no erasure, or goes by a rule nobody knows: a profile that moved has to move again
     * @param  list<string>  $failed  who was erased and still stands here
     * @param  array<string, int>  $left  table => rows that should be gone
     * @param  array<string, int>  $emptied  table => rows whose words should be gone
     * @param  list<string>  $broken  jobs that broke
     * @param  CarbonImmutable|null  $copyUntil  so far the copy reaches: what people did after it, no list tells
     * @param  CarbonImmutable|null  $unknownFrom  from here to $stoppedAt nobody knows what was deleted; null: everything is known
     */
    public function __construct(
        public int $lost,
        public int $erased,
        public array $held,
        public array $waiting,
        public array $byHand,
        public array $failed,
        public array $left,
        public array $emptied,
        public array $broken,
        public ?CarbonImmutable $copyUntil,
        public ?CarbonImmutable $unknownFrom,
        public CarbonImmutable $stoppedAt,
        public bool $opens = false,
    ) {}

    public function isClean(): bool
    {
        return $this->mayBeConfirmed() && $this->unknownFrom === null && [...$this->held, ...$this->waiting, ...$this->byHand, ...$this->left, ...$this->emptied, ...$this->broken] === [];
    }

    /** An admin may take the rest on themselves (a job that broke runs again tonight), but never somebody who was erased and stands here again. */
    public function mayBeConfirmed(): bool
    {
        return $this->failed === [];
    }

    public function thatOpens(bool $opens): self
    {
        return new self($this->lost, $this->erased, $this->held, $this->waiting, $this->byHand, $this->failed, $this->left, $this->emptied, $this->broken, $this->copyUntil, $this->unknownFrom, $this->stoppedAt, $opens);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['lost' => $this->lost, 'erased' => $this->erased, 'held' => $this->held, 'waiting' => $this->waiting, 'by_hand' => $this->byHand, 'failed' => $this->failed, 'left' => $this->left, 'emptied' => $this->emptied,
            'broken' => $this->broken, 'copy_until' => $this->copyUntil?->toIso8601ZuluString(), 'unknown_from' => $this->unknownFrom?->toIso8601ZuluString(), 'stopped_at' => $this->stoppedAt->toIso8601ZuluString()];
    }
}
