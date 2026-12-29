<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Own;

/** { consent: true, consent_version }: the last step of the application, and the consent page after the approval. */
final class ConsentRequest extends OwnFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'consent' => ['required', 'accepted'],
            'consent_version' => ['required', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::words('doctor_consent_required', 'consent', 'consent.required', 'consent.accepted', 'consent_version.required', 'consent_version.min');
    }

    public function version(): int
    {
        return (int) $this->validated('consent_version');
    }
}
