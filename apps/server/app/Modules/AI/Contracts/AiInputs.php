<?php

declare(strict_types=1);

namespace App\Modules\AI\Contracts;

use Closure;

/**
 * What the AI gets to see (plan-WP-20 decision 7): never a name, a phone number, an address, a birth date or an id of a person. Read
 * anew each time, never carried by a job. The same things must give the same values, or a task would never fit its own answer.
 */
final readonly class AiInputs
{
    /**
     * @param  array<string, mixed>  $values  the inputs of the kind (services/ai/openapi.yaml)
     * @param  string|null  $soundHash  the hash of the sound, when the kind has one
     * @param  (Closure(): string)|null  $sound  opens it; asked only when the task is sent
     */
    public function __construct(
        public array $values,
        public string $language,
        public ?string $soundHash = null,
        public ?Closure $sound = null,
    ) {}
}
