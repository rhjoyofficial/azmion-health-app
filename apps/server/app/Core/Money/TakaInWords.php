<?php

declare(strict_types=1);

namespace App\Core\Money;

use InvalidArgumentException;

/**
 * A sum in words for a paper, counted the way Bangladesh counts: "এক লাখ বিশ হাজার পাঁচশত টাকা মাত্র", "One lakh twenty thousand
 * five hundred taka only" (plan-WP-13 decision 35).
 */
final class TakaInWords
{
    private const int CRORE = 10_000_000;

    /** Every number up to 99 has a word of its own in Bangla. */
    private const array BANGLA = [
        'শূন্য', 'এক', 'দুই', 'তিন', 'চার', 'পাঁচ', 'ছয়', 'সাত', 'আট', 'নয়',
        'দশ', 'এগারো', 'বারো', 'তেরো', 'চৌদ্দ', 'পনেরো', 'ষোলো', 'সতেরো', 'আঠারো', 'উনিশ',
        'বিশ', 'একুশ', 'বাইশ', 'তেইশ', 'চব্বিশ', 'পঁচিশ', 'ছাব্বিশ', 'সাতাশ', 'আটাশ', 'উনত্রিশ',
        'ত্রিশ', 'একত্রিশ', 'বত্রিশ', 'তেত্রিশ', 'চৌত্রিশ', 'পঁয়ত্রিশ', 'ছত্রিশ', 'সাঁইত্রিশ', 'আটত্রিশ', 'উনচল্লিশ',
        'চল্লিশ', 'একচল্লিশ', 'বিয়াল্লিশ', 'তেতাল্লিশ', 'চুয়াল্লিশ', 'পঁয়তাল্লিশ', 'ছেচল্লিশ', 'সাতচল্লিশ', 'আটচল্লিশ', 'উনপঞ্চাশ',
        'পঞ্চাশ', 'একান্ন', 'বায়ান্ন', 'তিপ্পান্ন', 'চুয়ান্ন', 'পঞ্চান্ন', 'ছাপ্পান্ন', 'সাতান্ন', 'আটান্ন', 'উনষাট',
        'ষাট', 'একষট্টি', 'বাষট্টি', 'তেষট্টি', 'চৌষট্টি', 'পঁয়ষট্টি', 'ছেষট্টি', 'সাতষট্টি', 'আটষট্টি', 'উনসত্তর',
        'সত্তর', 'একাত্তর', 'বাহাত্তর', 'তিয়াত্তর', 'চুয়াত্তর', 'পঁচাত্তর', 'ছিয়াত্তর', 'সাতাত্তর', 'আটাত্তর', 'উনআশি',
        'আশি', 'একাশি', 'বিরাশি', 'তিরাশি', 'চুরাশি', 'পঁচাশি', 'ছিয়াশি', 'সাতাশি', 'আটাশি', 'উননব্বই',
        'নব্বই', 'একানব্বই', 'বিরানব্বই', 'তিরানব্বই', 'চুরানব্বই', 'পঁচানব্বই', 'ছিয়ানব্বই', 'সাতানব্বই', 'আটানব্বই', 'নিরানব্বই',
    ];

    private const array ENGLISH = [
        'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen',
        'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen',
    ];

    private const array ENGLISH_TENS = [2 => 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];

    public static function of(Money $money, string $locale): string
    {
        return match ($locale) {
            'bn' => self::bangla($money->taka).' টাকা মাত্র',
            'en' => ucfirst(self::english($money->taka)).' taka only',
            default => throw new InvalidArgumentException("no words for a sum in the language {$locale}"),
        };
    }

    private static function bangla(int $number): string
    {
        if ($number < 100) {
            return self::BANGLA[$number];
        }

        return self::join($number, self::bangla(...), [self::CRORE => ' কোটি', 100_000 => ' লাখ', 1000 => ' হাজার', 100 => 'শত']);
    }

    private static function english(int $number): string
    {
        if ($number < 20) {
            return self::ENGLISH[$number];
        }
        if ($number < 100) {
            return self::ENGLISH_TENS[intdiv($number, 10)].($number % 10 === 0 ? '' : '-'.self::ENGLISH[$number % 10]);
        }

        return self::join($number, self::english(...), [self::CRORE => ' crore', 100_000 => ' lakh', 1000 => ' thousand', 100 => ' hundred']);
    }

    /**
     * @param  callable(int): string  $words
     * @param  array<int, string>  $units  the largest first; above a crore the crores are counted again
     */
    private static function join(int $number, callable $words, array $units): string
    {
        $parts = [];
        foreach ($units as $size => $name) {
            if ($number >= $size) {
                $parts[] = $words(intdiv($number, $size)).$name;
                $number %= $size;
            }
        }
        if ($number > 0) {
            $parts[] = $words($number);
        }

        return implode(' ', $parts);
    }
}
