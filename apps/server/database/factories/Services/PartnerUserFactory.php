<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Models\User;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a staff member of a fresh partner, on a fresh partner login, with its mirrored scoped role (role PU,
 * scope partner) written in the same transaction, as the database expects at commit (plan-WP-05 R17).
 *
 * @extends Factory<PartnerUser>
 */
final class PartnerUserFactory extends Factory
{
    protected $model = PartnerUser::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'partner_id' => Partner::factory(),
            'user_id' => User::factory()->kind('partner'),
            'role' => 'staff',
            'revoked_at' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (PartnerUser $partnerUser): void {
            UserRole::factory()->code('PU')->create([
                'user_id' => $partnerUser->getAttribute('user_id'),
                'scope_type' => 'partner',
                'scope_id' => $partnerUser->getAttribute('partner_id'),
            ]);
        });
    }
}
