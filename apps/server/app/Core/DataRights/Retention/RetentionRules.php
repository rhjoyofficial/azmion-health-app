<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

use LogicException;

/** The registered rules in the order of the night. Bound in CoreServiceProvider from the tag of RetentionRule. */
final readonly class RetentionRules
{
    /** @var array<string, RetentionRule> */
    private array $rules;

    /** @param  list<RetentionRule>  $rules */
    public function __construct(array $rules)
    {
        $keyed = [];
        foreach ($rules as $rule) {
            if (array_key_exists($rule->key(), $keyed)) {
                throw new LogicException("two retention rules have the key {$rule->key()}");
            }
            $keyed[$rule->key()] = $rule;
        }
        uasort($keyed, fn (RetentionRule $a, RetentionRule $b): int => [$a->stage()->value, $a->key()] <=> [$b->stage()->value, $b->key()]);
        $this->rules = $keyed;
    }

    /** @return array<string, RetentionRule> by key */
    public function all(): array
    {
        return $this->rules;
    }
}
