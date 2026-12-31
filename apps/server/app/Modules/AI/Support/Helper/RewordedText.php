<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Modules\Support\Support\DangerWords;
use Illuminate\Support\Facades\DB;

/**
 * May a person read these words of the AI (plan-WP-21 point 19)? They should say an approved text in simpler words, and are held against that
 * text by fixed rules. Whatever is in doubt does not pass: then the person reads the approved text itself, and nobody has lost anything. The
 * rules read words, not sense: a medicine written in Bangla letters, or a "not" that is grown into its verb, is not found.
 */
final readonly class RewordedText
{
    /** Of the length of the approved text, in percent: much shorter has left something out, much longer has added something. */
    private const int SHORTEST = 60;

    private const int LONGEST = 140;

    private const array DIGITS = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];

    /** Words that must not come in: numbers, how often, and everything about a medicine. Whole words in Latin letters, beginnings of words in Bangla. */
    private const array NEW_WORDS = [
        'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'fifteen', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'hundred', 'half',
        'double', 'once', 'twice', 'thrice', 'daily', 'hourly', 'dose', 'doses', 'dosage', 'tablet', 'tablets', 'pill', 'pills', 'capsule', 'capsules', 'syrup', 'syrups', 'injection',
        'injections', 'inhaler', 'insulin', 'mg', 'mcg', 'ml', 'milligram', 'milligrams', 'drop', 'drops', 'spoon', 'spoons', 'spoonful', 'teaspoon', 'teaspoons', 'tablespoon',
        'medicine', 'medicines', 'medication', 'medications', 'drug', 'drugs', 'antibiotic', 'antibiotics', 'steroid', 'steroids', 'painkiller', 'painkillers',
        'দুই', 'দুটি', 'দুটো', 'দুবার', 'তিন', 'চার', 'পাঁচ', 'ছয়', 'সাত', 'আট', 'নয়টি', 'নয়টা', 'নয়বার', 'দশ', 'বারো', 'পনেরো', 'বিশটি', 'বিশটা', 'বিশবার', 'ত্রিশ', 'চল্লিশ', 'পঞ্চাশ', 'অর্ধেক', 'আধা', 'দেড়', 'আড়াই',
        'দ্বিগুণ', 'একবার', 'ডোজ', 'মাত্রা', 'ট্যাবলেট', 'বড়ি', 'পিল', 'ক্যাপসুল', 'সিরাপ', 'ইনজেকশন', 'ইনহেলার', 'ইনসুলিন', 'মিলিগ্রাম', 'মিগ্রা', 'এমজি', 'মিলি', 'এমএল', 'ফোঁটা', 'চামচ', 'ওষুধ', 'ঔষধ',
        'অ্যান্টিবায়োটিক', 'এন্টিবায়োটিক', 'স্টেরয়েড', 'ব্যথানাশক', 'প্যারাসিটামল', 'নাপা',
    ];

    /** Turned round, a "no" is the opposite: there have to be as many as before. */
    private const array NO = ['no', 'not', 'never', 'dont', 'doesnt', 'cannot', 'cant', 'shouldnt', 'mustnt', 'avoid', 'without', 'না', 'নয়', 'নেই', 'নাই', 'নি', 'ছাড়া', 'বিনা', 'এড়িয়ে'];

    /** Where to go and how fast: what stands in the one must stand in the other. */
    private const array WHERE_TO = [
        ['doctor', 'doctors', 'ডাক্তার', 'চিকিৎসক'], ['hospital', 'hospitals', 'হাসপাতাল'], ['emergency', 'জরুরি', 'জরুরী'], ['ambulance', 'অ্যাম্বুলেন্স'],
        ['immediately', 'now', 'urgently', 'এখনই', 'এক্ষুনি', 'সঙ্গে সঙ্গে'],
    ];

    /** Nothing to press, and no mark of a page. */
    private const string AN_ADDRESS = '~[<>@{}\[\]]|https?|www\.|\.com|\.bd~i';

    public function __construct(private DangerWords $dangers) {}

    /** The words of the AI when they pass, else null. */
    public function passed(string $approved, mixed $said): ?string
    {
        if (! is_string($said) || preg_match(self::AN_ADDRESS, $said) === 1) {
            return null;
        }
        $said = trim(mb_scrub($said, 'UTF-8'));
        [$old, $new] = [self::plain($approved), self::plain($said)];

        return self::hasItsLength($approved, $said) && self::isBangla($approved) === self::isBangla($said) && self::numbers($old) === self::numbers($new)
            && self::addsNoWord($old, $new) && self::count(self::NO, $old) === self::count(self::NO, $new) && self::sendsToTheSame($old, $new)
            && (NeverWords::in($said) === null || NeverWords::in($approved) !== null) && $this->dangers->signsIn($approved) === $this->dangers->signsIn($said)
            && ! self::namesAMedicine($old, $new) ? $said : null;
    }

    private static function plain(string $text): string
    {
        return DangerWords::plain(strtr($text, self::DIGITS));
    }

    private static function hasItsLength(string $approved, string $said): bool
    {
        $percent = intdiv(mb_strlen($said) * 100, max(1, mb_strlen($approved)));

        return $percent >= self::SHORTEST && $percent <= self::LONGEST;
    }

    private static function isBangla(string $text): bool
    {
        return preg_match_all('/\p{Bengali}/u', $text) > preg_match_all('/\p{Latin}/u', $text);
    }

    /** @return list<string> */
    private static function numbers(string $plain): array
    {
        preg_match_all('/\p{N}+/u', $plain, $found);
        $numbers = array_values(array_unique($found[0]));
        sort($numbers, SORT_STRING);

        return $numbers;
    }

    private static function addsNoWord(string $old, string $new): bool
    {
        return array_all(self::NEW_WORDS, static fn (string $word): bool => ! self::has($word, $new) || self::has($word, $old));
    }

    private static function has(string $word, string $plain): bool
    {
        $word = DangerWords::plain($word);

        return str_contains(" {$plain} ", preg_match('/\A[a-z]/', $word) === 1 ? " {$word} " : " {$word}");
    }

    /** @param  list<string>  $words */
    private static function count(array $words, string $plain): int
    {
        return count(array_intersect(explode(' ', $plain), array_map(DangerWords::plain(...), $words)));
    }

    private static function sendsToTheSame(string $old, string $new): bool
    {
        $in = static fn (array $words, string $plain): bool => array_any($words, static fn (string $word): bool => self::has($word, $plain));

        return array_all(self::WHERE_TO, static fn (array $words): bool => $in($words, $old) === $in($words, $new));
    }

    /** Only words that are new, against the first word of a brand and every longer word of what is in a medicine. */
    private static function namesAMedicine(string $old, string $new): bool
    {
        $words = array_values(array_filter(array_diff(explode(' ', $new), explode(' ', $old)), static fn (string $word): bool => preg_match('/\A[a-z][a-z0-9]{2,}\z/', $word) === 1));
        $long = array_values(array_filter($words, static fn (string $word): bool => strlen($word) >= 5));
        $first = "(regexp_split_to_array(lower(brand_name), '[^[:alnum:]]+'))[1]";

        return ($words !== [] && DB::table('medicines')->whereIn(DB::raw($first), $words)->exists())
            || ($long !== [] && DB::table('ingredients')->whereRaw("regexp_split_to_array(lower(name), '[^[:alnum:]]+') && ?::text[]", ['{'.implode(',', $long).'}'])->exists());
    }
}
