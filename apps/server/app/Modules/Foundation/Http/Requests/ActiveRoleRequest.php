<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Requests;

use App\Models\User;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** AD-03: the role a staff user works as must be one of the user's active roles. */
final class ActiveRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The route's auth and can: middleware decide who may call it; this request only checks the value.
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $user = $this->user();
        $held = $user instanceof User ? app(PermissionSet::class)->rolesFor($user) : [];

        return [
            'role' => ['required', 'string', Rule::in($held)],
        ];
    }

    public function role(): string
    {
        return (string) $this->validated('role');
    }
}
