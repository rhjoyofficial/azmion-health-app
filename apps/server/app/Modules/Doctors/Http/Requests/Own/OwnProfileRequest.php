<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Own;

use App\Core\Phone\BdPhone;

/** PUT /console/profile { languages, contact_phone }: live at once. */
final class OwnProfileRequest extends OwnFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...ApplicationProfileRequest::languageRules(),
            'contact_phone' => ['nullable', 'string', ApplicationProfileRequest::phoneRule()],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::words('languages_wrong', 'languages', 'languages.*');
    }

    /** @return list<string> */
    public function languages(): array
    {
        return ApplicationProfileRequest::languagesOf($this->validated('languages'));
    }

    public function contactPhone(): ?string
    {
        $phone = $this->text('contact_phone');

        return $phone === null ? null : BdPhone::parse($phone);
    }
}
