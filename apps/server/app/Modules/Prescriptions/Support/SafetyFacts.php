<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/**
 * What the doctor asked today (plan-WP-17 decision 7): allergies, pregnancy, the weight of a child, the age when the profile has none.
 * It is part of the draft, encrypted, and of the signed record; the patient's part never holds it.
 */
final readonly class SafetyFacts
{
    public const array ALLERGY_ANSWERS = ['none', 'these', 'could_not_ask'];

    public const array PREGNANCY_ANSWERS = ['yes', 'no', 'not_known'];

    /**
     * @param  'none'|'these'|'could_not_ask'|null  $allergies  null: not answered, so nobody signs
     * @param  list<string>  $allergyWords  what the patient said
     * @param  'yes'|'no'|'not_known'|null  $pregnancy
     * @param  string|null  $weightKg  "12.5"; null with $weightNotKnown false: not answered
     */
    public function __construct(
        public ?string $allergies = null,
        public array $allergyWords = [],
        public ?string $pregnancy = null,
        public ?string $weightKg = null,
        public bool $weightNotKnown = false,
        public ?string $weightSaidBy = null,
        public ?int $ageYears = null,
    ) {}

    public static function fromJson(?string $json): self
    {
        /** @var array<string, mixed> $facts */
        $facts = $json === null ? [] : (array) json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return self::fromArray($facts);
    }

    /** @param  array<string, mixed>  $facts */
    public static function fromArray(array $facts): self
    {
        $allergies = is_array($facts['allergies'] ?? null) ? $facts['allergies'] : [];
        $weight = is_array($facts['weight'] ?? null) ? $facts['weight'] : [];
        $answer = $allergies['answer'] ?? null;
        $pregnancy = $facts['pregnancy'] ?? null;
        $words = [];
        foreach (is_array($allergies['said'] ?? null) ? $allergies['said'] : [] as $said) {
            if (is_string($said) && trim($said) !== '') {
                $words[] = trim($said);
            }
        }

        return new self(
            in_array($answer, self::ALLERGY_ANSWERS, true) ? $answer : null,
            $answer === 'these' ? $words : [],
            in_array($pregnancy, self::PREGNANCY_ANSWERS, true) ? $pregnancy : null,
            is_string($weight['kg'] ?? null) ? $weight['kg'] : null,
            ($weight['not_known'] ?? false) === true,
            is_string($weight['said_by'] ?? null) ? $weight['said_by'] : null,
            is_int($facts['age_years'] ?? null) ? $facts['age_years'] : null,
        );
    }

    /** @return array{allergies: array{answer: string|null, said: list<string>}, pregnancy: string|null, weight: array{kg: string|null, not_known: bool, said_by: string|null}, age_years: int|null} */
    public function toArray(): array
    {
        return [
            'allergies' => ['answer' => $this->allergies, 'said' => $this->allergyWords],
            'pregnancy' => $this->pregnancy,
            'weight' => ['kg' => $this->weightKg, 'not_known' => $this->weightNotKnown, 'said_by' => $this->weightSaidBy],
            'age_years' => $this->ageYears,
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** "Not known" counts like "yes" for a warning (decision 7). Not asked, because of age or sex, counts as no. */
    public function countsAsPregnant(): bool
    {
        return $this->pregnancy === 'yes' || $this->pregnancy === 'not_known';
    }

    /**
     * What must be answered before anybody signs.
     *
     * @return list<'allergies'|'age'|'pregnancy'|'weight'>
     */
    public function missing(FactsAsked $asked): array
    {
        return array_values(array_filter([
            $this->allergies === null || ($this->allergies === 'these' && $this->allergyWords === []) ? 'allergies' : null,
            $asked->age && $this->ageYears === null ? 'age' : null,
            $asked->pregnancy && $this->pregnancy === null ? 'pregnancy' : null,
            $asked->weight && $this->weightKg === null && ! $this->weightNotKnown ? 'weight' : null,
        ]));
    }
}
