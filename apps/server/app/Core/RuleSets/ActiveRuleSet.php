<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

/** The active version of a kind, as RuleSetService::active() returns it. Records store $id (the pin). */
final readonly class ActiveRuleSet
{
    public function __construct(
        public string $id,
        public RuleSetKind $kind,
        public int $versionNo,
        public bool $sampleMode,
    ) {}
}
