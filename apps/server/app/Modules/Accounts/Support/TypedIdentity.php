<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Normalizer;

/**
 * The name and birth date a guest typed about an account (plan-WP-08 decision 37, R16 c). They are compared once with the
 * profile and thrown away: only the two results are kept, so they live in no table, log or job payload.
 */
final readonly class TypedIdentity
{
    /** @param  string  $birthDate  Y-m-d */
    public function __construct(private string $name, private string $birthDate) {}

    /**
     * Compared the same way whether or not an account matched: no profile is compared as an empty one.
     *
     * @return array{name: bool, birth_date: bool}
     */
    public function matches(?string $name, ?string $birthDate): array
    {
        return [
            'name' => hash_equals(self::plain($name ?? ''), self::plain($this->name)),
            'birth_date' => hash_equals($birthDate ?? '0000-00-00', $this->birthDate),
        ];
    }

    /** Trimmed, one form of every letter (NFC), one case, single spaces. */
    private static function plain(string $name): string
    {
        $folded = mb_convert_case(Normalizer::normalize($name, Normalizer::FORM_C) ?: $name, MB_CASE_FOLD, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', Normalizer::normalize($folded, Normalizer::FORM_C) ?: $folded));
    }

    /** Never printed, dumped or queued with its values. @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['name' => '[typed]', 'birthDate' => '[typed]'];
    }
}
