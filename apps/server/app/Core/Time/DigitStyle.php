<?php

declare(strict_types=1);

namespace App\Core\Time;

/**
 * How digits are shown (setting `lang.digits`, BR-12): Latin by default, Bangla by choice.
 * The values match the setting values, so DigitStyle::from($setting) works.
 */
enum DigitStyle: string
{
    case Latin = 'latin';
    case Bangla = 'bangla';

    private const array BANGLA = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

    /** Rewrites every digit in the text into this style; everything else is left as it is. */
    public function apply(string $text): string
    {
        $latin = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        return match ($this) {
            self::Latin => str_replace(self::BANGLA, $latin, $text),
            self::Bangla => str_replace($latin, self::BANGLA, $text),
        };
    }
}
