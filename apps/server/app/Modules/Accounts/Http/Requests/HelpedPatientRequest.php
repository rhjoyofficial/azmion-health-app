<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Support\BirthDate;
use Carbon\CarbonImmutable;

/** Who the patient beside a health worker is, as the worker types it (plan-WP-24 decision 27): the fields and rules of the profile, without the blood group. */
final class HelpedPatientRequest extends ProfileRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = self::fieldRules('bail', false);
        unset($rules['blood_group']);

        return $rules;
    }

    protected function passedValidation(): void
    {
        app(BirthDate::class)->assertPossible(CarbonImmutable::parse((string) $this->fields()['birth_date'], 'UTC'));
    }

    /** @return array<string, string|null> */
    public function fields(): array
    {
        return array_diff_key(parent::fields(), ['blood_group' => null]);
    }
}
