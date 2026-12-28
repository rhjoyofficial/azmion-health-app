<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Support\Actions\Texts\TextRules;
use Illuminate\Foundation\Http\FormRequest;

/** Publish a draft, or go back to an old text: { version, accept_parts? }. `accept_parts` is the tick "this costs N parts". */
final class PublishTextRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'version' => ['nullable', 'string', 'max:80'],
            'accept_parts' => ['nullable', 'integer', 'between:2,'.TextRules::MOST_PARTS],
        ];
    }

    public function acceptedParts(): ?int
    {
        $parts = $this->validated('accept_parts');

        return $parts === null ? null : (int) $parts;
    }
}
