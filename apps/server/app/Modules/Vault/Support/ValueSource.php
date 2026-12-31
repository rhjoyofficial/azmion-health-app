<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/** Where a value comes from that the patient's side types (`observations.source`; the others are written by a lab, a doctor or a machine). */
enum ValueSource: string
{
    /** Copied from a report that is in the vault. */
    case Report = 'report';

    /** Measured at home. */
    case Wellness = 'wellness';

    public function right(): VaultRight
    {
        return $this === self::Report ? VaultRight::ConfirmValue : VaultRight::LogValue;
    }

    /** The key of the login; whose side it is asks right(). */
    public function permission(): string
    {
        return $this === self::Report ? VaultPermissions::CONFIRM_VALUE : VaultPermissions::LOG_VALUE;
    }

    /** The groups of `observation_types` that may be typed here. */
    public function takes(string $valueGroup): bool
    {
        return $valueGroup === 'both' || $valueGroup === ($this === self::Report ? 'lab' : 'wellness');
    }
}
