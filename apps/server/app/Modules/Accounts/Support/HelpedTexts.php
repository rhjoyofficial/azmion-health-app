<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\Family\AddDependant;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;

/** The texts a health worker's page shows to the patient beside them, in the language of that patient and not of the page (plan-WP-24 decision 27). */
final readonly class HelpedTexts
{
    public function __construct(private ConsentStatus $consent, private ConsentRows $rows, private BirthDate $birthDate, private FamilyLists $families, private FamilySight $sight, private RelationshipAges $ages) {}

    /** @return list<array{key: string, version: int, locale: string, required: bool, title: string, body: list<string>, isDraft: bool}> the two of a sign-up, the required one first */
    public function ofSignUp(string $locale): array
    {
        $shown = $this->consent->shown($locale);

        return ConsentPages::documents($shown->isEmpty() ? $this->consent->current($locale) : $shown);
    }

    /** @return array{key: string, version: int, locale: string, required: bool, title: string, body: list<string>, isDraft: bool}|null that a grown-up agreed to be looked after; null for a child */
    public function declaration(string $birthDate, string $locale): ?array
    {
        return $this->birthDate->hasOwnAccountAge(CarbonImmutable::parse($birthDate, 'UTC'))
            ? ConsentPages::documents($this->rows->held($locale, AddDependant::DECLARATION))[0]
            : null;
    }

    /** @return list<string> what the person can be to the holder by the years of birth of the two; the worker never reads how old the holder is */
    public function relationships(string $holderPersonId, string $birthDate): array
    {
        return array_map(fn (Relationship $one): string => $one->value, $this->ages->allowed(CarbonImmutable::parse($birthDate, 'UTC'), $holderPersonId, null));
    }

    /** @return list<array{id: string, name: string}> the other adults in the family of the holder of the number, who will see a dependant too */
    public function seenBy(string $holderPersonId): array
    {
        $holder = User::query()->whereIn('id', Person::query()->whereKey($holderPersonId)->select('user_id'))->first();

        return $holder === null ? [] : FamilySight::named($this->sight->others($holder, $this->families->heldGroup($holder)?->id));
    }
}
