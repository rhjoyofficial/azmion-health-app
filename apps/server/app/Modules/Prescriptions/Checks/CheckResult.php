<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

/** Everything the checker said about one state of a draft, and the true numbers for the box "Not checked by the app" (decision 17). */
final readonly class CheckResult
{
    /**
     * @param  list<Finding>  $findings
     * @param  int  $pairsKnown  living pairs on our list
     * @param  int  $contentsKnown  contents that may be written
     * @param  int  $pregnancyRules  contents with a rule for pregnancy
     */
    public function __construct(
        public array $findings,
        public string $ruleSetId,
        public int $ruleSetNo,
        public bool $sampleRules,
        public int $pairsKnown,
        public int $contentsKnown,
        public int $pregnancyRules,
    ) {}

    /** @return list<Finding> */
    public function stops(): array
    {
        return array_values(array_filter($this->findings, static fn (Finding $one): bool => $one->level === Level::Stop));
    }

    /** @return list<Finding> */
    public function toAnswer(): array
    {
        return array_values(array_filter($this->findings, static fn (Finding $one): bool => $one->level->needsAnswer()));
    }
}
