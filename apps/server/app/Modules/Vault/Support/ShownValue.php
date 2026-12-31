<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\ObservationType;

/**
 * A measured value as a page or an app shows it: with the name of its kind in both languages, its number without empty zeros, and the
 * two marks (plan-WP-18 decision 29): outside the range the report prints, and dangerous.
 */
final readonly class ShownValue
{
    /**
     * @param  string|null  $typeId  its kind in our list; null for a code of a laboratory that the list does not have
     * @param  array{bn: string, en: string}  $name
     */
    private function __construct(
        public Observation $row,
        public ?string $typeId,
        public array $name,
        public string $number,
        public ?string $low,
        public ?string $high,
        public bool $isOutsideRange,
        public ?DangerAnswer $answer,
    ) {}

    /**
     * @param  iterable<Observation>  $values
     * @return list<self> in the order given
     */
    public static function of(iterable $values): array
    {
        $rows = [...$values];
        $types = ObservationType::query()->whereIn('code', array_values(array_unique(array_column($rows, 'code'))))->get()->keyBy(fn (ObservationType $type): string => "{$type->code} {$type->unit}");
        $shown = [];
        foreach ($rows as $row) {
            $type = $types->get("{$row->code} {$row->unit}");
            $shown[] = new self(
                $row,
                $type?->id,
                // A value a laboratory sends under a code of its own keeps the label it came with.
                $type === null ? ['bn' => $row->label, 'en' => $row->label] : ['bn' => $type->label('bn'), 'en' => $type->label('en')],
                $row->value_num === null ? (string) $row->value_text : ExactNumber::plain($row->value_num),
                $row->ref_low === null ? null : ExactNumber::plain($row->ref_low),
                $row->ref_high === null ? null : ExactNumber::plain($row->ref_high),
                $row->value_num !== null && ExactNumber::of(ExactNumber::plain($row->value_num))?->isOutside($row->ref_low, $row->ref_high) === true,
                $row->danger_check === null ? null : DangerAnswer::from($row->danger_check),
            );
        }

        return $shown;
    }

    public function nameIn(string $locale): string
    {
        return $this->name[$locale === 'en' ? 'en' : 'bn'];
    }
}
