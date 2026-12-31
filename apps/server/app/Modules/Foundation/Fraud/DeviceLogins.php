<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Fraud;

/**
 * A place that knows logins of a device. Every rule that raises a line about a device tags one for what it counted (`TAG`): the page asks
 * them all who is behind a line, and nobody decides about their own family because a place was forgotten.
 */
interface DeviceLogins
{
    public const string TAG = 'foundation.device_logins';

    /** @return list<string> */
    public function loginsOn(string $hash): array;
}
