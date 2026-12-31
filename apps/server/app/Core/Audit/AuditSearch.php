<?php

declare(strict_types=1);

namespace App\Core\Audit;

use DateTimeInterface;

/** What AuditTrailReader::search() is asked for. There is no person in it: the log is no door to a patient (plan-WP-24 decision 18). */
final readonly class AuditSearch
{
    /**
     * @param  DateTimeInterface  $until  exclusive
     * @param  list<string>|null  $subjectTypes  the only kinds of things the reader may see; null = every kind, an empty list = nothing
     * @param  list<string>  $withoutIds  what the reader may not see: things and people with these ids, what these logins did, what was done for them, and rows that name one of them
     */
    public function __construct(
        public DateTimeInterface $from,
        public DateTimeInterface $until,
        public ?string $actorUserId = null,
        public ?string $action = null,
        public ?string $subjectType = null,
        public ?string $subjectId = null,
        public ?array $subjectTypes = null,
        public array $withoutIds = [],
    ) {}
}
