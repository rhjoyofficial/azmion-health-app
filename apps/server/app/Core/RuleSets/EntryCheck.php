<?php

declare(strict_types=1);

namespace App\Core\RuleSets;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * One check of an entry field that may look at the other fields of the same entry (plan-WP-09 decision 18): the
 * closure gets the value and the whole entry and answers a message, or null when the value passes. It runs even when
 * the field is empty (a rule that needs a field only in some cases, such as an English reason unless the rule allows).
 *
 *   'reason_en' => [new EntryCheck(fn (mixed $value, array $entry): ?string => ...), 'nullable', 'string']
 */
final class EntryCheck implements DataAwareRule, ValidationRule
{
    /** Laravel runs an implicit rule on an empty field too. */
    public bool $implicit = true;

    /** @var array<string, mixed> */
    private array $entry = [];

    /** @param  Closure(mixed, array<string, mixed>): ?string  $check */
    public function __construct(private readonly Closure $check) {}

    /** @param  array<string, mixed>  $data */
    public function setData(array $data): static
    {
        $this->entry = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $message = ($this->check)($value, $this->entry);
        if ($message !== null) {
            $fail($message);
        }
    }
}
