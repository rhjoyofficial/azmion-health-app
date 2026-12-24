<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Review;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Models\Speciality;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The small shapes that every review page sends (`resources/js/types/doctors-pages.d.ts`): a name in two languages, a time,
 * a staff write, the work names of colleagues in one question.
 *
 * @phpstan-type Bilingual array{bn: string, en: string}
 */
final class ReviewWords
{
    /** @return Bilingual */
    public static function name(DoctorDocumentType|Speciality $row): array
    {
        return ['bn' => $row->name_bn, 'en' => $row->name_en];
    }

    public static function time(CarbonInterface|string|null $at): ?string
    {
        return self::moment($at)?->utc()->format('Y-m-d\TH:i:s\Z');
    }

    public static function day(CarbonInterface|string|null $day): ?string
    {
        return self::moment($day)?->format('Y-m-d');
    }

    private static function moment(CarbonInterface|string|null $at): ?CarbonInterface
    {
        return is_string($at) ? CarbonImmutable::parse($at) : $at;
    }

    /** @return array{url: string, stepUp: bool} */
    public static function write(string $path, bool $stepUp = true): array
    {
        return ['url' => PublicUrl::to($path), 'stepUp' => $stepUp];
    }

    /**
     * The names the colleagues work under, never a phone number and never eight stars.
     *
     * @param  array<array-key, string|null>  $userIds
     * @return array<string, string> user id => name
     */
    public static function people(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter($userIds)));
        if ($ids === []) {
            return [];
        }
        $labels = app(AuditActorLabels::class)->labels(array_map(fn (string $id): array => ['user_id' => $id, 'role' => null], $ids));

        return array_map(strval(...), array_combine($ids, $labels));
    }

    /**
     * The specialities of these doctors, the primary one first.
     *
     * @param  list<string>  $doctorIds
     * @return array<string, list<array{id: string, name: Bilingual, isPrimary: bool}>>
     */
    public static function specialities(array $doctorIds): array
    {
        $of = [];
        foreach (DB::table('doctor_specialities as l')->join('specialities as s', 's.id', '=', 'l.speciality_id')->whereIn('l.doctor_id', $doctorIds)
            ->orderByDesc('l.is_primary')->orderBy('s.sort')->orderBy('s.id')->get(['l.doctor_id', 'l.is_primary', 's.id', 's.name_bn', 's.name_en']) as $row) {
            $of[(string) $row->doctor_id][] = ['id' => (string) $row->id, 'name' => ['bn' => (string) $row->name_bn, 'en' => (string) $row->name_en], 'isPrimary' => (bool) $row->is_primary];
        }

        return $of;
    }

    /** @return list<array{id: string, name: Bilingual}> the ones in use, for a filter or a choice */
    public static function specialityChoices(): array
    {
        return array_values(Speciality::query()->where('is_active', true)->orderBy('sort')->orderBy('id')->get()
            ->map(fn (Speciality $row): array => ['id' => $row->id, 'name' => self::name($row)])->all());
    }

    /** @return list<array{degree: string, institute: string|null, year: int|null}> */
    public static function degrees(string $doctorId): array
    {
        return array_values(DoctorQualification::query()->where('doctor_id', $doctorId)->orderBy('sort')->orderBy('id')->get()
            ->map(fn (DoctorQualification $row): array => ['degree' => $row->degree, 'institute' => $row->institute, 'year' => $row->year])->all());
    }
}
