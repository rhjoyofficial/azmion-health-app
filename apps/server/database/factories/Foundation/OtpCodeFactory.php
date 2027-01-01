<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\Support\CodePurpose;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<OtpCode>
 */
final class OtpCodeFactory extends Factory
{
    protected $model = OtpCode::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801'.fake()->numerify('#########')),
            'purpose' => 'sign_in',
            'audience' => 'patient',
            'asked_by_user_id' => fn (array $attributes): ?string => CodePurpose::tryFrom((string) $attributes['purpose'])?->namesAsker() === true
                ? User::factory()->kind('staff')->create()->id : null,
            'code_hash' => Hash::make('123456'),
            'attempts' => 0,
            'expires_at' => CarbonImmutable::now()->addMinutes(5),
        ];
    }
}
