<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Own;

/** PUT /console/application/specialities { specialities: [id], primary: id }: the whole list. How many: the Action. */
final class SpecialitiesRequest extends OwnFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'specialities' => ['required', 'array', 'list', 'max:50'],
            'specialities.*' => ['string', 'uuid'],
            'primary' => ['required', 'string', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            ...self::words('speciality_missing', 'specialities.required'),
            ...self::words('primary_not_chosen', 'primary.required', 'primary.uuid'),
        ];
    }

    /** @return list<string> */
    public function ids(): array
    {
        $ids = $this->validated('specialities');

        return is_array($ids) ? array_values(array_map(strval(...), $ids)) : [];
    }

    public function primary(): string
    {
        return (string) $this->text('primary');
    }
}
