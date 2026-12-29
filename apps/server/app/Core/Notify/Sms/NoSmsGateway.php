<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

use LogicException;

/** `SMS_GATEWAY=off`: no service. SmsSender says so before anything is handed over, and the row ends as `no_service`. */
final class NoSmsGateway implements SmsGateway
{
    public const string NAME = 'off';

    public function name(): string
    {
        return self::NAME;
    }

    public function send(SmsMessage $message): SmsAnswer
    {
        throw new LogicException('there is no SMS service to send with');
    }

    public function ask(string $ourReference): ?SmsAnswer
    {
        return null;
    }
}
