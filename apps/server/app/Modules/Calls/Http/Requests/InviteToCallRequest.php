<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Requests;

use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use App\Modules\Calls\Http\Support\CallRequest;
use App\Modules\Calls\Support\MayInvite;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** The number of somebody who is asked into a call. */
final class InviteToCallRequest extends FormRequest
{
    /** Who does not belong here gets the 404 before a word about the number. */
    public function authorize(): bool
    {
        MayInvite::assert(CallRequest::of($this)->role);

        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['phone' => ['bail', 'required', 'string', 'max:40', function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || BdPhone::tryParse($value) === null) {
                $fail(Words::get('call_errors.invite_phone'));
            }
        }]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['phone.*' => Words::get('call_errors.invite_phone')];
    }

    /** E.164. */
    public function phone(): string
    {
        return BdPhone::parse($this->string('phone')->toString());
    }
}
