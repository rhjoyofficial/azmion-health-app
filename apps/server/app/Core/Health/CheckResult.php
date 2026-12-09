<?php

declare(strict_types=1);

namespace App\Core\Health;

final readonly class CheckResult
{
    public function __construct(
        public string $name,
        public bool $ok,
        public int $milliseconds,
    ) {}

    /**
     * No error text on purpose: the answer is public, the reason goes to the log only.
     *
     * @return array{status: 'ok'|'fail', ms: int}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->ok ? 'ok' : 'fail',
            'ms' => $this->milliseconds,
        ];
    }
}
