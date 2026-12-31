<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

/**
 * What a clear file of the recorder is called in `intake`: `pieces/<id of our row>/track` and the ending the recorder gives it. So a file
 * or a job whose answer got lost is found again (plan-WP-16 decision 22), and the name says nothing about a person.
 */
final class PieceName
{
    public const string FOLDER = 'pieces/';

    public static function of(string $pieceId): string
    {
        return self::folder($pieceId).'/track';
    }

    public static function folder(string $pieceId): string
    {
        return self::FOLDER.$pieceId;
    }

    /** The id of our row in a name or in any text that holds the name; null: not one of ours. */
    public static function idIn(string $text): ?string
    {
        return preg_match('#'.self::FOLDER.'([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})(?![0-9a-f-])#', $text, $found) === 1 ? $found[1] : null;
    }
}
