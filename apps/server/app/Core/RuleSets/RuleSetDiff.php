<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

use App\Core\RuleSets\Models\RuleSet;

/**
 * A version against another of its kind, entry by entry through the handler's naturalKey (plan-WP-09 decision 21).
 * Entries are the cells of their columns without the id: an entry that only moved in the order is not a change.
 *
 * @phpstan-type DiffCells array<string, mixed>
 * @phpstan-type DiffChange array{naturalKey: string, fields: list<array{field: string, old: mixed, new: mixed}>}
 */
final readonly class RuleSetDiff
{
    /**
     * @param  RuleSet|null  $against  the active version (for a draft or a version in review) or the version this one
     *                                 replaced (for a live or retired one); null when there is none
     * @param  list<DiffCells>  $added
     * @param  list<DiffCells>  $removed
     * @param  list<DiffChange>  $changed
     */
    public function __construct(
        public ?RuleSet $against,
        public array $added,
        public array $removed,
        public array $changed,
    ) {}
}
