<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Where the money of a doctor goes: a bank account, or a bKash or Nagad number. It is kept encrypted as one text, and copied into the item of a
 * batch in the same form. The whole number is shown to finance only, on the page of a batch.
 */
final readonly class PayoutAccount
{
    public const string BANK = 'bank';

    public const string MFS = 'mfs';

    /** The wallets a doctor may name with MFS. */
    public const array WALLETS = ['bkash', 'nagad'];

    /** @param string $provider the name of the bank, or `bkash`, `nagad` */
    public function __construct(
        public string $method,
        public string $holder,
        public string $provider,
        public ?string $branch,
        #[SensitiveParameter]
        public string $number,
    ) {
        if (! in_array($method, [self::BANK, self::MFS], true) || trim($holder) === '' || preg_match('/^[0-9]{6,20}$/', $number) !== 1) {
            throw new InvalidArgumentException('this is no account to pay to');
        }
    }

    public function last4(): string
    {
        return substr($this->number, -4);
    }

    /** @return array{method: string, holder: string, provider: string, branch: string|null, number: string} */
    public function facts(): array
    {
        return ['method' => $this->method, 'holder' => $this->holder, 'provider' => $this->provider, 'branch' => $this->branch, 'number' => $this->number];
    }

    /** Read and compared: the same account encrypted twice is two different texts. */
    public function isSameAs(?self $other): bool
    {
        return $other !== null && $this->facts() === $other->facts();
    }

    public function toText(): string
    {
        return json_encode($this->facts(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** Null when the text is no account of this form: it was written before there was one, and nobody can be paid to it. */
    public static function read(#[SensitiveParameter] ?string $text): ?self
    {
        $row = $text === null ? null : json_decode($text, true);
        if (! is_array($row)) {
            return null;
        }
        $of = static fn (string $key): string => is_string($row[$key] ?? null) ? $row[$key] : '';
        try {
            return new self($of('method'), $of('holder'), $of('provider'), $of('branch') === '' ? null : $of('branch'), $of('number'));
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
