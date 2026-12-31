<?php

declare(strict_types=1);

namespace App\Core\Reports;

use Illuminate\Support\Facades\DB;

/** The words for the ids in a report: a speciality and a doctor. Never a patient (plan-WP-24 decision 10). */
final class Names
{
    /** @return array<string, string> id => speciality, in the language of the reader, in the order of the alphabet */
    public static function fields(): array
    {
        return DB::table('specialities')->orderBy('name_en')->pluck(app()->getLocale() === 'bn' ? 'name_bn' : 'name_en', 'id')->all();
    }

    /** @return array<string, string> id => name of the doctor; an erased one has none */
    public static function doctors(): array
    {
        return DB::table('doctors')->whereNull('erased_at')->whereNotNull('full_name')->orderBy('id')->pluck('full_name', 'id')->all();
    }

    /** @return array<string, string> doctor => their first speciality */
    public static function fieldOfDoctors(): array
    {
        return DB::table('doctor_specialities')->orderBy('doctor_id')->orderBy('is_primary')->pluck('speciality_id', 'doctor_id')->all();
    }
}
