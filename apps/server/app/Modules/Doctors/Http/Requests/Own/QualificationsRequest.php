<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Own;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Actions\Application\ReplaceQualifications;

/** PUT /console/application/qualifications { qualifications: [{ degree, institute, year }] }: the whole list. */
final class QualificationsRequest extends OwnFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $thisYear = DhakaTime::toDhaka(app(Clock::class)->now())->year;

        return [
            'qualifications' => ['present', 'array', 'list', 'max:'.ReplaceQualifications::MAX],
            'qualifications.*' => ['array:degree,institute,year'],
            'qualifications.*.degree' => ['required', 'string', 'min:2', 'max:120', self::ONE_LINE],
            'qualifications.*.institute' => ['nullable', 'string', 'min:2', 'max:160', self::ONE_LINE],
            'qualifications.*.year' => ['nullable', 'integer', 'min:1950', 'max:'.$thisYear],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            ...self::words('degree_wrong', 'qualifications.*.degree.required', 'qualifications.*.degree.min', 'qualifications.*.degree.max'),
            ...self::words('institute_wrong', 'qualifications.*.institute.min', 'qualifications.*.institute.max'),
            ...self::words('year_wrong', 'qualifications.*.year.integer', 'qualifications.*.year.min', 'qualifications.*.year.max'),
        ];
    }

    /** @return list<array{degree: string, institute: string|null, year: int|null}> */
    public function rows(): array
    {
        $rows = $this->validated('qualifications');

        return array_map(fn (array $row): array => [
            'degree' => (string) $row['degree'],
            'institute' => isset($row['institute']) ? (string) $row['institute'] : null,
            'year' => isset($row['year']) ? (int) $row['year'] : null,
        ], is_array($rows) ? array_values($rows) : []);
    }
}
