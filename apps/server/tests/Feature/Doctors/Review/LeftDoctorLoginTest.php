<?php

declare(strict_types=1);

use App\Modules\Doctors\Models\Doctor;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\RecoveryFixtures as Recovery;
use Tests\Support\ReviewPages;

/*
 * Browser walk L5, kept on purpose (lead's word of 24 December 2026): a doctor who left keeps the login, to read the own
 * records. So the office can still help with a lost number or a forgotten PIN, and the doctor stays a doctor who left.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

it('still helps a doctor who left with the number and the PIN, and gives no work back', function (string $step): void {
    $doctor = Recovery::doctor();
    DB::table('doctors')->where('id', $doctor->id)->update(['status' => 'left', 'is_bookable' => false]);
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    AccessFixtures::signIn($admin);
    $card = ReviewPages::open($this, "/admin/doctors/{$doctor->id}", 'admin/doctors/show')['account'];
    expect($card['changePhone'])->not->toBeNull()
        ->and($card['resetSecondStep'])->not->toBeNull();
    $before = Recovery::marks($doctor);

    $step === 'phone' ? Recovery::change($admin, $doctor) : Recovery::reset($admin, $doctor);

    expect(Recovery::marks($doctor))->not->toBe($before)
        ->and(Doctor::query()->findOrFail($doctor->id)->only(['status', 'is_bookable']))->toBe(['status' => 'left', 'is_bookable' => false])
        ->and($doctor->user->refresh()->status)->toBe('active');
})->with(['phone', 'pin']);
