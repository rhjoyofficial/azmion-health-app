<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

/**
 * Did the doctor perhaps say NOT to take it? A name that is said in "stop Napa" or "Napa ar khaben na" stands in the talk as well as one
 * in "take Napa" (order of 31 Dec). Such a medicine is never proposed as a line of a prescription. It looks at everything the doctor said,
 * not only at what the AI cites, and when in doubt the answer is yes: then the doctor reads the sentence and writes by hand.
 *
 * @phpstan-type Sentence array{line: string, words: string}
 */
final readonly class Forbidden
{
    /** Whole words. "নয়" is also nine: see isNo(). */
    private const array NO = [
        'not', 'no', 'never', 'don', 'dont', 'cannot', 't', 'without', 'instead', 'না', 'নয়', 'নাই', 'নেই', 'na', 'naa', 'nah', 'nai', 'nei', 'noy',
    ];

    private const array STOP = [
        'stop', 'stopped', 'stopping', 'avoid', 'discontinue', 'skip', 'quit', 'off', 'বন্ধ', 'বাদ', 'নিষেধ', 'নিষিদ্ধ', 'বারণ', 'থামান', 'থামাবেন', 'ছাড়ুন', 'ছেড়ে',
        'bondho', 'bondo', 'bandho', 'bondh', 'bandh', 'nishedh', 'nished', 'baron', 'thaman', 'chere',
    ];

    /** Written as one word: "খাবেননা", "khabenna". And "bad din": leave it out. */
    private const string NO_AT_END = '/ (?:\S+(?:বেন|বে|বো|বা)না|\S+be?nna|\S+bena|bad (?:din|diben|den|dao|dite|dilam)) /u';

    /** About taking a medicine, in any form of the word. */
    private const string TAKING = '/ (?:take|taking|use|using|eat|have|give|continue|start|swallow|need|medicines?|tablets?|খা\S*|নেবেন|নিবেন|নেওয়া|দেবেন|দিবেন|দেওয়া|চালাবেন|চলবে|ব্যবহার|লাগবে|দরকার|প্রয়োজন|ওষুধ|ঔষধ|kha\S*|khe\S*|neben|niben|neoa|newa|diben|deben|chalaben|cholbe|bebohar|lagbe|dorkar|proyojon|osudh?|oshudh?) /u';

    private const string THIS_ONE = '/ (?:this|that|it|these|এটা|এইটা|ওটা|এগুলো|eta|eita|ota|egula|egulo) /u';

    /** Says no to a worry, not to a medicine. */
    private const string HARMLESS = '/ (?:(?:do not|don t|dont|no need to) (?:worry|be afraid)|no (?:problem|worries)|(?:চিন্তা|ভয়|টেনশন) (?:করবেন|পাবেন|করবে|পাবে) না|(?:চিন্তা|ভয়|সমস্যা|অসুবিধা) (?:নেই|নাই)|(?:chinta|tension|bhoy|voy) (?:korben|paben|koren) na|(?:chinta|bhoy|voy|somossa|shomossha|problem) (?:nai|nei)) /u';

    private const string DAYS_AFTER = '/ নয় (?=দিন|সপ্তাহ|মাস|ঘণ্টা|ঘন্টা|বার)/u';

    /** @var list<Sentence> what the doctor said, in its order */
    private array $doctor;

    /** @var array<string, list<Sentence>> by the line, whoever spoke */
    private array $byLine;

    /** @param  array<int, array{id: string, speaker: string, text: string, ...}>  $talk */
    public function __construct(array $talk)
    {
        $byLine = $doctor = [];
        foreach ($talk as $line) {
            $byLine[$line['id']] = self::sentences($line);
            if ($line['speaker'] === 'doctor') {
                array_push($doctor, ...$byLine[$line['id']]);
            }
        }
        $this->byLine = $byLine;
        $this->doctor = $doctor;
    }

    /**
     * The lines that may forbid a medicine of these names.
     *
     * @param  list<string>  $names
     * @param  list<string>  $cited  the lines the AI gives as its source
     * @param  bool  $isDoctors  the doctor named it: then what others say about it does not count
     * @return list<string> ids of lines
     */
    public function lines(array $names, array $cited, bool $isDoctors): array
    {
        $names = array_values(array_filter(array_map(SaidWords::words(...), $names), SaidWords::isLongEnough(...)));
        $found = [];
        foreach ($this->doctor as $place => $sentence) {
            if (! self::has($sentence['words'], $names)) {
                // "Don't take this one. Napa."
                $next = $this->doctor[$place + 1] ?? null;
                if ($next !== null && $next['line'] === $sentence['line'] && self::has($next['words'], $names) && self::stopsTaking($sentence['words']) && preg_match(SaidWords::normal(self::THIS_ONE), $sentence['words']) === 1) {
                    $found[] = $sentence['line'];
                }

                continue;
            }
            if (self::saysNo(self::without($sentence['words'], $names))) {
                $found[] = $sentence['line'];
            }
            // "You have Napa. Don't take it any more."
            $next = $this->doctor[$place + 1] ?? null;
            if ($next !== null && ! self::has($next['words'], $names) && self::stopsTaking($next['words'])) {
                $found[] = $next['line'];
            }
        }
        foreach ($cited as $id) {
            $sentences = $this->byLine[$id] ?? [];
            $isNamed = array_any($sentences, static fn (array $one): bool => self::has($one['words'], $names));
            $isByDoctor = array_any($this->doctor, static fn (array $one): bool => $one['line'] === $id);
            foreach ($sentences as $sentence) {
                // A name in other letters is not known again, so a cited "no" of the doctor counts without it.
                if (($isByDoctor && ! $isNamed && self::stopsTaking($sentence['words']))
                    || (! $isByDoctor && ! $isDoctors && self::has($sentence['words'], $names) && self::saysNo(self::without($sentence['words'], $names)))) {
                    $found[] = $id;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /** @param  list<string>  $names */
    private static function has(string $words, array $names): bool
    {
        return array_any($names, static fn (string $name): bool => str_contains($words, $name));
    }

    /**
     * A name may have a "no" of its own.
     *
     * @param  list<string>  $names
     */
    private static function without(string $words, array $names): string
    {
        return str_replace($names, ' ', $words);
    }

    private static function stopsTaking(string $words): bool
    {
        return self::hasWord($words, self::STOP) || (self::saysNo($words) && preg_match(SaidWords::normal(self::TAKING), $words) === 1);
    }

    private static function saysNo(string $words): bool
    {
        return self::hasWord($words, [...self::NO, ...self::STOP]) || preg_match(SaidWords::normal(self::NO_AT_END), $words) === 1;
    }

    /** @param  list<string>  $some */
    private static function hasWord(string $words, array $some): bool
    {
        return array_any($some, static fn (string $one): bool => str_contains($words, ' '.SaidWords::normal($one).' '));
    }

    /**
     * @param  array{id: string, text: string, ...}  $line
     * @return list<Sentence>
     */
    private static function sentences(array $line): array
    {
        // A dot between digits or inside "মি.গ্রা." ends nothing: only one with white space or the end behind it.
        $parts = preg_split('/[।!?;\n]+|\.(?=\s|$)/u', $line['text']) ?: [];
        $sentences = [];
        foreach ($parts as $part) {
            $words = (string) preg_replace([SaidWords::normal(self::HARMLESS), SaidWords::normal(self::DAYS_AFTER)], ' ', SaidWords::words($part));
            if (trim($words) !== '') {
                $sentences[] = ['line' => $line['id'], 'words' => $words];
            }
        }

        return $sentences;
    }
}
