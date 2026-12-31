<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Modules\Support\Actions\Texts\FixedWords;

/**
 * What our people should look at twice before the words of a review become public (plan-WP-15 decision 36): a word of the danger list, the
 * name of a medicine, or a number that could be a phone or an account. It is a help for the reader and decides nothing.
 */
final class ReviewMarks
{
    /** Six digits or more, in either script, also with blanks and strokes between them. */
    private const string LONG_NUMBER = '/\p{Nd}(?:[\s.\-()\/]*\p{Nd}){5}/u';

    public function __construct(private readonly DangerWords $danger, private readonly FixedWords $words) {}

    /** @return list<'danger'|'medicine'|'number'> */
    public function of(?string $words): array
    {
        if ($words === null) {
            return [];
        }

        return array_keys(array_filter([
            'danger' => $this->danger->in($words),
            'medicine' => $this->words->medicineIn($words) !== null,
            'number' => preg_match(self::LONG_NUMBER, $words) === 1,
        ]));
    }
}
