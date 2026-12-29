<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

/**
 * Nothing leaves the server (plan-WP-07 decision 8, K6): the row of the message is the message, and `/dev/messages` shows it.
 * Only on a developer PC and in tests with sample mode on: elsewhere a text to sample data is not sent at all. Its rows end as `logged`, never `sent`.
 */
final class LogOnlySmsGateway implements SmsGateway
{
    public const string NAME = 'log_only';

    public function name(): string
    {
        return self::NAME;
    }

    public function send(SmsMessage $message): SmsAnswer
    {
        return SmsAnswer::accepted($message->reference);
    }

    public function ask(string $ourReference): SmsAnswer
    {
        return SmsAnswer::accepted($ourReference);
    }
}
