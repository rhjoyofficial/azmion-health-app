<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Models\User;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\UserRole;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserRole>
 */
final class UserRoleFactory extends Factory
{
    protected $model = UserRole::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'role_id' => fn (): string => Role::query()->where('code', 'PAT')->valueOrFail('id'),
        ];
    }

    /** The system role with this code (PAT, DOC, OPS ...); give the user the matching account kind. */
    public function code(string $code): static
    {
        return $this->state(fn (array $attributes) => [
            'role_id' => Role::query()->where('code', $code)->valueOrFail('id'),
        ]);
    }
}
