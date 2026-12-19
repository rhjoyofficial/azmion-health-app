<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

/** The default sender (plan-WP-07 decision 8): never sends, never stores, always unavailable (fail closed). */
final class UnavailableSmsSender implements SmsSender
{
    public function available(): bool
    {
        return false;
    }

    public function send(string $to, string $body, string $templateKey): void
    {
        throw SmsUnavailable::noGateway();
    }
}
