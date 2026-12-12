<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

use DomainException;

/** A rule set step that is not allowed now: wrong status, or one person publishing outside sample mode (RT-14). */
final class RuleSetRefused extends DomainException {}
