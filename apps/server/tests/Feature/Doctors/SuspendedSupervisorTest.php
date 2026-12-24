<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;

/*
 * A supervisor who is suspended keeps the seat and the role, but manages nobody while the suspension lasts (plan-WP-11
 * decisions 23 and 42): no member comes or goes by their hand and no swap is decided. Operations do that meanwhile.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    $this->shift = DutyShift::factory()->create([
        'starts_at' => '2027-01-20 03:00:00+00', 'ends_at' => '2027-01-20 07:00:00+00', 'published_at' => '2027-01-10 03:00:00+00',
    ]);
    $seat = function (array $roles, string $role): DutyShiftMember {
        $doctor = Doctor::factory()->create(['user_id' => FactorsFixtures::user($roles, kind: 'doctor')->id]);

        return DutyShiftMember::factory()->create(['duty_shift_id' => $this->shift->id, 'doctor_id' => $doctor->id, 'role' => $role]);
    };
    $this->boss = $seat(['DOC', 'SUP'], 'supervisor');
    $this->member = $seat(['DOC', 'DUT'], 'duty_doctor');
    $this->request = DutyShiftSwapRequest::factory()->create([
        'duty_shift_id' => $this->shift->id, 'duty_shift_member_id' => $this->member->id, 'requested_by' => $this->member->doctor->user_id,
    ]);
    $this->answers = function (User $user): array {
        $status = function (string $ability, mixed ...$subjects) use ($user): int {
            $answer = Gate::forUser($user->fresh())->inspect($ability, $subjects);

            return $answer->allowed() ? 200 : ($answer->status() ?? 403);
        };

        return [
            'members' => $status('manageMembers', $this->shift),
            'seat' => $status('manageMembers', $this->shift, $this->member),
            'swap' => $status('manageMembers', $this->shift, $this->request),
            'sees' => $status('viewOwn', $this->shift),
        ];
    };
});

it('manages nobody while suspended, still sees the shift, and manages again when brought back', function (): void {
    $user = $this->boss->doctor->user;
    expect(($this->answers)($user))->toBe(['members' => 200, 'seat' => 200, 'swap' => 200, 'sees' => 200]);

    DB::table('doctors')->where('id', $this->boss->doctor_id)->update(['is_bookable' => false, 'status' => 'suspended']);
    expect(($this->answers)($user))->toBe(['members' => 404, 'seat' => 404, 'swap' => 404, 'sees' => 200]);

    DB::table('doctors')->where('id', $this->boss->doctor_id)->update(['status' => 'approved']);
    expect(($this->answers)($user))->toBe(['members' => 200, 'seat' => 200, 'swap' => 200, 'sees' => 200]);
});

it('leaves operations in charge of the shift of a suspended supervisor', function (): void {
    DB::table('doctors')->where('id', $this->boss->doctor_id)->update(['is_bookable' => false, 'status' => 'suspended']);
    $staff = FactorsFixtures::user(['OPS'], kind: 'staff');

    expect(array_slice(($this->answers)($staff), 0, 3))->toBe(['members' => 200, 'seat' => 200, 'swap' => 200]);
});
