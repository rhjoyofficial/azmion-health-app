<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Texts;

use Illuminate\Support\Facades\DB;
use Normalizer;

/**
 * Words that may not stand in a text that leaves the app (plan-WP-15 decision 10): an SMS lies on a locked screen that others see.
 * Every speciality in both languages, every generic name of our medicine list, and a short list. It is a net for mistakes, not for
 * bad will: an admin reads every text as well.
 *
 * It asks the tables and not the models of the two other modules, which are of those modules alone (as Messages\LoginThatPaid does).
 */
final class FixedWords
{
    /** Beginnings of words. "Prescription" is not here: plan-WP-17 has texts that must say it. */
    private const array BEGINNINGS = [
        'test', 'result', 'pregnan', 'report', 'disease', 'diagnos', 'medicine', 'complain',
        'পরীক্ষা', 'রিপোর্ট', 'গর্ভ', 'ওষুধ', 'ঔষধ', 'অভিযোগ',
    ];

    /** Illness, but not the word for a patient, which begins the same way. */
    private const string ILLNESS = 'রোগ(?!ী)';

    private const string START = '(?<![\p{L}\p{M}\p{N}])';

    /** A name in Latin letters is a whole word, also in the plural ("ENT" is not in "enter"); Bangla puts its endings on the word. */
    private const string END = '(?:(?<=\p{Bengali})|s?(?![\p{L}\p{M}\p{N}]))';

    /** @var list<string>|null read once for a list of many texts */
    private ?array $medicines = null;

    /** The first such word in the text, as it stands on our list; null: none. */
    public function firstIn(string $text): ?string
    {
        $text = self::plain($text);
        foreach (self::BEGINNINGS as $word) {
            if (preg_match('/'.self::START.self::plain($word).'/u', $text) === 1) {
                return $word;
            }
        }
        if (preg_match('/'.self::START.self::ILLNESS.'/u', $text) === 1) {
            return 'রোগ';
        }

        return self::named($text, $this->names());
    }

    /** The first generic name of our medicine list in the text; null: none. For a word that somebody else wrote (a review). */
    public function medicineIn(string $text): ?string
    {
        return self::named(self::plain($text), $this->medicines ??= iterator_to_array($this->generics(), false));
    }

    /** @param  iterable<string>  $names */
    private static function named(string $text, iterable $names): ?string
    {
        foreach ($names as $name) {
            $plain = self::plain($name);
            // A short look first: the list of medicines is long, and nearly none of it stands in a text.
            if (mb_strlen($plain) >= 3 && str_contains($text, $plain) && preg_match('/'.self::START.preg_quote($plain, '/').self::END.'/u', $text) === 1) {
                return $name;
            }
        }

        return null;
    }

    /** @return iterable<string> */
    private function names(): iterable
    {
        foreach (DB::table('specialities')->orderBy('id')->get(['name_en', 'name_bn']) as $speciality) {
            yield (string) $speciality->name_en;
            yield (string) $speciality->name_bn;
        }
        yield from $this->generics();
    }

    /** @return iterable<string> */
    private function generics(): iterable
    {
        foreach (DB::table('medicines')->distinct()->orderBy('generic_name')->pluck('generic_name') as $generic) {
            // "Amoxicillin + Clavulanic Acid (as Potassium)" is two names.
            foreach (explode('+', (string) preg_replace('/\([^)]*\)/u', ' ', (string) $generic)) as $one) {
                yield trim($one);
            }
        }
    }

    /** Small letters, one way of writing a letter with a dot, no joiners, one blank between words. */
    private static function plain(string $text): string
    {
        $text = (string) preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', '', $text);
        $text = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;

        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }
}
