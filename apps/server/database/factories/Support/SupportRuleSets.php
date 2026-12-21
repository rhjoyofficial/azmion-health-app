<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Core\RuleSets\RuleSetKind;
use Tests\Support\RuleSetFixtures;

/**
 * Rule set rows for the Support rule-data factories (helplines, hospitals, danger signs). Written straight to
 * `rule_sets` as sample-mode drafts: the Core RuleSetService owns real versions, and a schema test needs only the row.
 */
final class SupportRuleSets
{
    /** A draft rule set of $kind (sample mode), the next free version number (the one test helper). */
    public static function draft(string $kind): string
    {
        return RuleSetFixtures::draft(RuleSetKind::from($kind));
    }
}
