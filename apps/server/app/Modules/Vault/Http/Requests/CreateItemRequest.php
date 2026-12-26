<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Modules\Vault\Support\VaultItemKind;
use Illuminate\Foundation\Http\FormRequest;

/** An upload that becomes a paper (plan-WP-18 decisions 16 and 17). */
final class CreateItemRequest extends FormRequest
{
    use PaperFields, ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['upload_id' => ['bail', 'required', 'string', 'uuid']] + $this->paperRules();
    }

    public function uploadId(): string
    {
        return strtolower($this->string('upload_id')->toString());
    }

    public function kind(): VaultItemKind
    {
        return VaultItemKind::from($this->string('kind')->toString());
    }

    public function title(): string
    {
        return $this->string('title')->toString();
    }

    public function occurredOn(): string
    {
        return $this->string('occurred_on')->toString();
    }
}
