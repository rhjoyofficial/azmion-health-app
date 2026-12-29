<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** The draft of a message text (AD-37): { title?, body, version }. What the words may be is decided by Actions\Texts\TextRules. */
final class SaveTextRequest extends FormRequest
{
    use ProblemValidation;

    /** Signs nobody sees, and those that turn the direction of a line. The joiners of the Bangla letters are no such signs. */
    private const string HIDDEN = '\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}\x7F';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1F'.self::HIDDEN.']/u'],
            'body' => ['required', 'string', 'max:1000', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F'.self::HIDDEN.']/u'],
            'version' => ['nullable', 'string', 'max:80'],
        ];
    }

    public function title(): ?string
    {
        $title = $this->validated('title');

        return is_string($title) ? $title : null;
    }

    public function body(): string
    {
        return (string) $this->validated('body');
    }
}
