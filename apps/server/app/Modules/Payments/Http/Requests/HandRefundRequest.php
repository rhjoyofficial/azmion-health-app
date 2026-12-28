<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Payments\Support\HandRefund;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The form of a refund by hand. How much is right is asked under the locks (RefundByHand). */
final class HandRefundRequest extends FormRequest
{
    use ProblemValidation;

    private const int MOST_TAKA = 10_000_000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'checkout' => ['bail', 'required', 'string', 'uuid'],
            'reason' => ['bail', 'required', 'string', Rule::in(['complaint', 'admin'])],
            'note' => ['bail', 'required', 'string', 'min:10', 'max:500'],
            // Null: all that is left.
            'taka' => ['bail', 'present', 'nullable', 'integer', 'min:1', 'max:'.self::MOST_TAKA],
            'we_alone' => ['bail', 'required', 'boolean'],
            'left' => ['bail', 'required', 'integer', 'min:0', 'max:'.self::MOST_TAKA],
        ];
    }

    public function hand(): HandRefund
    {
        return new HandRefund(strtolower($this->string('checkout')->value()), $this->validated('reason') === 'complaint' ? 'complaint' : 'admin', $this->string('note')->trim()->value(),
            $this->validated('taka') === null ? null : $this->integer('taka'), $this->boolean('we_alone'), $this->integer('left'));
    }
}
