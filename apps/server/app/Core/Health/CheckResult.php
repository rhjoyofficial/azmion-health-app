<?php

declare(strict_types=1);

namespace App\Core\Health;

use InvalidArgumentException;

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

    /**
     * Plain values for the cache. The cache never rebuilds PHP objects
     * (config cache.serializable_classes = false, a guard if APP_KEY leaks).
     *
     * @return array{name: string, ok: bool, ms: int}
     */
    public function toCache(): array
    {
        return ['name' => $this->name, 'ok' => $this->ok, 'ms' => $this->milliseconds];
    }

    public static function fromCache(mixed $row): self
    {
        if (! is_array($row)
            || ! is_string($row['name'] ?? null)
            || ! is_bool($row['ok'] ?? null)
            || ! is_int($row['ms'] ?? null)) {
            throw new InvalidArgumentException('Cached health result has an unexpected shape');
        }

        return new self($row['name'], $row['ok'], $row['ms']);
    }
}
