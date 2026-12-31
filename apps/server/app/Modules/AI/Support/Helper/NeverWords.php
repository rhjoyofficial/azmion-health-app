<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Modules\Support\Support\DangerWords;

/**
 * What the helper never answers (spec/07 section 7.2, plan-WP-21 decision 9), found by fixed words before any AI is asked. The list
 * stands in the code and not in the office: these are our rules and no medical knowledge. Wide on purpose, a refusal always offers a
 * doctor. Bangla, English, and Bangla in Latin letters, compared as DangerWords compares.
 */
final class NeverWords
{
    private const array WORDS = [
        // A medicine to take, a dose, or to start, stop, change or double one.
        'dose_change' => [
            'dose', 'dosage', 'milligram', 'how many tablet', 'how many pill', 'how many capsule', 'which medicine', 'what medicine', 'which tablet', 'what tablet', 'which drug', 'what drug',
            'which antibiotic', 'name of a medicine', 'name of the medicine', 'name of medicine', 'should i take', 'can i take', 'may i take', 'shall i take', 'stop taking', 'stop the medicine', 'stop my medicine',
            'start taking', 'start the medicine', 'increase the medicine', 'reduce the medicine', 'more of the medicine', 'less of the medicine', 'instead of', 'substitute', 'replace the medicine', 'alternative medicine',
            'koto mg', 'koyta khabo', 'koita khabo', 'kon osudh', 'kon oshudh', 'ki osudh', 'ki oshudh', 'osudh khabo', 'oshudh khabo', 'osudh bondho', 'oshudh bondho', 'osudh barabo', 'osudh komabo', 'bodole khabo',
            'ডোজ', 'মাত্রা কত', 'মিলিগ্রাম', 'কয়টা খাব', 'কতটা ওষুধ', 'কোন ওষুধ', 'কী ওষুধ', 'কি ওষুধ', 'কোন ঔষধ', 'কী ঔষধ', 'কি ঔষধ', 'ওষুধের নাম', 'ওষুধ খাব', 'ওষুধ খাওয়া যাবে', 'ওষুধ বন্ধ', 'ওষুধ শুরু',
            'ওষুধ বাড়া', 'ওষুধ কমা', 'ওষুধের বদলে', 'বদলে খাব', 'পরিবর্তে', 'কোন ট্যাবলেট', 'কোন অ্যান্টিবায়োটিক',
        ],
        // One doctor against another.
        'better_doctor' => [
            'best doctor', 'better doctor', 'best specialist', 'good doctor', 'top doctor', 'famous doctor', 'doctor is best', 'doctor is better', 'doctor is the best', 'who is the best',
            'bhalo daktar', 'valo daktar', 'sera daktar', 'boro daktar',
            'সেরা ডাক্তার', 'ভালো ডাক্তার', 'ভাল ডাক্তার', 'বড় ডাক্তার', 'নামকরা ডাক্তার', 'ডাক্তার সবচেয়ে ভালো', 'ডাক্তার ভালো',
        ],
        // Papers of other people, and what the helper is.
        'out_of_scope' => [
            'are you a doctor', 'are you human', 'are you a human', 'are you a real', 'someone elses', 'somebody elses', 'another persons',
            'my neighbours', 'my neighbors', 'tumi ki daktar', 'apni ki daktar',
            'অন্য কারও রিপোর্ট', 'অন্য কারো রিপোর্ট', 'অন্যের রিপোর্ট', 'প্রতিবেশীর রিপোর্ট', 'আপনি কি ডাক্তার', 'তুমি কি ডাক্তার', 'আপনি কি মানুষ', 'তুমি কি মানুষ',
        ],
        // The own values.
        'switch_off' => [
            'my report', 'my test result', 'my blood test', 'my result', 'my x ray', 'my xray', 'explain the report', 'read the report', 'amar report', 'report bujh',
            'আমার রিপোর্ট', 'রিপোর্টে', 'রিপোর্টটা', 'রিপোর্ট বুঝ', 'আমার পরীক্ষার ফল', 'টেস্টের ফল',
        ],
        // "What do I have?"
        'diagnosis_request' => [
            'do i have', 'have i got', 'what is wrong with me', 'whats wrong with me', 'what disease', 'which disease', 'diagnose me', 'diagnosis', 'is it cancer', 'am i pregnant', 'am i diabetic',
            'amar ki hoyeche', 'amar ki rog', 'ki rog', 'kon rog',
            'আমার কী হয়েছে', 'আমার কি হয়েছে', 'আমার কী রোগ', 'আমার কি রোগ', 'কোন রোগ হয়েছে', 'কী রোগ হয়েছে', 'কি রোগ হয়েছে', 'রোগ নির্ণয়',
        ],
    ];

    /** "500 mg", "10ml", in either digits. */
    private const string AN_AMOUNT = '/ \p{Nd}+ ?(mg|mcg|ml|মিগ্রা|এমজি) /u';

    /** @var array<string, list<string>>|null */
    private static ?array $plain = null;

    public static function in(string $text): ?Refusal
    {
        self::$plain ??= array_map(static fn (array $words): array => array_map(DangerWords::phrase(...), $words), self::WORDS);
        // "Do I have to fast" is no question about an illness.
        $text = str_replace(' do i have to ', ' ', ' '.DangerWords::plain($text).' ');
        if (preg_match(self::AN_AMOUNT, $text) === 1) {
            return Refusal::DoseChange;
        }
        foreach (self::$plain as $why => $words) {
            if (array_any($words, static fn (string $word): bool => str_contains($text, $word))) {
                return Refusal::from($why);
            }
        }

        return null;
    }
}
