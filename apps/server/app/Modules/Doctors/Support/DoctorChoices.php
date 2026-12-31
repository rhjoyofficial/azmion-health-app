<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;

/** A doctor and a speciality for a form of the office in another module, which may not read our tables. */
final class DoctorChoices
{
    /**
     * The approved doctor with this BMDC number, typed with or without its spaces. Any number of applications may carry the number of somebody
     * else; among approved doctors it stands once (doctors_bmdc_number_key_unique).
     */
    public static function byBmdc(string $typed): ?string
    {
        $number = BmdcNumber::tryFrom((string) preg_replace('/\s+/u', '', $typed));

        return $number === null ? null : Doctor::query()->where('bmdc_number_key', $number->key())->where('status', DoctorStatus::Approved->value)->whereNull('erased_at')->first()?->id;
    }

    /** @return list<array{id: string, name: string}> the specialities in use, in the language of the page */
    public static function specialities(): array
    {
        $name = self::nameColumn();

        return array_values(Speciality::query()->where('is_active', true)->orderBy('sort')->orderBy('id')->get(['id', $name])
            ->map(static fn (Speciality $row): array => ['id' => $row->id, 'name' => (string) $row->getAttribute($name)])->all());
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> by id, also of those that are not in use any more
     */
    public static function specialityNames(array $ids): array
    {
        return Speciality::query()->whereKey($ids)->pluck(self::nameColumn(), 'id')->all();
    }

    private static function nameColumn(): string
    {
        return app()->getLocale() === 'bn' ? 'name_bn' : 'name_en';
    }
}
