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
     * @return list<Line>
     */
    public function match(string $consultId, array $lines): array
    {
        $heard = [];
        foreach ($lines as $place => $line) {
            if (isset($line['more']['medicine'])) {
                $heard[$place] = ['name' => $line['more']['medicine']['heard_name'], 'strength' => $line['more']['medicine']['strength'], 'days' => $line['more']['medicine']['days']];
            }
        }
        foreach ($heard === [] ? [] : $this->check->of($consultId, $heard) as $place => $found) {
            $medicine = $lines[$place]['more']['medicine'] ?? [];
            // Several strengths, a finding of the checker, or nobody but the patient named it: the doctor looks twice.
            $isDoubtful = $found['state'] === 'several' || ($found['says'] !== [] && ! $found['isForbidden']) || ($medicine['by_doctor'] ?? false) !== true;
            $lines[$place]['flags'] = [...($lines[$place]['flags'] ?? []), ...($found['state'] === 'unknown' ? ['not_in_list'] : []), ...($found['isForbidden'] ? ['not_allowed'] : []), ...($isDoubtful ? ['warning'] : [])];
            $lines[$place]['more']['medicine'] = [...$medicine, 'medicine_id' => $found['medicineId'], 'name' => $found['name'], 'says' => $found['says']];
        }

        return array_values($lines);
    }

    public function asksPregnancy(string $personId): bool
    {
        return $this->check->asksPregnancy($personId);
    }
}
