<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use Illuminate\Foundation\Http\FormRequest;

/** Handing the holder role to a member row of the same family (plan-WP-08 decision 16). */
final class TransferHolderRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['member_id' => ['required', 'string', 'uuid']];
    }

    public function memberId(): string
    {
        return strtolower((string) $this->input('member_id'));
    }
}
