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
 */
final class HeardMedicines
{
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
     * @param  list<list<array{speaker: string, text: string, ...}>>  $cited  the lines of the talk each of them names
     * @return list<Line>
     */
    public function match(string $consultId, array $lines, array $cited): array
    {
        $heard = [];
        foreach ($lines as $place => $line) {
            if (isset($line['more']['medicine'])) {
                $medicine = $this->proven($line['more']['medicine'], $cited[$place]);
                // The words of the AI around it are not kept: a name or a number in them would stand there unproven.
                $lines[$place]['text'] = $medicine['heard_name'];
                $lines[$place]['more']['medicine'] = $medicine;
                $heard[$place] = ['name' => $medicine['heard_name'], 'strength' => $medicine['strength'], 'days' => $medicine['days']];
            }
        }
        foreach ($heard === [] ? [] : $this->check->of($consultId, $heard) as $place => $found) {
            $medicine = $lines[$place]['more']['medicine'] ?? [];
            // Several strengths, a finding of the checker, or not proven to be the doctor's own words: the doctor looks twice.
            $isDoubtful = $found['state'] === 'several' || ($found['says'] !== [] && ! $found['isForbidden']) || $medicine['by_doctor'] !== true || $medicine['unclear'] !== [];
            $lines[$place]['flags'] = array_values(array_unique([...($lines[$place]['flags'] ?? []), ...($found['state'] === 'unknown' ? ['not_in_list'] : []),
                ...($found['isForbidden'] ? ['not_allowed'] : []), ...($isDoubtful ? ['warning'] : [])]));
            $lines[$place]['more']['medicine'] = [...$medicine, 'medicine_id' => $found['medicineId'], 'name' => $found['name'], 'says' => $found['says']];
        }

        return array_values($lines);
    }

    /**
     * Whose words are these? The doctor's when their own line has the name, or the name of what is in it. Then every value must stand in a
     * line of the doctor too; else it must stand in one of the cited lines. What stands in none is left out and named.
     *
     * @param  array<string, mixed>  $medicine
     * @param  list<array{speaker: string, text: string, ...}>  $cited
     * @return array<string, mixed>
     */
    private function proven(array $medicine, array $cited): array
    {
        $doctor = new SaidWords(array_column(array_filter($cited, static fn (array $one): bool => $one['speaker'] === 'doctor'), 'text'));
        $known = $this->check->names($medicine['heard_name']);
        // "Napa Extra" is not "Napa".
        $isDoctors = array_any([$medicine['heard_name'], ...$known['names']], $doctor->hasName(...)) && ! array_any($known['longer'], $doctor->hasName(...));
        $said = $isDoctors ? $doctor : new SaidWords(array_column($cited, 'text'));
        $unclear = [];
        foreach (['strength', 'dose', 'times', 'days'] as $name) {
            $value = $medicine[$name];
            if ($value !== null && ! (is_int($value) ? $said->hasDays($value) : $said->hasValue($value))) {
                $medicine[$name] = null;
                $unclear[] = $name;
            }
        }

        return [...$medicine, 'by_doctor' => $isDoctors, 'unclear' => $unclear];
    }

    public function asksPregnancy(string $personId): bool
    {
        return $this->check->asksPregnancy($personId);
    }
}
