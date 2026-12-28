<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

use SensitiveParameter;

/** What a service gets: the number, the text, and our own number for this message, so it can recognise a second try. */
final readonly class SmsMessage
{
    public function __construct(
        #[SensitiveParameter] public string $to,
        #[SensitiveParameter] public string $body,
        public string $reference,
    ) {}
}
