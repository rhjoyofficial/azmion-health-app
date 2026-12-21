<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

use DomainException;

/**
 * A rule set step that is not allowed now: wrong status, one person publishing outside sample mode (RT-14), a
 * publisher who is not a named medical lead (plan-WP-09 decision 15), or a version whose entries do not pass the
 * rules of their kind (decision 18; `problems` lists each one in plain words).
 */
final class RuleSetRefused extends DomainException
{
    /** @param  list<string>  $problems */
    public function __construct(string $message, public readonly array $problems = [])
    {
        parent::__construct($message);
    }
}
