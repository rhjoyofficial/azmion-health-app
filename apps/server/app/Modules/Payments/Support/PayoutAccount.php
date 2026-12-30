<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use InvalidArgumentException;

/** The account wallet money goes to, as the payer typed it. It is kept encrypted, and wiped 90 days after the payout (plan-WP-13 decision 47). */
final readonly class PayoutAccount
{
    /** @param string $number digits only */
    public function __construct(public string $name, public string $bank, public string $branch, public string $number)
    {
        if (preg_match('/^\d{8,20}$/', $number) !== 1) {
            throw new InvalidArgumentException('an account number has 8 to 20 digits');
        }
    }

    public function lastFour(): string
    {
        return substr($this->number, -4);
    }

    /** What stands in `account_enc`, before it is encrypted. */
    public function toText(): string
    {
        return json_encode(['bank' => $this->bank, 'branch' => $this->branch, 'number' => $this->number], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @return array{bank: string, branch: string, number: string}|null null: it was wiped */
    public static function read(?string $text): ?array
    {
        if ($text === null) {
            return null;
        }
        $said = json_decode($text, true, flags: JSON_THROW_ON_ERROR);

        return ['bank' => (string) ($said['bank'] ?? ''), 'branch' => (string) ($said['branch'] ?? ''), 'number' => (string) ($said['number'] ?? '')];
    }
}
