<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests;

/**
 * What a text of the video forms may hold. Signs nobody sees are refused: the database takes no NUL, and signs that turn the
 * direction of a line make a title read as another one. The joiners of the Bangla letters are no such signs.
 */
final class TextRules
{
    private const string HIDDEN = '\x{202A}-\x{202E}\x{2066}-\x{2069}\x7F';

    /**
     * One line.
     *
     * @return list<string>
     */
    public static function line(int $min, int $max): array
    {
        return ['string', "min:{$min}", "max:{$max}", 'not_regex:/[\x00-\x1F'.self::HIDDEN.']/u'];
    }

    /**
     * Several lines.
     *
     * @return list<string>
     */
    public static function lines(int $min, int $max): array
    {
        return ['string', "min:{$min}", "max:{$max}", 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F'.self::HIDDEN.']/u'];
    }
}
