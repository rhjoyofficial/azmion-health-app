<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

use RuntimeException;

/** No SMS can be sent here (no gateway in this build, K6): the HTTP layer answers 503 `sms_unavailable`. */
final class SmsUnavailable extends RuntimeException
{
    public static function noGateway(): self
    {
        return new self('sms_unavailable: no SMS gateway is configured on this server');
    }
}
