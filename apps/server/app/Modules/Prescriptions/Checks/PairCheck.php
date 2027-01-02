<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

use App\Modules\Prescriptions\Support\RxText;

/**
 * The same content twice, and two contents that do not go together (plan-WP-17 decision 17): inside this prescription, and against what
 * still runs for this person and the doctor may read.
 */
final class PairCheck
{
    /** @return list<Finding> */
    public function findings(CheckedCase $case): array
    {
        $findings = [];
        foreach ($case->lines as $i => $line) {
            foreach (array_slice($case->lines, $i + 1) as $later) {
                if (! $this->isOneCourse($case, $line, $later)) {
                    foreach (self::shared($line->contents, $later->contents) as $content) {
                        $findings[] = Finding::say("double:{$content->id}", 'duplicate', Level::Serious, $later->id, 'double', ['content' => $content->name, 'other' => $line->name]);
                    }
                }
                foreach ($this->pairs($case, $line->contents, $later->contents) as $pair) {
                    $findings[] = $this->pairFinding($pair, $later, $line->name, 'pair');
                }
            }
            foreach ($case->running as $other) {
                if ($other->shownNoteId !== null) {
                    $findings = [...$findings, ...$this->shown($case, $line, $other, $other->shownNoteId)];

                    continue;
                }
                $values = ['other' => $other->name, 'number' => $other->number];
                foreach (self::shared($line->contents, $other->contents) as $content) {
                    $findings[] = Finding::say("double:{$content->id}:{$other->itemId}", 'duplicate', Level::Serious, $line->id, 'double_running', [...$values, 'content' => $content->name]);
                }
                foreach ($this->pairs($case, $line->contents, $other->contents) as $pair) {
                    $findings[] = $this->pairFinding($pair, $line, $other->name, 'pair_running', $other);
                }
            }
        }

        return $findings;
    }

    /**
     * Against a private medicine that the patient has shown to this doctor: one finding for the line, however many reasons there are. Its code
     * and its kind say neither which medicine it is nor whether it is the same one, because both stand open in the database.
     *
     * @return list<Finding>
     */
    private function shown(CheckedCase $case, CheckedLine $line, RunningLine $other, string $noteId): array
    {
        $shared = self::shared($line->contents, $other->contents);
        $pairs = $this->pairs($case, $line->contents, $other->contents);
        if ($shared === [] && $pairs === []) {
            return [];
        }
        $say = static fn (string $locale): string => implode(' ', [
            ...array_map(static fn (Content $one): string => RxText::in($locale, 'rx_check.double_shown', ['content' => $one->name, 'other' => $other->name]), $shared),
            ...array_map(static fn (PairRow $pair): string => RxText::in($locale, 'rx_check.pair_shown', ['a' => $pair->a, 'b' => $pair->b, 'other' => $other->name,
                'text' => $locale === 'bn' ? $pair->textBn ?? $pair->textEn : $pair->textEn]), $pairs),
        ]);
        $isSerious = $shared !== [] || array_any($pairs, static fn (PairRow $pair): bool => $pair->isSerious());

        return [new Finding("shown:{$noteId}", 'interaction', $isSerious ? Level::Serious : Level::Quiet, $line->id, $say('bn'), $say('en'), shownNoteId: $noteId)];
    }

    /**
     * Two lists of contents: do they share one, or is there a pair between them? Also asked of a hidden medicine, inside the signing only.
     *
     * @param  list<PairRow>  $pairs
     * @param  list<Content>  $these
     * @param  list<Content>  $those
     * @return bool|null null: nothing; true: serious; false: a quiet pair
     */
    public static function clash(array $pairs, array $these, array $those): ?bool
    {
        if (self::shared($these, $those) !== []) {
            return true;
        }
        $hits = array_filter($pairs, static fn (PairRow $pair): bool => $pair->joins(self::names($these), self::names($those)));

        return $hits === [] ? null : array_any($hits, static fn (PairRow $pair): bool => $pair->isSerious());
    }

    private function pairFinding(PairRow $pair, CheckedLine $line, string $other, string $key, ?RunningLine $running = null): Finding
    {
        $values = ['a' => $pair->a, 'b' => $pair->b, 'other' => $other, 'number' => $running === null ? '' : $running->number];

        return new Finding(
            "pair:{$pair->id}".($running === null ? '' : ":{$running->itemId}"), 'interaction', $pair->isSerious() ? Level::Serious : Level::Quiet, $line->id,
            RxText::in('bn', "rx_check.{$key}", [...$values, 'text' => $pair->textBn ?? $pair->textEn]),
            RxText::in('en', "rx_check.{$key}", [...$values, 'text' => $pair->textEn]),
        );
    }

    /**
     * @param  list<Content>  $these
     * @param  list<Content>  $those
     * @return list<PairRow>
     */
    private function pairs(CheckedCase $case, array $these, array $those): array
    {
        return array_values(array_filter($case->pairs, static fn (PairRow $pair): bool => $pair->joins(self::names($these), self::names($those))));
    }

    /** "2 tablets for 5 days, then 1": the lines of one course follow each other and are no double. */
    private function isOneCourse(CheckedCase $case, CheckedLine $a, CheckedLine $b): bool
    {
        return $this->firstOf($case, $a) === $this->firstOf($case, $b);
    }

    private function firstOf(CheckedCase $case, CheckedLine $line): string
    {
        $before = array_column($case->lines, null, 'id');
        for ($steps = 0; $line->continues !== null && isset($before[$line->continues]) && $steps < count($before); $steps++) {
            $line = $before[$line->continues];
        }

        return $line->id;
    }

    /**
     * @param  list<Content>  $these
     * @param  list<Content>  $those
     * @return list<Content>
     */
    private static function shared(array $these, array $those): array
    {
        $ids = array_column($those, 'id');

        return array_values(array_filter($these, static fn (Content $one): bool => in_array($one->id, $ids, true)));
    }

    /**
     * @param  list<Content>  $contents
     * @return list<string>
     */
    private static function names(array $contents): array
    {
        return array_column($contents, 'name');
    }
}
