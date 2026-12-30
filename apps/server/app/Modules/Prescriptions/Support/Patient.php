<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** What the prescription needs to know of the patient, read from the row of the person. Whoever reads has asked for the consult before. */
final readonly class Patient
{
    private function __construct(public string $id, public string $name, public string $sex, public ?CarbonImmutable $birthDate, public ?string $userId) {}

    public static function get(string $personId): self
    {
        $row = DB::table('persons')->where('id', $personId)->first(['id', 'display_name', 'sex', 'birth_date', 'user_id']) ?? throw new NotFoundHttpException;

        return new self($row->id, $row->display_name, $row->sex, $row->birth_date === null ? null : CarbonImmutable::parse($row->birth_date, 'UTC'), $row->user_id);
    }
}
