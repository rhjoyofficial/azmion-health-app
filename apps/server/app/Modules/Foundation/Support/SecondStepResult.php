<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

/** Which factor passed the second step; after a recovery code, how many are left (the "set up again" banner). */
final readonly class SecondStepResult
{
    public function __construct(
        public string $factor,
        public ?int $recoveryCodesLeft = null,
    ) {}

    public function usedRecoveryCode(): bool
    {
        return $this->factor === SecondStepLock::RECOVERY;
    }
}
