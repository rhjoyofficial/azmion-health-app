<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Models\User;
use App\Modules\Perks\Models\Coupon;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default: an active fixed 50 taka coupon for bookings, valid from yesterday for 30 days, one use per user, 20 uses in all
 * (1,000 taka: below what needs a second person). percent() makes a percent coupon of at most 100 taka.
 *
 * @extends Factory<Coupon>
 */
final class CouponFactory extends Factory
{
    protected $model = Coupon::class;

    /**
     * The guard of a coupon reads its limit from the settings (014010); an empty test database gets them here.
     *
     * @param  Collection<int, Coupon>  $results
     */
    protected function store(Collection $results): void
    {
        if (! DB::table('setting_definitions')->where('key', 'money.two_person_threshold_taka')->exists()) {
            (new SettingDefinitionSeeder)->run();
        }
        parent::store($results);
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'code' => fn (): string => 'SAMPLE'.Str::upper(Str::random(8)),
            'kind' => 'fixed',
            'value_bp' => null,
            'value_taka' => 50,
            'max_discount_taka' => null,
            'min_spend_taka' => 0,
            'applies_to' => ['booking'],
            'valid_from' => CarbonImmutable::now()->subDay(),
            'valid_to' => CarbonImmutable::now()->addDays(30),
            'max_uses' => 20,
            'max_uses_per_user' => 1,
            'is_active' => true,
            'created_by' => User::factory(),
        ];
    }

    public function percent(int $basisPoints): static
    {
        return $this->state(['kind' => 'percent', 'value_bp' => $basisPoints, 'value_taka' => null, 'max_discount_taka' => 100]);
    }
}
