<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Requests;

use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use Illuminate\Foundation\Http\FormRequest;

/** One line beside a call. It arrives trimmed (TrimStrings), so a line of blanks is an empty one. */
final class WriteMessageRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(SettingsService $settings): array
    {
        $most = $settings->json('text.max_chars')['chat'] ?? null;

        return ['body' => ['bail', 'required', 'string', 'max:'.(is_int($most) ? $most : 1000)]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['body.required' => Words::get('call_errors.message_empty'), 'body.string' => Words::get('call_errors.message_empty'),
            'body.max' => Words::get('call_errors.message_long', ['max' => ':max'])];
    }

    public function body(): string
    {
        return str_replace("\r\n", "\n", $this->string('body')->toString());
    }
}
