<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use Normalizer;

/**
 * Does it stand in what was said? The proof behind "the doctor said" (security check of 31 Dec): a value of a draft counts only when the
 * words of a cited line have it. Bangla and Latin digits, numbers written as words, units, days and times of the day are read alike in both
 * languages. When in doubt the answer is no: then the value is left out, or the warning stays.
 *
 * @phpstan-type Piece array{word: string, number: string|null, unit: string|null, at: int, length: int}
 */
final class SaidWords
{
    /** Stands where a value was not heard clearly. The page says what it means. */
    public const string GAP = '[?]';

    /** So many words may stand between the parts of one value. */
    private const int BETWEEN = 3;

    /** A name of one or two letters stands in too many sentences. */
    private const int SHORTEST_NAME = 3;

    private const array DIGITS = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];

    private const array NUMBERS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18,
        'nineteen' => 19, 'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90,
        'half' => '0.5', 'আধা' => '0.5', 'অর্ধেক' => '0.5', 'দেড়' => '1.5', 'আড়াই' => '2.5',
        'এক' => 1, 'দুই' => 2, 'তিন' => 3, 'চার' => 4, 'পাঁচ' => 5, 'ছয়' => 6, 'সাত' => 7, 'আট' => 8, 'নয়' => 9, 'দশ' => 10, 'এগারো' => 11, 'বারো' => 12,
        'তেরো' => 13, 'চৌদ্দ' => 14, 'পনেরো' => 15, 'ষোলো' => 16, 'সতেরো' => 17, 'আঠারো' => 18, 'উনিশ' => 19, 'বিশ' => 20, 'একুশ' => 21, 'পঁচিশ' => 25, 'ত্রিশ' => 30,
        'চল্লিশ' => 40, 'পঞ্চাশ' => 50, 'ষাট' => 60, 'সত্তর' => 70, 'আশি' => 80, 'নব্বই' => 90,
    ];

    /** "Twice" is a number with its unit. */
    private const array TIMES = ['once' => 1, 'twice' => 2, 'thrice' => 3, 'একবার' => 1, 'দুইবার' => 2, 'দুবার' => 2, 'তিনবার' => 3, 'চারবার' => 4];

    /** Also "not": counted in what was said, never taken for a number in what the AI wrote. */
    private const string NINE_OR_NOT = 'নয়';

    private const array UNITS = [
        'day' => 'day', 'days' => 'day', 'দিন' => 'day', 'দিনের' => 'day', 'week' => 'week', 'weeks' => 'week', 'সপ্তাহ' => 'week', 'সপ্তাহের' => 'week', 'সপ্তাহে' => 'week',
        'month' => 'month', 'months' => 'month', 'মাস' => 'month', 'মাসের' => 'month', 'year' => 'year', 'years' => 'year', 'বছর' => 'year', 'বছরের' => 'year',
        'hour' => 'hour', 'hours' => 'hour', 'ঘণ্টা' => 'hour', 'ঘন্টা' => 'hour', 'minute' => 'minute', 'minutes' => 'minute', 'মিনিট' => 'minute',
        'time' => 'time', 'times' => 'time', 'বার' => 'time', 'mg' => 'mg', 'milligram' => 'mg', 'milligrams' => 'mg', 'মিলিগ্রাম' => 'mg', 'এমজি' => 'mg',
        'mcg' => 'mcg', 'microgram' => 'mcg', 'micrograms' => 'mcg', 'g' => 'g', 'gram' => 'g', 'grams' => 'g', 'গ্রাম' => 'g', 'ml' => 'ml', 'এমএল' => 'ml', 'মিলি' => 'ml',
    ];

    /** "Napa 500": nobody says the unit of a strength. */
    private const array MEASURES = ['mg', 'mcg', 'g', 'ml'];

    private const array IN_DAYS = ['day' => 1, 'week' => 7, 'month' => 30];

    /** Words that are a value of their own. */
    private const array WHEN = [
        'morning' => 'morning', 'সকাল' => 'morning', 'সকালে' => 'morning', 'noon' => 'noon', 'দুপুর' => 'noon', 'দুপুরে' => 'noon', 'afternoon' => 'afternoon', 'বিকাল' => 'afternoon',
        'বিকালে' => 'afternoon', 'বিকেলে' => 'afternoon', 'evening' => 'evening', 'সন্ধ্যা' => 'evening', 'সন্ধ্যায়' => 'evening', 'night' => 'night', 'রাত' => 'night', 'রাতে' => 'night',
        'daily' => 'daily', 'everyday' => 'daily', 'প্রতিদিন' => 'daily', 'tomorrow' => 'tomorrow', 'আগামীকাল' => 'tomorrow',
        'saturday' => 'saturday', 'শনিবার' => 'saturday', 'sunday' => 'sunday', 'রবিবার' => 'sunday', 'monday' => 'monday', 'সোমবার' => 'monday', 'tuesday' => 'tuesday',
        'মঙ্গলবার' => 'tuesday', 'wednesday' => 'wednesday', 'বুধবার' => 'wednesday', 'thursday' => 'thursday', 'বৃহস্পতিবার' => 'thursday', 'friday' => 'friday', 'শুক্রবার' => 'friday',
    ];

    private const array SMALL = ['a', 'an', 'the', 'of', 'in', 'at', 'for', 'and', 'per', 'আর', 'ও', 'এবং', 'করে'];

    private const string PIECES = '/(?:মি\.\s?গ্রা\.?)|\p{Nd}+(?:[.,]\p{Nd}+)*|[\p{No}\p{Nl}]|[\p{L}\p{M}\x{200c}\x{200d}]+/u';

    /** @var list<list<Piece>> */
    private readonly array $lines;

    /** @var list<string> the same lines, word by word as they were heard: for names */
    private readonly array $plain;

    /** @param  list<string>  $lines  what was said, each line as it was heard */
    public function __construct(array $lines)
    {
        $this->lines = array_map(static fn (string $line): array => self::pieces($line, true), $lines);
        $this->plain = array_map(self::words(...), $lines);
    }

    /** The words of this name, one after the other and whole. */
    public function hasName(string $name): bool
    {
        $words = self::words($name);

        return self::isLongEnough($words) && array_any($this->plain, static fn (string $line): bool => str_contains($line, $words));
    }

    /** @param  string  $words  of a name, see words() */
    public static function isLongEnough(string $words): bool
    {
        return mb_strlen(str_replace(' ', '', $words)) >= self::SHORTEST_NAME;
    }

    /** A strength, a dose, how often: all its parts close together in one line. */
    public function hasValue(string $value): bool
    {
        $parts = array_values(array_filter(self::pieces($value, true), self::counts(...)));

        return $parts !== [] && array_any($this->lines, static function (array $line) use ($parts): bool {
            $line = array_values(array_filter($line, self::counts(...)));
            foreach (array_keys($line) as $from) {
                $near = array_slice($line, $from, count($parts) + self::BETWEEN);
                if (array_all($parts, static fn (array $part): bool => array_any($near, static fn (array $one): bool => self::isSame($part, $one)))) {
                    return true;
                }
            }

            return false;
        });
    }

    public function hasDays(int $days): bool
    {
        return $this->has(['word' => '', 'number' => (string) $days, 'unit' => 'day', 'at' => 0, 'length' => 0]);
    }

    /**
     * A sentence of the AI with a mark in place of every number that was not said.
     *
     * @param  bool  $withTimes  also of every day and time of the day
     */
    public function clean(string $text, bool $withTimes): string
    {
        $text = self::normal($text);
        foreach (array_reverse(self::pieces($text, false)) as $piece) {
            $isValue = $piece['number'] !== null || ($withTimes && in_array($piece['word'], self::WHEN, true));
            if ($isValue && ! $this->has($piece)) {
                $text = substr_replace($text, self::GAP, $piece['at'], $piece['length']);
            }
        }

        return $text;
    }

    public static function normal(string $text): string
    {
        return Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
    }

    /** @param  Piece  $wanted */
    private function has(array $wanted): bool
    {
        return array_any($this->lines, static fn (array $line): bool => array_any($line, static fn (array $one): bool => self::isSame($wanted, $one)));
    }

    /**
     * @param  Piece  $wanted
     * @param  Piece  $said
     */
    private static function isSame(array $wanted, array $said): bool
    {
        if ($wanted['number'] === null || $said['number'] === null) {
            return $wanted['number'] === $said['number'] && $wanted['word'] === $said['word'];
        }
        $isUnit = $wanted['unit'] === $said['unit']
            || ($wanted['unit'] === null && in_array($said['unit'], self::MEASURES, true)) || ($said['unit'] === null && in_array($wanted['unit'], self::MEASURES, true));

        return $isUnit && $wanted['number'] === $said['number'];
    }

    /** @param  Piece  $piece */
    private static function counts(array $piece): bool
    {
        return ! in_array($piece['word'], self::SMALL, true);
    }

    /**
     * The words of a text as they are compared: a number takes its unit with it, and weeks and months are days.
     *
     * @return list<Piece>
     */
    private static function pieces(string $text, bool $isSaid): array
    {
        $raw = self::raw($text);
        $pieces = [];
        for ($place = 0; $place < count($raw); $place++) {
            ['word' => $word, 'at' => $at, 'length' => $length] = $raw[$place];
            $next = $raw[$place + 1]['word'] ?? '';
            $unit = null;
            $number = $word === self::normal(self::NINE_OR_NOT) && ! $isSaid ? null : self::number($word);
            if ($number === null && in_array($word, ['a', 'an'], true) && in_array(self::unit($next), ['week', 'month', 'year'], true)) {
                $number = '1';
            }
            if ($number === null && isset(self::table(self::TIMES)[$word])) {
                [$number, $unit] = [(string) self::table(self::TIMES)[$word], 'time'];
            } elseif ($number !== null) {
                // "Twenty five", "five hundred".
                $more = self::number($next);
                if ($next === 'hundred') {
                    $number = self::plain((float) $number * 100);
                } elseif (ctype_alpha($word) && ctype_alpha($next) && $more !== null && (float) $number >= 20 && (float) $more < 10) {
                    $number = self::plain((float) $number + (float) $more);
                } else {
                    $more = null;
                }
                if ($next === 'hundred' || $more !== null) {
                    $place++;
                    $length = $raw[$place]['at'] + $raw[$place]['length'] - $at;
                }
                $unit = self::unit($raw[$place + 1]['word'] ?? '');
            }
            if ($number !== null && isset(self::IN_DAYS[$unit ?? ''])) {
                [$number, $unit] = [self::plain((float) $number * self::IN_DAYS[$unit]), 'day'];
            }
            // The unit went with its number.
            $place += $number !== null && $unit !== null && self::unit($raw[$place + 1]['word'] ?? '') !== null ? 1 : 0;
            $pieces[] = ['word' => self::table(self::WHEN)[$word] ?? self::unit($word) ?? $word, 'number' => $number, 'unit' => $unit, 'at' => $at, 'length' => $length];
        }

        return $pieces;
    }

    /** Word by word, with a blank at both ends. */
    public static function words(string $text): string
    {
        return ' '.implode(' ', array_column(self::raw($text), 'word')).' ';
    }

    /** @return list<array{word: string, at: int, length: int}> in small letters and Latin digits; the places are bytes of the normal text */
    private static function raw(string $text): array
    {
        preg_match_all(self::normal(self::PIECES), self::normal($text), $found, PREG_OFFSET_CAPTURE);
        $words = [];
        foreach ($found[0] as [$word, $at]) {
            $plain = str_replace(["\u{200c}", "\u{200d}"], '', mb_strtolower(strtr($word, self::DIGITS)));
            $words[] = ['word' => str_contains($plain, '.') && preg_match('/^\d/', $plain) !== 1 ? 'mg' : $plain, 'at' => $at, 'length' => strlen($word)];
        }

        return $words;
    }

    private static function number(string $word): ?string
    {
        if (preg_match('/^\d/', $word) === 1) {
            $plain = str_replace(',', '.', (string) preg_replace('/,(?=\d{3}(?!\d))/', '', $word));

            return is_numeric($plain) ? self::plain((float) $plain) : $plain;
        }
        if (preg_match('/^\p{N}/u', $word) === 1) {
            return $word;
        }
        $known = self::table(self::NUMBERS);
        // "পাঁচশ", "পাঁচশো", "পাঁচশত"
        $hundreds = preg_match('/^(.+)(?:শ|শো|শত)$/u', $word, $part) === 1 && ! isset($known[$word]) ? ($known[$part[1]] ?? null) : null;

        return $hundreds !== null ? self::plain((float) $hundreds * 100) : (isset($known[$word]) ? (string) $known[$word] : null);
    }

    private static function unit(string $word): ?string
    {
        return self::table(self::UNITS)[$word] ?? null;
    }

    private static function plain(float $number): string
    {
        return (string) round($number, 4);
    }

    /**
     * The tables above in the normal form of the letters, whatever form an editor saved them in.
     *
     * @template T of int|string
     *
     * @param  array<string, T>  $table
     * @return array<string, T>
     */
    private static function table(array $table): array
    {
        /** @var array<string, array<string, int|string>> $done */
        static $done = [];
        $name = (string) array_key_first($table);
        if (! isset($done[$name])) {
            foreach ($table as $word => $value) {
                $done[$name][self::normal($word)] = $value;
            }
        }

        /** @var array<string, T> */
        return $done[$name];
    }
}
