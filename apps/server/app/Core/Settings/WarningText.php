<?php

declare(strict_types=1);

namespace App\Core\Settings;

use App\Core\Ui\Words;

/**
 * One warning of the confirm dialog (plan-WP-09 decision 8): a lang/json key and the values of its `{name}`
 * placeholders, turned into words in the request's language only when shown (text()).
 */
final readonly class WarningText
{
    /** @param  array<string, string|int>  $values */
    public function __construct(
        public string $key,
        public array $values = [],
    ) {}

    public function text(): string
    {
        return Words::get($this->key, $this->values);
    }
}
