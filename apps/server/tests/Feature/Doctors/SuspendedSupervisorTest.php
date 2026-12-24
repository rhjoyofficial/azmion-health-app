<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Doctors\Support\SwapNotices;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\SettingsFixtures;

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

it('shows a suspended supervisor the own shift, and neither the names on it nor the requests of the others', function (): void {
    $this->withoutVite();
    $user = $this->boss->doctor->user;
    $read = function () use ($user): array {
        $this->app['auth']->forgetGuards();
        $page = $this->actingAs($user->fresh())->withSession(FlowsFixtures::webSession($user, Surface::Console))
            ->withHeaders(SettingsFixtures::inertia())->get('/console/shifts?week=2027-01-18')->assertOk();
        $this->flushHeaders();

        return [
            'shifts' => count($page->json('props.shifts')),
            'supervised' => count($page->json('props.supervised')),
            'swapDecisions' => count($page->json('props.swapDecisions')),
            'seatChoices' => $page->json('props.seatChoices') !== [],
            'requests' => DutyShiftSwapRequest::query()->visibleTo($user->fresh())->count(),
        ];
    };
    $status = fn (string $to): int => DB::table('doctors')->where('id', $this->boss->doctor_id)->update(['is_bookable' => false, 'status' => $to]);

    expect($read())->toBe(['shifts' => 1, 'supervised' => 1, 'swapDecisions' => 1, 'seatChoices' => true, 'requests' => 1]);
    $status('suspended');
    expect($read())->toBe(['shifts' => 1, 'supervised' => 0, 'swapDecisions' => 0, 'seatChoices' => false, 'requests' => 0]);
    $status('approved');
    expect($read())->toBe(['shifts' => 1, 'supervised' => 1, 'swapDecisions' => 1, 'seatChoices' => true, 'requests' => 1]);
});

it('does not tell a suspended supervisor that a request waits', function (): void {
    $user = $this->boss->doctor->user;
    $told = fn (): int => DB::table('notifications')->where('user_id', $user->id)->count();
    DB::table('doctors')->where('id', $this->boss->doctor_id)->update(['is_bookable' => false, 'status' => 'suspended']);
    SwapNotices::waiting($this->shift, $this->member->doctor->user_id);
    expect($told())->toBe(0);

    DB::table('doctors')->where('id', $this->boss->doctor_id)->update(['status' => 'approved']);
    SwapNotices::waiting($this->shift, $this->member->doctor->user_id);
    expect($told())->toBe(1);
});
