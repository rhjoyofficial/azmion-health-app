<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Services\Actions\Office\SavePartner;
use App\Modules\Services\Support\PartnerForm;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A new partner: its kind and its name. Where it is and where it goes to is written on its own page. */
final class NewPartnerRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(SavePartner::KINDS)],
            'name' => ['required', 'string', 'min:2', 'max:120'],
        ];
    }

    public function form(): PartnerForm
    {
        return new PartnerForm($this->string('name')->trim()->toString(), null, [], null, null);
    }
}
