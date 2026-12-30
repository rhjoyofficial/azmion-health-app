<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Requests;

use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use App\Modules\Support\Actions\Contact\WriteContactMessage;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** What somebody without a login writes to us (plan-WP-15 decision 32). A phone or a mail address, one of the two. */
final class ContactRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:1000'],
            'website' => ['nullable', 'string', 'max:500'],
            'topic' => ['required', 'string', Rule::in(WriteContactMessage::TOPICS)],
            'name' => ['required', 'string', 'max:100', 'regex:/\A\P{Cc}+\z/u'],
            'phone' => ['nullable', 'required_without:email', 'string', 'max:30', function (string $field, mixed $value, Closure $fail): void {
                if (! is_string($value) || BdPhone::tryParse($value) === null) {
                    $fail(Words::get('support_errors.phone_invalid'));
                }
            }],
            'email' => ['nullable', 'string', 'max:200', 'email:rfc'],
            'body' => ['required', 'string', 'max:'.WriteContactMessage::MOST_LETTERS],
            'video' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['phone.required_without' => Words::get('support_errors.contact_way_back')];
    }

    public function text(string $field): string
    {
        return trim((string) $this->validated($field));
    }

    public function phone(): ?string
    {
        return BdPhone::tryParse($this->text('phone'));
    }

    public function email(): ?string
    {
        return $this->text('email') === '' ? null : $this->text('email');
    }

    public function video(): ?string
    {
        return $this->text('topic') === 'shown_in_video' && $this->text('video') !== '' ? strtolower($this->text('video')) : null;
    }
}
