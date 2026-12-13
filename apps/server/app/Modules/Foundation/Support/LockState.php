<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use Carbon\CarbonImmutable;

/** The lock columns of one user, read under its row lock (SecondStepLock::lockUser). */
final readonly class LockState
{
    public function __construct(
        public string $accountKind,
        public bool $resetRequired,
        public ?CarbonImmutable $lockedUntil,
    ) {}
}
