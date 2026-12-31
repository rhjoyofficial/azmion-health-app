<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

/**
 * What a doctor made of the proposals of the AI (plan-WP-20 decision 21): kept as it was, taken and changed, not taken, and what the
 * doctor wrote besides. A text is kept when it stands in the final field, white space and capitals aside; a medicine when the same one
 * stands there for the same days. A medicine the doctor may have forbidden was no proposal and is not counted.
 *
 * @phpstan-type Proposal array{section: string, text: string, decision: string|null, medicineId: string|null, days: int|null}
 * @phpstan-type Medicine array{id: string|null, days: int|null}
 */
final readonly class WhatChanged
{
    /** Where the lines of a section stand in the end. */
    private const array FIELD = ['follow_up' => 'advice'];

    /**
     * @param  list<array{section: string, what: 'kept'|'edited'|'removed', before: string}>  $items
     * @param  array<string, mixed>  $after
     */
    private function __construct(private array $items, private array $after, private int $added) {}

    /**
     * @param  list<Proposal>  $proposals
     * @param  array<string, string|list<Medicine>>  $final  the words of each field, and `medicines`
     */
    public static function between(array $proposals, array $final): self
    {
        $items = [];
        $medicines = is_array($final['medicines'] ?? null) ? $final['medicines'] : [];
        // What the doctor wrote: every line of theirs that no proposal accounts for.
        $lines = [];
        foreach ($final as $field => $words) {
            foreach (is_string($words) ? explode("\n", $words) : [] as $line) {
                if (trim($line) !== '') {
                    $lines[$field][] = self::plain($line);
                }
            }
        }
        foreach ($proposals as $one) {
            if ($one['section'] === HeardMedicines::NOT_TO_TAKE) {
                continue;
            }
            $what = $one['section'] === 'rx_item' ? self::medicine($one, $medicines) : self::text($one, $final, $lines);
            $items[] = ['section' => $one['section'], 'what' => $what, 'before' => $one['text']];
        }

        return new self($items, $final, array_sum(array_map(count(...), $lines)) + count($medicines));
    }

    /** @return array{kept_count: int, edited_count: int, removed_count: int, added_count: int} */
    public function counts(): array
    {
        $of = fn (string $what): int => count(array_filter($this->items, static fn (array $item): bool => $item['what'] === $what));

        return ['kept_count' => $of('kept'), 'edited_count' => $of('edited'), 'removed_count' => $of('removed'), 'added_count' => $this->added];
    }

    /** @return array{items: list<array{section: string, what: string, before: string}>, after: array<string, mixed>} health words: only ever stored sealed */
    public function words(): array
    {
        return ['items' => $this->items, 'after' => $this->after];
    }

    /**
     * @param  Proposal  $one
     * @param  array<int, Medicine>  $left  what no proposal accounts for yet
     *
     * @param-out array<int, Medicine>  $left
     *
     * @return 'kept'|'edited'|'removed'
     */
    private static function medicine(array $one, array &$left): string
    {
        foreach ($one['medicineId'] === null ? [] : $left as $place => $medicine) {
            if ($medicine['id'] === $one['medicineId']) {
                unset($left[$place]);

                return $one['days'] === null || $one['days'] === $medicine['days'] ? 'kept' : 'edited';
            }
        }

        return 'removed';
    }

    /**
     * @param  Proposal  $one
     * @param  array<string, string|list<Medicine>>  $final
     * @param  array<string, list<string>>  $left
     * @return 'kept'|'edited'|'removed'
     */
    private static function text(array $one, array $final, array &$left): string
    {
        $field = self::FIELD[$one['section']] ?? $one['section'];
        $stands = $final[$field] ?? '';
        $words = self::plain($one['text']);
        if ($words !== '' && is_string($stands) && str_contains(self::plain($stands), $words)) {
            $left[$field] = array_values(array_filter($left[$field] ?? [], static fn (string $line): bool => ! str_contains($words, $line) && ! str_contains($line, $words)));

            return 'kept';
        }
        if (in_array($one['decision'], ['kept', 'edited'], true) && ($left[$field] ?? []) !== []) {
            // It became one of the lines there.
            array_shift($left[$field]);

            return 'edited';
        }

        return 'removed';
    }

    private static function plain(string $words): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($words)));
    }
}
