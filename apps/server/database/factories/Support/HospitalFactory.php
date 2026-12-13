<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Modules\Support\Models\Hospital;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an upazila health complex with an emergency room in a fresh draft `hospitals` rule set (entries can be
 * written only while the set is a draft). upazila_id names no real area yet: areas come with WP-05.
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
            // FK to areas comes with WP-05 (plan-WP-04 decision 1): any uuid for now.
            'upazila_id' => (string) Str::uuid7(),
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
