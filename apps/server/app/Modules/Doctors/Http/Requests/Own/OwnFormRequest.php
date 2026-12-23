<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Own;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The forms a doctor fills in about oneself (plan-WP-11 group A). Who may send them is the Policy or the key on the route.
 *
 * A refused form goes back with the words and nothing else: Laravel would also put what was typed into the session (a name,
 * a phone number, the number of a document), and the plan forbids that. The page still holds what the person typed.
 */
abstract class OwnFormRequest extends FormRequest
{
    /** A line of text: no control character, so no line break either. */
    protected const string ONE_LINE = 'not_regex:/[\p{Cc}]/u';

    /** @return array<string, mixed> */
    abstract public function rules(): array;

    public function owner(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new NotFoundHttpException;
    }

    protected function failedValidation(Validator $validator): void
    {
        $errors = $validator->errors();
        throw new HttpResponseException($this->hasHeader('X-Inertia') || ! $this->expectsJson()
            ? redirect()->back(303)->withErrors($errors)
            : ProblemDetails::validationFailed($this, $errors->toArray()));
    }

    /** A text field of the form: trimmed by the framework, an empty one is null. */
    protected function text(string $key): ?string
    {
        $value = $this->validated($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param  list<string>  $keys  @return array<string, string> `<key>` => the words `doctors.problem.<code>` */
    protected static function words(string $code, string ...$keys): array
    {
        return array_fill_keys($keys, Words::get("doctors.problem.{$code}"));
    }
}
