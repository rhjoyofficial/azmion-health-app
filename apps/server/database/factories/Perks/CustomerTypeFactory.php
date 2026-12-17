<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Modules\Perks\Models\CustomerType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a sample customer type that earns no extra tokens and is not the default.
 *
 * @extends Factory<CustomerType>
 */
final class CustomerTypeFactory extends Factory
{
    protected $model = CustomerType::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $number = fake()->unique()->numerify('#####');

        return [
            'key' => 'sample_type_'.$number,
            'name_en' => 'Sample type '.$number,
            'name_bn' => 'নমুনা ধরন '.$number,
            'token_earn_bp' => 0,
            'is_default' => false,
            'rules' => [],
        ];
    }
}
