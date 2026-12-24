<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * An open give-up of a new seat, naming no colleague. The requester is the doctor of the seat.
 *
 * @extends Factory<DutyShiftSwapRequest>
 */
final class DutyShiftSwapRequestFactory extends Factory
{
    protected $model = DutyShiftSwapRequest::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'duty_shift_member_id' => DutyShiftMember::factory(),
            'duty_shift_id' => fn (array $attributes): mixed => DB::table('duty_shift_members')->where('id', $attributes['duty_shift_member_id'])->value('duty_shift_id'),
            'requested_by' => fn (array $attributes): mixed => DB::table('duty_shift_members')->join('doctors', 'doctors.id', '=', 'duty_shift_members.doctor_id')
                ->where('duty_shift_members.id', $attributes['duty_shift_member_id'])->value('doctors.user_id'),
            'kind' => 'give_up',
            'status' => 'open',
        ];
    }

    /** A swap with this colleague, who has not answered. */
    public function with(Doctor $colleague): static
    {
        return $this->state(fn (array $attributes) => ['kind' => 'swap', 'to_doctor_id' => $colleague->id, 'colleague_answer' => 'waiting']);
    }
}
