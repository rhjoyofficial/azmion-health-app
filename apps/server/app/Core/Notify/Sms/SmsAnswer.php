<?php

declare(strict_types=1);

namespace App\Core\Notify\Sms;

use InvalidArgumentException;

/**
 * What a service said about one SMS (plan-WP-15 decision 4). Exactly four answers:
 * - accepted: it took the message, with its own number and perhaps the parts it counted;
 * - refused: a clear "no" (wrong number, no credit, no connection made): nothing went out;
 * - later: we are too fast; nothing went out, and it is no "no";
 * - unknown: anything else after we asked (time over, connection broken, unreadable, 5xx). When in doubt, this one.
 */
final readonly class SmsAnswer
{
    private const int LATER_SECONDS = 5;

    private function __construct(
        public string $kind,
        public ?string $number = null,
        public ?int $parts = null,
        public ?string $word = null,
        public int $seconds = 0,
    ) {}

    public static function accepted(string $number, ?int $parts = null): self
    {
        return new self('accepted', number: $number, parts: $parts);
    }

    /** @param  string  $word  one of our own words (`wrong_number`, `no_credit`, `no_connection`), never what the service wrote */
    public static function refused(string $word): self
    {
        if (preg_match('/\A[a-z][a-z_]{2,25}\z/', $word) !== 1) {
            throw new InvalidArgumentException('a refusal is one plain word of ours');
        }

        return new self('refused', word: $word);
    }

    public static function unknown(): self
    {
        return new self('unknown');
    }

    /** @param  int|null  $seconds  how long the service asks us to wait; null when it does not say */
    public static function later(?int $seconds = null): self
    {
        return new self('later', seconds: max(1, $seconds ?? self::LATER_SECONDS));
    }
}
