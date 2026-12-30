<?php

declare(strict_types=1);

namespace App\Modules\AI\Client;

use App\Modules\AI\Enums\Trouble;

/** What the service says about one task (openapi.yaml, JobAnswer), read strictly: one wrong field and nothing of it is believed. */
final readonly class ServiceAnswer
{
    private const array ERRORS = ['bad_sound', 'bad_answer', 'adapter_failed', 'timeout', 'not_offered'];

    /** @param  array<string, mixed>|null  $result  the form of its kind; the work of that kind reads it (AiWork::store) */
    private function __construct(
        public bool $isRunning,
        public ?string $error,
        public ?array $result,
        public ?ServiceUsage $usage,
    ) {}

    /** @throws ServiceTrouble */
    public static function read(string $body, string $jobId): self
    {
        $said = json_decode($body, true, 32);
        if (! is_array($said) || ($said['id'] ?? null) !== $jobId) {
            throw new ServiceTrouble(Trouble::NotBelieved);
        }
        $usage = ($said['usage'] ?? null) === null ? null : ServiceUsage::read($said['usage']);
        $status = $said['status'] ?? null;
        $error = $said['error'] ?? null;
        $result = $said['result'] ?? null;

        return match (true) {
            $status === 'running' && $error === null && $result === null => new self(true, null, null, null),
            $status === 'failed' && in_array($error, self::ERRORS, true) && $result === null => new self(false, $error, null, $usage),
            $status === 'done' && $error === null && is_array($result) && $usage !== null => new self(false, null, $result, $usage),
            default => throw new ServiceTrouble(Trouble::NotBelieved),
        };
    }
}
