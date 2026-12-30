<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A wallet changed by hand: up is goodwill, down takes a mistake out. */
final class AdjustWalletRequest extends FormRequest
{
    use ProblemValidation;

    private const int MOST_TAKA = 10_000_000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'direction' => ['bail', 'required', 'string', Rule::in(['up', 'down'])],
            'taka' => ['bail', 'required', 'integer', 'min:1', 'max:'.self::MOST_TAKA],
            'note' => ['bail', 'required', 'string', 'min:10', 'max:500'],
        ];
    }

    /** @return 'up'|'down' */
    public function direction(): string
    {
        return $this->validated('direction') === 'up' ? 'up' : 'down';
    }

    public function taka(): int
    {
        return $this->integer('taka');
    }

    public function note(): string
    {
        return $this->string('note')->trim()->value();
    }
}
