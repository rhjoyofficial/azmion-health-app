<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Modules\Admin\Models\Area;
use App\Modules\Support\Models\Hospital;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an upazila health complex with an emergency room in a fresh draft `hospitals` rule set (entries can be
 * written only while the set is a draft), in a new upazila.
 *
 * @extends Factory<Hospital>
 */
final class HospitalFactory extends Factory
{
    protected $model = Hospital::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'rule_set_id' => fn (): string => SupportRuleSets::draft('hospitals'),
            // An upazila (the database refuses an area of another level, plan-WP-05 decision 2).
            'upazila_id' => fn (): string => Area::factory()->create()->id,
            'name_en' => 'Sample Upazila Health Complex',
            'name_bn' => 'নমুনা উপজেলা স্বাস্থ্য কমপ্লেক্স',
            'kind' => 'upazila_health_complex',
            'phone' => '+8801700000000',
            'address' => 'Sample road, sample upazila',
            'has_emergency' => true,
            'lat' => '22.150000',
            'lng' => '90.120000',
            'partner_id' => null,
            'sort' => 1,
        ];
    }
}
