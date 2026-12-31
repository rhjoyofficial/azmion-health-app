<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Fraud;

/** The id of a subject that is no row of ours (a device, a number, a network): made from its keyed or plain hash, the same each time. */
final class FraudSubject
{
    public static function id(string $hash): string
    {
        return vsprintf('%s-%s-%s-%s-%s', sscanf(bin2hex(substr($hash, 0, 16)), '%8s%4s%4s%4s%12s') ?? []);
    }
}
