<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Fraud;

use Ramsey\Uuid\Uuid;

/** The id of a subject that is no row of ours (a device, a number, a network): made from its keyed or plain hash, the same each time. */
final class FraudSubject
{
    public static function id(string $hash): string
    {
        return Uuid::fromBytes(substr($hash, 0, 16))->toString();
    }
}
