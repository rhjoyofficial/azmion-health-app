<?php

declare(strict_types=1);

namespace App\Core\Notify;

/** The words of one SMS, filled in, with the version of the text they came from. */
final readonly class SmsText
{
    public function __construct(
        public string $key,
        public string $body,
        public int $version,
    ) {}
}
