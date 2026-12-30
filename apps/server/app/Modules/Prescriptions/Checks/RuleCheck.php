<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

use App\Modules\Prescriptions\Enums\ScheduleKind;
use App\Modules\Prescriptions\Support\DoseLine;
use App\Modules\Prescriptions\Support\RxText;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * The rules of the medical lead (spec/08 3.4, plan-WP-17 decisions 9, 11 to 13): each content of each line against every row that names
 * it, and the medicine itself. A row speaks when ALL its conditions hold. What a rule means comes only from the row. The strongest
 * outcome wins, because a stop stops, and every reason is shown. A content without any row is "not sorted", never "allowed".
 */
final class RuleCheck
{
    /** @return list<Finding> */
    public function findings(CheckedCase $case): array
    {
        $findings = [];
        foreach ($case->lines as $line) {
            foreach ($line->contents as $content) {
                $rows = array_filter($case->rules, static fn (RuleRow $row): bool => $row->content === $content->name);
                if ($rows === [] && ! $content->neverRemote) {
                    $findings[] = Finding::say("unsorted:{$content->id}", 'not_checked', $case->isPractice ? Level::Quiet : Level::Stop, $line->id, 'unsorted', ['content' => $content->name]);
                }
                array_push($findings, ...$this->fired($rows, $case, $line, $content));
            }
            if ($line->medicineId !== null) {
                array_push($findings, ...$this->fired(array_filter($case->rules, static fn (RuleRow $row): bool => $row->medicineId === $line->medicineId), $case, $line, null));
            }
        }

        return $findings;
    }

    /**
     * @param  array<int, RuleRow>  $rows
     * @return list<Finding>
     */
    private function fired(array $rows, CheckedCase $case, CheckedLine $line, ?Content $content): array
    {
        $found = [];
        foreach ($rows as $row) {
            if ($row->outcome === 'allow' || ! $this->holds($row->when, $case, $line, $content)) {
                continue;
            }
            $said = $row->reasonEn ?? $row->tag;
            $values = ['content' => $content === null ? $line->name : $content->name];
            // BMDC means a visit in person; our "follow-up" only says that they met on Dorodi (decision 12). So the doctor is asked.
            $asks = $row->outcome === 'warn' && $row->tag === 'B1' ? 'in_person' : null;
            $found[] = new Finding(
                "rule:{$row->id}", 'rule', $row->outcome === 'refuse' ? Level::Stop : Level::Tick, $line->id,
                RxText::in('bn', 'rx_check.rule', [...$values, 'reason' => $row->reasonBn ?? $said]),
                RxText::in('en', 'rx_check.rule', [...$values, 'reason' => $said]),
                $asks, $row->outcome === 'refuse',
            );
        }

        return $found;
    }

    /** @param  array<string, mixed>  $when */
    private function holds(array $when, CheckedCase $case, CheckedLine $line, ?Content $content): bool
    {
        foreach ($when as $key => $value) {
            $holds = match ($key) {
                'mode' => $case->mode === $value,
                'video_seconds_below' => $case->videoSeconds < ($value === 'setting' ? $case->videoSecondsNeeded : (int) $value),
                'label' => $case->label === $value,
                'label_not' => $case->label !== $value,
                'requires_prior_rx_days' => ! $line->priorConfirmed && ! $this->hadBefore($case, $line, $content, (int) $value),
                // An age nobody knows counts against the medicine; it is asked before the signature (decision 7).
                'age_below' => $case->ageYears === null || $case->ageYears < (int) $value,
                'age_at_least' => $case->ageYears === null || $case->ageYears >= (int) $value,
                'pregnancy' => $case->facts->countsAsPregnant() === $value,
                'max_days' => ($days = $this->daysOf($line->dose, $case)) === null || $days > (int) $value,
                'weekly_only' => $line->dose->kind !== ScheduleKind::Weekly,
                default => throw new LogicException("The checker does not know the condition \"{$key}\"."),
            };
            if (! $holds) {
                return false;
            }
        }

        return true;
    }

    private function hadBefore(CheckedCase $case, CheckedLine $line, ?Content $content, int $days): bool
    {
        $since = CarbonImmutable::parse($case->today, 'UTC')->subDays($days)->toDateString();
        $wanted = $content === null ? $line->contents : [$content];

        return $wanted !== [] && array_all($wanted, static fn (Content $one): bool => ($case->priorDays[$one->id] ?? '') >= $since);
    }

    /** How long it is taken; null: nobody knows. */
    private function daysOf(DoseLine $dose, CheckedCase $case): ?int
    {
        return match (true) {
            $dose->kind === ScheduleKind::Once => 1,
            $dose->untilNextVisit => $case->visitAfterDays,
            default => $dose->days,
        };
    }
}
