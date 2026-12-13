<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Modules\Services\Models\CorporateAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a sample company with no contact details.
 *
 * @extends Factory<CorporateAccount>
 */
final class CorporateAccountFactory extends Factory
{
    protected $model = CorporateAccount::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'Sample '.fake()->unique()->lexify('??????').' Ltd',
            'contact_name' => null,
            'contact_phone' => null,
            'billing_note' => null,
            'is_sample' => true,
        ];
    }
}
