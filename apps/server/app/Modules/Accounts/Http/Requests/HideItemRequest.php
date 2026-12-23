<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Accounts\Support\HiddenItemType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One item to hide (plan-WP-08 decision 18): its type and id, and the one adult it is hidden from, or nobody named. */
final class HideItemRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'item_type' => ['bail', 'required', 'string', Rule::enum(HiddenItemType::class)],
            'item_id' => ['bail', 'required', 'string', 'uuid'],
            'hidden_from_user_id' => ['bail', 'sometimes', 'nullable', 'string', 'uuid'],
        ];
    }

    public function itemType(): string
    {
        return $this->string('item_type')->toString();
    }

    public function itemId(): string
    {
        return strtolower($this->string('item_id')->toString());
    }

    public function hiddenFrom(): ?string
    {
        $userId = $this->input('hidden_from_user_id');

        return is_string($userId) ? strtolower($userId) : null;
    }
}
