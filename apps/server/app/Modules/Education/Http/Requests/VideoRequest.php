<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Requests;

use App\Core\Http\ProblemDetails;
use App\Models\User;
use App\Modules\Education\Support\VideoRows;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Every form of the health videos. A refused one goes back with its messages and WITHOUT what was typed: a title can name an
 * illness and a note a person, and neither has business in the session. The page keeps its own fields.
 *
 * A form about one video names its ability. It is asked before the first field is looked at: whoever may not have the video gets the
 * 404 and never a 422, which would say that it exists. The Action asks again, on the locked row.
 */
abstract class VideoRequest extends FormRequest
{
    /** One of HealthVideoPolicy::ABILITIES for the video in the address; null: the form is about no video yet. */
    protected const ?string ABILITY = null;

    /** @return array<string, mixed> */
    abstract public function rules(): array;

    /** @throws ModelNotFoundException 404 */
    public function authorize(VideoRows $rows): bool
    {
        if (static::ABILITY !== null) {
            $rows->find($this->actor(), (string) $this->route('video'), static::ABILITY);
        }

        return true;
    }

    public function actor(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new NotFoundHttpException;
    }

    /** A text of the form without the blanks around it; an empty one is null. */
    public function text(string $field): ?string
    {
        $value = $this->validated($field);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException($this->hasHeader('X-Inertia') || ! $this->expectsJson()
            ? redirect()->back(303)->withErrors($validator->errors())
            : ProblemDetails::validationFailed($this, $validator->errors()->toArray()));
    }
}
