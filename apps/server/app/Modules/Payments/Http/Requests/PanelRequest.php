<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** What stands in the panel of the bank about a refund: arrived or not, and in words. */
final class PanelRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['arrived' => ['bail', 'required', 'boolean'], 'note' => ['bail', 'required', 'string', 'min:10', 'max:500']];
    }

    public function arrived(): bool
    {
        return $this->boolean('arrived');
    }

    public function note(): string
    {
        return $this->string('note')->trim()->value();
    }
}
