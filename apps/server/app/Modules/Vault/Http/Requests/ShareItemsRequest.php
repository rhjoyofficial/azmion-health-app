<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Ui\Words;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** Share papers with a doctor: { item_ids, doctor_id, hours } or { ..., ends_at } (plan-WP-18 decision 39). */
final class ShareItemsRequest extends FormRequest
{
    use ShareEndRules;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // One rule on the whole list: the page shows one message, not one for each paper.
            'item_ids' => ['bail', 'required', 'array', 'max:500', function (string $field, mixed $value, Closure $fail): void {
                if (! is_array($value) || ! array_all($value, fn (mixed $id): bool => is_string($id) && Str::isUuid($id))) {
                    $fail(Words::get('vault_shares.choose_papers'));
                }
            }],
            'doctor_id' => ['bail', 'required', 'string', 'uuid'],
            ...self::endRules(),
        ];
    }

    /** @return list<Closure> */
    public function after(): array
    {
        return [$this->oneEnd()];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['item_ids.*' => Words::get('vault_shares.choose_papers'), 'doctor_id.*' => Words::get('vault_shares.choose_doctor'), ...self::endMessages()];
    }

    /** @return list<string> */
    public function itemIds(): array
    {
        /** @var array<array-key, string> $ids */
        $ids = $this->validated('item_ids');

        return array_values($ids);
    }

    public function doctorId(): string
    {
        return strtolower($this->string('doctor_id')->toString());
    }
}
