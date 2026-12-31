<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** Another share for one partner, in percent as people say it; empty: the share that holds for all. */
final class PartnerShareRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'share' => ['present', 'nullable', 'string', 'regex:/^(100(\.0{1,2})?|[0-9]{1,2}(\.[0-9]{1,2})?)$/'],
            'note' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }

    /** In hundredths of a percent, out of the text and never through a float. */
    public function shareBp(): ?int
    {
        if (! $this->filled('share')) {
            return null;
        }
        [$whole, $rest] = [...explode('.', $this->string('share')->toString()), ''];

        return (int) $whole * 100 + (int) str_pad($rest, 2, '0');
    }

    public function note(): string
    {
        return $this->string('note')->trim()->toString();
    }
}
