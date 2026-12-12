<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

use RuntimeException;

/** No version of this kind has been published yet: the feature that needs it cannot run (fail closed). */
final class NoActiveRuleSet extends RuntimeException
{
    public static function of(RuleSetKind $kind): self
    {
        return new self("No active rule set of kind {$kind->value}");
    }
}
