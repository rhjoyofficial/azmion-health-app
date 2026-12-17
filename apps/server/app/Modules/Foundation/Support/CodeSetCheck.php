<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

/**
 * The result of VerifyCode::handleTogether (plan-WP-07 decision 38, B-N10): several codes of ONE step, checked
 * together. Either every code was right and all were spent in one transaction (`passed`), or none was spent:
 * - `wrong`: the fields whose code is live but was typed wrong, each with the tries left on ITS OWN code (null where
 *   the caller may not see them, R3). The wrong try was already counted and committed on that code's row (R5);
 * - `dead`: the fields whose code can never pass any more (no live code: expired, spent or replaced; or this wrong
 *   try used its last one). The step cannot finish then: the caller closes it and offers a new start.
 * A right code beside a wrong one is neither counted nor spent.
 */
final readonly class CodeSetCheck
{
    /**
     * @param  array<string, int|null>  $wrong
     * @param  list<string>  $dead
     */
    public function __construct(
        public bool $passed,
        public array $wrong = [],
        public array $dead = [],
    ) {}
}
