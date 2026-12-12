<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

/** Life of a rule set version (spec/08 section 3.2): draft > in_review > active > retired. */
enum RuleSetStatus: string
{
    case Draft = 'draft';
    case InReview = 'in_review';
    case Active = 'active';
    case Retired = 'retired';
}
