<?php

declare(strict_types=1);

use App\Core\Database\Casts\PgArray;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Support\Models\DangerSign;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\DutyFixtures as Duty;
use Tests\Support\DutyPagesContract;
use Tests\Support\OfficeFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/* The page of the duty doctor (plan-WP-12, route table 12b, decisions 38 to 40): the own offer, the own patient, two numbers. */

beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    $this->clock = Q::boot();
    $this->doctor = RosterFixtures::doctor(name: 'One');
    $this->shift = Q::shift($this->doctor);
    $this->login = Q::login($this->doctor);
});

/** @return array<string, mixed> DutyDeskPage */
function wp12b_g_desk(object $test): array
{
    $props = Duty::page($test->login, Duty::DESK, 'DutyDeskPage');
    expect(DutyPagesContract::mismatches('DutyDeskPage', $props))->toBe([]);

    return $props;
}

it('shows the shift, the switch and how many wait', function (): void {
    Q::inLine();
    Q::inLine();
    $desk = wp12b_g_desk($this);

    expect($desk)->toMatchArray(['serverNow' => '2027-01-15T06:00:00Z', 'doctorId' => $this->doctor->id, 'shiftEndsAt' => '2027-01-15T11:00:00Z', 'switch' => 'available',
        'waiting' => 2, 'doctors' => 1, 'offer' => null, 'patient' => null, 'lineUrl' => null])
        ->and($desk['statusUrl'])->toEndWith('/console/duty/status');
});

it('says nothing of the patient before the yes', function (): void {
    $booking = Q::inLine(isUrgent: true);
    Q::tick();
    $desk = wp12b_g_desk($this);
    $entry = Q::entry($booking);

    expect($desk['offer'])->toBe(['entryId' => $entry->id, 'mode' => 'video', 'enteredAt' => '2027-01-15T06:00:00Z', 'expiresAt' => '2027-01-15T06:00:30Z',
        'acceptUrl' => "/console/duty/offers/{$entry->id}/accept", 'declineUrl' => "/console/duty/offers/{$entry->id}/decline"])
        ->and($desk['patient'])->toBeNull()
        ->and(json_encode($desk))->not->toContain($booking->id)->not->toContain($booking->person_id)
        ->and(OfficeFixtures::reads($this->login))->toBe([]);

    // The seconds are over, and the runner has not looked yet.
    $this->clock->advance('30 seconds');
    expect(wp12b_g_desk($this)['offer'])->toBeNull();
});

it('shows no offer of a colleague', function (): void {
    $two = RosterFixtures::doctor(name: 'Two');
    DB::table('duty_shift_members')->insert(['duty_shift_id' => $this->shift->id, 'doctor_id' => $two->id, 'role' => 'duty_doctor', 'availability' => 'available', 'last_assigned_at' => now()]);
    $booking = Q::inLine();
    Q::tick();
    expect(Q::entry($booking)->offered_doctor_id)->toBe($this->doctor->id);
    $this->login = Q::login($two);

    expect(wp12b_g_desk($this))->toMatchArray(['waiting' => 1, 'doctors' => 2, 'offer' => null, 'patient' => null]);
});

it('shows the patient after the yes with the signs in the language of the page, and writes that it was read', function (string $locale, string $sign): void {
    [$user, $person] = BookingFixtures::patient();
    DB::table('persons')->where('id', $person->id)->update(['display_name' => 'Rahima Begum']);
    $signs = [DangerSign::factory()->create(['label_bn' => 'বুকে ব্যথা', 'label_en' => 'Chest pain'])];
    $check = DangerSignCheck::factory()->create(['person_id' => $person->id, 'checked_by_user_id' => $user->id, 'outcome' => 'emergency_shown', 'created_at' => now(), 'ticked_sign_ids' => [$signs[0]->id]]);
    $booking = Q::paid(Q::unpaid($user, $person, ['danger_check_id' => $check->id]));
    Q::tick();
    $this->clock->advance('10 seconds');
    Q::taken($booking, $this->doctor);
    $entry = Q::entry($booking);
    $this->withCookie('locale', $locale);
    DB::table('users')->where('id', $this->login->id)->update(['locale' => $locale]);
    $this->login->refresh();
    $desk = wp12b_g_desk($this);

    expect($desk['patient'])->toBe(['entryId' => $entry->id, 'name' => 'Rahima Begum', 'mode' => 'video', 'label' => 'first', 'assignedAt' => '2027-01-15T06:00:10Z',
        'signs' => [$sign], 'bookingUrl' => "/console/bookings/{$booking->id}", 'callUrl' => null, 'finishUrl' => "/console/duty/patients/{$entry->id}/finish"])
        ->and($desk)->toMatchArray(['switch' => 'busy', 'waiting' => 0, 'offer' => null])
        ->and(OfficeFixtures::reads($this->login))->toBe([[$person->id, 'consult', 'DUT', $booking->id]]);
})->with(['Bangla' => ['bn', 'বুকে ব্যথা'], 'English' => ['en', 'Chest pain']]);

it('writes one line for the same patient in a quarter of an hour, though the page asks every ten seconds', function (): void {
    $booking = Q::inLine();
    Q::tick();
    Q::taken($booking, $this->doctor);
    foreach (range(1, 4) as $_) {
        wp12b_g_desk($this);
        $this->clock->advance('10 seconds');
    }
    expect(OfficeFixtures::reads($this->login))->toHaveCount(1);
    $this->clock->advance('15 minutes');
    wp12b_g_desk($this);
    expect(OfficeFixtures::reads($this->login))->toHaveCount(2);
});

it('leads the supervisor of the shift to the line, and offers them nobody', function (): void {
    $this->login = Duty::leader($this->shift);
    Q::inLine();

    expect(wp12b_g_desk($this))->toMatchArray(['lineUrl' => '/console/duty/queue', 'waiting' => 1, 'offer' => null, 'patient' => null, 'shiftEndsAt' => '2027-01-15T11:00:00Z']);
});

it('is empty without a shift that runs', function (string $why): void {
    $booking = Q::inLine();
    Q::tick();
    if ($why === 'after the shift') {
        Q::taken($booking, $this->doctor);
        DB::table('duty_shifts')->update(['ends_at' => '2027-01-15 05:59:00+00']);
    } elseif ($why === 'suspended') {
        DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);
    } elseif ($why === 'taken off') {
        DB::table('duty_shift_members')->where('doctor_id', $this->doctor->id)->update(['checked_out_at' => now()]);
    } else {
        DB::table('duty_shifts')->update(['kind' => 'chat_review', 'rate_setting_key' => 'shifts.rate.chat_review_hour_taka']);
    }

    expect(wp12b_g_desk($this))->toMatchArray(['shiftEndsAt' => null, 'switch' => null, 'waiting' => 0, 'doctors' => 0, 'offer' => null, 'patient' => null, 'lineUrl' => null]);
})->with(['after the shift', 'suspended', 'taken off', 'another kind of shift']);

it('is a 404 for a login without a doctor and a 403 without the right', function (): void {
    OfficeFixtures::signIn(AccessFixtures::staff(['DUT'], kind: 'doctor'), Surface::Console);
    OfficeFixtures::visit(Duty::DESK)->assertNotFound();
    DB::table('user_roles')->where('user_id', $this->login->id)->delete();
    OfficeFixtures::signIn($this->login, Surface::Console);
    OfficeFixtures::visit(Duty::DESK)->assertForbidden();
});

it('takes the two answers on the page and leads back to it', function (): void {
    $booking = Q::inLine();
    Q::tick();
    $entry = Q::entry($booking);
    Duty::press($this->login, Duty::DESK."/offers/{$entry->id}/decline")->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect(Duty::DESK);
    expect(Q::entry($booking)->declined_doctor_ids)->toBe([$this->doctor->id]);

    DB::table('queue_entries')->where('id', $entry->id)->update(['declined_doctor_ids' => PgArray::literal([])]);
    Q::tick();
    Duty::press($this->login, Duty::DESK."/offers/{$entry->id}/accept")->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect(Duty::DESK);
    expect(Q::state($booking)[1])->toBe('assigned');
    Duty::press($this->login, Duty::DESK."/offers/{$entry->id}/decline")->assertSessionHasErrors('form');
});
