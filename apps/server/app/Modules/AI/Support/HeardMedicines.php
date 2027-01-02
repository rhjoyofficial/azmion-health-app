<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Modules\AI\Contracts\UnreadableAnswer;
use App\Modules\Prescriptions\Checks\CheckHeard;

/**
 * Medicines that were heard in a call, held against our own list and the rules of the medical lead (plan-WP-20 decision 18). Nothing is
 * guessed: a name that is not exactly on the list stays a word that was heard, and what was not said stays empty.
 *
 * @phpstan-import-type Line from Drafts
 * @phpstan-import-type HeardFound from CheckHeard
 */
final class HeardMedicines
{
    /** `ai_draft_items.section`: the doctor may have said not to take it. Never a line of a prescription; the page shows the sentence. */
    public const string NOT_TO_TAKE = 'not_to_take';

    private const int LONGEST_NAME = 200;

    private const int LONGEST = 60;

    private const int MOST_DAYS = 365;

    public function __construct(private readonly CheckHeard $check) {}

    /**
     * @return array{heard_name: string, strength: string|null, dose: string|null, times: string|null, days: int|null}
     *
     * @throws UnreadableAnswer
     */
    public static function read(mixed $medicine): array
    {
        if (! is_array($medicine)) {
            throw new UnreadableAnswer('medicine');
        }
        /** @var array<string, mixed> $one */
        $one = AnswerForm::rows(['medicine' => [$medicine]], 'medicine', 1, ['heard_name', 'strength', 'dose', 'times', 'days'])[0];
        $said = static fn (string $name): ?string => $one[$name] === null ? null : AnswerForm::text($one, $name, self::LONGEST);
        $days = $one['days'] === null ? null : AnswerForm::number($one, 'days', self::MOST_DAYS);

        return ['heard_name' => AnswerForm::text($one, 'heard_name', self::LONGEST_NAME), 'strength' => $said('strength'), 'dose' => $said('dose'), 'times' => $said('times'),
            'days' => $days === 0 ? throw new UnreadableAnswer('days') : $days];
    }

    /**
     * @param  list<Line>  $lines
     * @param  list<list<array{id: string, speaker: string, text: string, ...}>>  $cited  the lines of the talk each of them names
     * @param  array<int, array{id: string, speaker: string, text: string, ...}>  $talk  all of it
     * @return list<Line>
     */
    public function match(string $consultId, array $lines, array $cited, array $talk): array
    {
        $forbidden = new Forbidden($talk);
        $heard = $medicines = $done = [];
        foreach ($lines as $place => $line) {
            if (! isset($line['more']['medicine'])) {
                continue;
            }
            ['medicine' => $medicine, 'names' => $names] = $this->proven($line['more']['medicine'], $cited[$place]);
            $against = $forbidden->lines($names, array_column($cited[$place], 'id'), $medicine['by_doctor']);
            // The words of the AI around it are not kept: a name or a number in them would stand there unproven.
            $lines[$place]['text'] = $medicine['heard_name'];
            if ($against !== []) {
                $lines[$place] = ['section' => self::NOT_TO_TAKE, 'segments' => array_values(array_unique([...$against, ...array_column($cited[$place], 'id')])),
                    'flags' => self::flags($line, ['warning']), 'more' => []] + $lines[$place];
            } else {
                $medicines[$place] = $medicine;
                $heard[$place] = ['name' => $medicine['heard_name'], 'strength' => $medicine['strength'], 'days' => $medicine['days']];
            }
        }
        $checked = $heard === [] ? [] : $this->check->of($consultId, $heard);
        foreach ($lines as $place => $line) {
            $done[] = isset($checked[$place], $medicines[$place]) ? self::line($line, $medicines[$place], $checked[$place]) : $line;
        }

        return $done;
    }

    /**
     * @param  Line  $line
     * @param  array<string, mixed>  $medicine
     * @param  HeardFound  $found
     * @return Line
     */
    private static function line(array $line, array $medicine, array $found): array
    {
        // Several strengths, a finding of the checker, or not proven to be the doctor's own words: the doctor looks twice.
        $isDoubtful = $found['state'] === 'several' || ($found['says'] !== [] && ! $found['isForbidden']) || $medicine['by_doctor'] !== true || $medicine['unclear'] !== [];

        return [
            'section' => $line['section'], 'text' => $line['text'], 'sure' => $line['sure'], 'sources' => $line['sources'], 'segments' => $line['segments'] ?? [],
            'flags' => self::flags($line, [...($found['state'] === 'unknown' ? ['not_in_list'] : []), ...($found['isForbidden'] ? ['not_allowed'] : []), ...($isDoubtful ? ['warning'] : [])]),
            'more' => ['medicine' => [...$medicine, 'medicine_id' => $found['medicineId'], 'name' => $found['name'], 'says' => $found['says']]],
        ];
    }

    /**
     * @param  Line  $line
     * @param  list<string>  $more
     * @return list<string>
     */
    private static function flags(array $line, array $more): array
    {
        return array_values(array_unique([...array_diff($line['flags'] ?? [], $more), ...$more]));
    }

    /**
     * Whose words are these? The doctor's when their own line has the name, or the name of what is in it. Then every value must stand in a
     * line of the doctor too; else it must stand in one of the cited lines. What stands in none is left out and named.
     *
     * @param  array<string, mixed>  $medicine
     * @param  list<array{speaker: string, text: string, ...}>  $cited
     * @return array{medicine: array<string, mixed>, names: list<string>}
     */
    private function proven(array $medicine, array $cited): array
    {
        $doctor = new SaidWords(array_column(array_filter($cited, static fn (array $one): bool => $one['speaker'] === 'doctor'), 'text'));
        $known = $this->check->names($medicine['heard_name']);
        // "Napa Extra" is not "Napa".
        $names = [$medicine['heard_name'], ...$known['names']];
        $isDoctors = array_any($names, $doctor->hasName(...)) && ! array_any($known['longer'], $doctor->hasName(...));
        $said = $isDoctors ? $doctor : new SaidWords(array_column($cited, 'text'));
        $unclear = [];
        foreach (['strength', 'dose', 'times', 'days'] as $name) {
            $value = $medicine[$name];
            if ($value !== null && ! (is_int($value) ? $said->hasDays($value) : $said->hasValue($value))) {
                $medicine[$name] = null;
                $unclear[] = $name;
            }
        }

        return ['medicine' => [...$medicine, 'by_doctor' => $isDoctors, 'unclear' => $unclear], 'names' => $names];
    }

    public function asksPregnancy(string $personId): bool
    {
        return $this->check->asksPregnancy($personId);
    }
}
