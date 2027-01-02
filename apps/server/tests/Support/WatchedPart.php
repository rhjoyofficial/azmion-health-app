<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Health\HealthCheck;
use RuntimeException;

/** A service of the watch that a test lets die and live again. */
final class WatchedPart implements HealthCheck
{
    public function __construct(private readonly string $name, public ?string $fault = null) {}

    public function name(): string
    {
        return $this->name;
    }

    public function run(): void
    {
        if ($this->fault !== null) {
            throw new RuntimeException($this->fault);
        }
    }
}
