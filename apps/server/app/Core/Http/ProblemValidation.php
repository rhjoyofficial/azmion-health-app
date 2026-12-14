<?php

declare(strict_types=1);

namespace App\Core\Http;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;

/**
 * For Form Requests of the API (spec/05 1.4, plan-WP-07): a refused input answers problem+json 422 with code
 * `validation_failed` and the field messages in `errors`. Inertia and HTML forms keep Laravel's redirect back with
 * the errors. A value that was typed is never echoed back (codes, PINs and tickets stay out of the answer).
 */
trait ProblemValidation
{
    protected function failedValidation(Validator $validator): void
    {
        $request = $this->container->make('request');
        if ($request->header('X-Inertia') === null && ($request->is('api/*') || $request->expectsJson())) {
            throw new HttpResponseException(ProblemDetails::response($request, 422, 'validation_failed',
                (string) __('validation.failed') === 'validation.failed' ? 'The given data was invalid.' : (string) __('validation.failed'),
                extensions: ['errors' => $validator->errors()->toArray()]));
        }

        throw (new ValidationException($validator))->errorBag($this->errorBag)->redirectTo($this->getRedirectUrl());
    }
}
