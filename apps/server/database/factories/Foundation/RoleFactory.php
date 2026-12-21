<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Modules\Foundation\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Default: a custom staff role. A custom role goes back to a system role (plan-WP-09 decision 55): the system role
 * of the same account kind first by code, else OPS; a system role goes back to none.
 *
 * @extends Factory<Role>
 */
final class RoleFactory extends Factory
{
    protected $model = Role::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'key' => 'custom_'.fake()->unique()->lexify('????????'),
            'code' => 'X'.strtoupper(fake()->unique()->lexify('?????')),
            'account_kind' => 'staff',
            'name_en' => fake()->jobTitle(),
            'name_bn' => 'কাস্টম ভূমিকা',
            'is_system' => false,
            'has_login' => true,
            'based_on_role_id' => fn (array $attributes): ?string => ($attributes['is_system'] ?? false) === true ? null : self::systemRoleId($attributes['account_kind'] ?? null),
        ];
    }

    private static function systemRoleId(mixed $accountKind): ?string
    {
        $id = DB::table('roles')->where('is_system', true)->where('account_kind', is_string($accountKind) ? $accountKind : 'staff')->orderBy('code')->value('id')
            ?? DB::table('roles')->where('code', 'OPS')->value('id');

        return is_string($id) ? $id : null;
    }
}
