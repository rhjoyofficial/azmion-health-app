<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

/**
 * The door for an SMS service (plan-WP-15 decision 4). A new company is one class with this contract and its name in
 * `config/sms.php`; only SmsSender calls it. At most 5 seconds to connect and 15 in all.
 */
interface SmsGateway
{
    /** The name on the row (`message_logs.provider`): small letters, digits and `_`, 2 to 40, never `mail_...`. */
    public function name(): string;

    /** Hands over one SMS. What it throws counts as "unknown", so throw only when nobody can say whether it went out. */
    public function send(SmsMessage $message): SmsAnswer;

    /** What became of the message with our own number; null when the service cannot tell or never heard of it. */
    public function ask(string $ourReference): ?SmsAnswer;
}
