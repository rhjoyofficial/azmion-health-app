<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Review;

use App\Core\Http\ProblemDetails;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;

/**
 * A form about a doctor. A refused one goes back with its messages and WITHOUT what was typed: a name, a number and a reason
 * about a person have no business in the session. The page keeps its own fields. Who may send it is asked by the route
 * and again by the Action.
 */
abstract class ReviewRequest extends FormRequest
{
    public const array REASON = ['required', 'string', 'max:500'];

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException($this->header('X-Inertia') === null && $this->expectsJson()
            ? ProblemDetails::validationFailed($this, $validator->errors()->toArray())
            : (new RedirectResponse($this->getRedirectUrl(), 303))->setSession($this->session())->withErrors($validator, $this->errorBag));
    }

    public function text(string $field): ?string
    {
        $value = $this->validated($field);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
