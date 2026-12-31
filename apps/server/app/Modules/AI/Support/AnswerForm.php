<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Modules\AI\Contracts\UnreadableAnswer;

/** Reads a list out of an answer of the AI strictly: exactly the agreed names, and each value of the agreed kind. */
final class AnswerForm
{
    /**
     * @param  array<string, mixed>  $result
     * @param  list<string>  $names  what each entry has, no more and no less
     * @return list<array<string, mixed>>
     *
     * @throws UnreadableAnswer
     */
    public static function rows(array $result, string $name, int $most, array $names, bool $mayBeEmpty = false): array
    {
        $rows = $result[$name] ?? null;
        if (array_keys($result) !== [$name] || ! is_array($rows) || ! array_is_list($rows) || ($rows === [] && ! $mayBeEmpty) || count($rows) > $most) {
            throw new UnreadableAnswer($name);
        }
        foreach ($rows as $row) {
            if (! is_array($row) || count($row) !== count($names) || array_diff($names, array_keys($row)) !== []) {
                throw new UnreadableAnswer($name);
            }
        }

        return $rows;
    }

    /**
     * An answer of several parts: exactly these.
     *
     * @param  array<string, mixed>  $result
     * @param  list<string>  $names
     * @return array<string, mixed>
     *
     * @throws UnreadableAnswer
     */
    public static function parts(array $result, array $names): array
    {
        return count($result) === count($names) && array_diff($names, array_keys($result)) === [] ? $result : throw new UnreadableAnswer('parts');
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<int>
     */
    public static function numbers(array $row, string $name, int $most): array
    {
        $numbers = $row[$name];

        return is_array($numbers) && array_is_list($numbers) && count($numbers) <= $most && array_filter($numbers, is_int(...)) === $numbers ? $numbers : throw new UnreadableAnswer($name);
    }

    /** @param  array<string, mixed>  $row */
    public static function text(array $row, string $name, int $longest): string
    {
        $text = is_string($row[$name]) ? trim((string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', mb_scrub($row[$name], 'UTF-8'))) : '';

        return $text !== '' && mb_strlen($text) <= $longest ? $text : throw new UnreadableAnswer($name);
    }

    /** @param  array<string, mixed>  $row */
    public static function number(array $row, string $name, int $most): int
    {
        $number = $row[$name];

        return is_int($number) && $number >= 0 && $number <= $most ? $number : throw new UnreadableAnswer($name);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $words
     */
    public static function word(array $row, string $name, array $words): string
    {
        $word = $row[$name];

        return is_string($word) && in_array($word, $words, true) ? $word : throw new UnreadableAnswer($name);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    public static function names(array $row, string $name): array
    {
        $names = $row[$name];

        return is_array($names) && array_is_list($names) && array_filter($names, is_string(...)) === $names ? $names : throw new UnreadableAnswer($name);
    }
}
