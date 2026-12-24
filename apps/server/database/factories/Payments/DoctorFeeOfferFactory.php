<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Payments\Models\DoctorFeeOffer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * An open offer of 600 taka for a video consult, made by the doctor; it starts its own thread.
 *
 * @extends Factory<DoctorFeeOffer>
 */
final class DoctorFeeOfferFactory extends Factory
{
    protected $model = DoctorFeeOffer::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'id' => fn (): string => (string) Str::uuid7(),
            'doctor_id' => Doctor::factory(),
            'speciality_id' => Speciality::factory(),
            'booking_kind' => 'scheduled',
            'mode' => 'video',
            'thread_id' => fn (array $attributes): mixed => $attributes['id'],
            'made_by_side' => 'doctor',
            'made_by' => fn (array $attributes): mixed => DB::table('doctors')->where('id', $attributes['doctor_id'])->value('user_id'),
            'fee_taka' => 600,
            'status' => 'open',
        ];
    }
}
