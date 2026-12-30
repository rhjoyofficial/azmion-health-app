<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** What a second person is asked about wallet money for an account: that it is paid, or that it did not arrive or came back. */
final class PayoutAskRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['what' => ['bail', 'required', 'string', Rule::in(['pay', 'failed', 'returned'])], 'note' => ['bail', 'required', 'string', 'min:10', 'max:500']];
    }

    /** @return 'pay'|'failed'|'returned' */
    public function what(): string
    {
        return match ($this->validated('what')) {
            'failed' => 'failed',
            'returned' => 'returned',
            default => 'pay',
        };
    }

    public function note(): string
    {
        return $this->string('note')->trim()->value();
    }
}
