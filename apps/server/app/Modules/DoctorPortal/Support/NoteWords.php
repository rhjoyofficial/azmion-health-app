<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Modules\DoctorPortal\Models\ConsultNote;

/** The four fields of a note as plain text: what the page sends and what stands in the row. An empty field is an empty text. */
final readonly class NoteWords
{
    public const array FIELDS = ['subjective', 'objective', 'assessment', 'plan'];

    private function __construct(public string $subjective, public string $objective, public string $assessment, public string $plan) {}

    /** @param  array<string, mixed>  $note */
    public static function of(array $note): self
    {
        return new self(...array_map(static fn (string $field): string => is_string($note[$field] ?? null) ? trim($note[$field]) : '', self::FIELDS));
    }

    public static function in(?ConsultNote $note): self
    {
        return new self(...array_map(static fn (string $field): string => (string) $note?->getAttribute($field.'_enc'), self::FIELDS));
    }

    public function isEmpty(): bool
    {
        return $this->toArray() === self::of([])->toArray();
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /** @return array{subjective: string, objective: string, assessment: string, plan: string} */
    public function toArray(): array
    {
        return ['subjective' => $this->subjective, 'objective' => $this->objective, 'assessment' => $this->assessment, 'plan' => $this->plan];
    }

    /** @return array<string, string|null> the columns, encrypted by the model */
    public function columns(): array
    {
        $columns = [];
        foreach ($this->toArray() as $field => $text) {
            $columns[$field.'_enc'] = $text === '' ? null : $text;
        }

        return $columns;
    }
}
