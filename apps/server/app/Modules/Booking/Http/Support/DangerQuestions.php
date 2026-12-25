<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Support\Actions\DangerSignsNow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The danger questions as a page and as the app get them: the id and the two texts of each. What a tick leads to, and the code
 * of a sign, stay on the server (plan-WP-12 decision 7).
 */
final class DangerQuestions
{
    public function __construct(private readonly DangerSignsNow $signs, private readonly BirthDate $birthDate) {}

    /** @return array{version: string, signs: list<array{id: string, labelBn: string, labelEn: string}>}|null DangerList for this person */
    public function forPerson(string $personId): ?array
    {
        $person = DB::table('persons')->where('id', $personId)->first(['birth_date', 'sex']);
        $born = $person?->birth_date;

        return $this->shown(is_string($born) ? $this->birthDate->age(CarbonImmutable::parse($born)) : null, $person?->sex);
    }

    /** @return array{version: string, signs: list<array{id: string, label_bn: string, label_en: string}>}|null as the API names it; every question for a guest */
    public function forApi(?string $personId): ?array
    {
        $list = $personId === null ? $this->shown(null, null) : $this->forPerson($personId);

        return $list === null ? null : ['version' => $list['version'], 'signs' => array_map(
            fn (array $sign): array => ['id' => $sign['id'], 'label_bn' => $sign['labelBn'], 'label_en' => $sign['labelEn']], $list['signs'])];
    }

    /** @return array{version: string, signs: list<array{id: string, labelBn: string, labelEn: string}>}|null */
    private function shown(?int $age, ?string $sex): ?array
    {
        $list = $this->signs->handle($age, $sex);

        return $list === null ? null : ['version' => $list['version'], 'signs' => array_map(
            fn (array $sign): array => ['id' => $sign['id'], 'labelBn' => $sign['labelBn'], 'labelEn' => $sign['labelEn']], $list['signs'])];
    }
}
