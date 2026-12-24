<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RecoveryFixtures as Recovery;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * The way to an applicant who forgot the PIN (plan-WP-11 decision 4, R9 (a)): the application page leads to the page with the
 * account card, and whoever never sent anything stands on no list, so an admin finds that one login by its exact number.
 */

const WP11R4_NUMBER = '+8801744444444';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::actor(['ADM']);
});

/** The form of the list of doctors, as the page sends it. */
function wp11r4_find(string $phone, string $reason = 'Called support, forgot the PIN'): TestResponse
{
    return ReviewPages::send(test(), 'POST', '/admin/doctors/find', ['phone' => $phone, 'reason' => $reason]);
}

function wp11r4_numbered(Doctor $doctor, string $phone = WP11R4_NUMBER): Doctor
{
    Recovery::number($doctor->user, $phone);

    return $doctor->refresh();
}

it('leads to the one login with this exact number, however it was typed', function (string $status, string $typed): void {
    $doctor = wp11r4_numbered(in_array($status, ['approved', 'left'], true) ? ReviewFixtures::doctor(values: ['status' => $status]) : ReviewFixtures::application($status));

    wp11r4_find($typed)->assertStatus(303)->assertSessionHasNoErrors()->assertRedirect("/admin/doctors/{$doctor->id}");

    $card = ReviewPages::open($this, "/admin/doctors/{$doctor->id}", 'admin/doctors/show')['account'];
    expect($card['resetSecondStep'])->not->toBeNull();
})->with(['draft', 'applied', 'approved', 'left'])->with([WP11R4_NUMBER, '01744-444444', '০১৭৪৪ ৪৪৪৪৪৪']);

it('gives one and the same answer for every number that leads nowhere', function (): void {
    Recovery::number(FlowsFixtures::patient(), '+8801811111111');
    Recovery::number(AccessFixtures::staff(['OPS'], 'Operator'), '+8801822222222');
    $erased = wp11r4_numbered(ReviewFixtures::application('rejected'), '+8801833333333');
    DB::table('doctors')->where('id', $erased->id)->update(['erased_at' => '2027-01-14 06:00:00+00']);
    wp11r4_numbered(ReviewFixtures::application('draft'));

    $answers = [];
    foreach (['nobody' => '01855-555555', 'a patient' => '01811-111111', 'a colleague' => '01822-222222', 'an erased one' => '01833-333333', 'one digit off' => '01744-444445'] as $phone) {
        $answer = wp11r4_find($phone)->assertStatus(303);
        $answers[] = [$answer->headers->get('Location'), ApplyFixtures::errors()];
    }

    expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1)
        ->and(array_keys($answers[0][1]))->toBe(['phone'])
        ->and($answers[0][1]['phone'])->not->toMatch('/^[a-z_.]+$/');
});

it('tells an admin who may not open that page the same as for no doctor at all', function (): void {
    // The key of the reset alone opens an applicant and not a doctor at work (DoctorAdminPolicy).
    FactorsFixtures::permissions([PermissionKeys::SECOND_STEP_RESET]);
    $doctor = wp11r4_numbered(ReviewFixtures::doctor());
    wp11r4_find('01744-444444')->assertStatus(303)->assertSessionHasErrors(['phone']);

    wp11r4_numbered($doctor, '+8801866666666');
    $draft = wp11r4_numbered(ReviewFixtures::application('draft'));
    wp11r4_find('01744-444444')->assertRedirect("/admin/doctors/{$draft->id}");
});

it('writes every look-up down with the reason, one that found nobody too, and no number anywhere', function (): void {
    $doctor = wp11r4_numbered(ReviewFixtures::application('draft'));
    wp11r4_find('01744-444444');
    $this->clock->advance('+1 minute');
    wp11r4_find('01855-555555', 'Somebody called');

    $rows = array_map(fn (object $row): array => [$row->subject_type, $row->subject_id, $row->actor_user_id, $row->reason], AccessFixtures::audits('doctor.looked_up'));
    expect($rows)->toBe([['doctors', $doctor->id, $this->admin->id, 'Called support, forgot the PIN'], ['users', $this->admin->id, $this->admin->id, 'Somebody called']]);
    foreach (DB::table('audit_logs')->selectRaw('row_to_json(audit_logs)::text AS line')->pluck('line') as $line) {
        expect($line)->not->toContain('744444444')->not->toContain('855555555');
    }
    expect(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain('744444444')->not->toContain('855555555')
        ->and(session()->hasOldInput())->toBeFalse();
});

it('stands in the history of a doctor for whoever may reset the PIN', function (): void {
    $doctor = wp11r4_numbered(ReviewFixtures::doctor());
    wp11r4_find('01744-444444');

    $rows = fn (): array => array_column(ReviewPages::open($this, "/admin/doctors/{$doctor->id}?tab=history", 'admin/doctors/show')['history']['audit']['data'], 'action');
    expect($rows())->toContain('doctor.looked_up');
    AccessFixtures::actor(['ML']);
    expect($rows())->not->toContain('doctor.looked_up');
});

it('refuses what is no mobile number and an empty reason, on the field and without a trace', function (string $phone, string $reason, string $field): void {
    wp11r4_find($phone, $reason)->assertStatus(303)->assertSessionHasErrors([$field]);

    expect(session('errors')->first($field))->not->toMatch('/^[a-z_.]+$/')
        ->and(AccessFixtures::audits('doctor.looked_up'))->toBe([]);
})->with([['0123', 'Called', 'phone'], ['', 'Called', 'phone'], ['01744-444444', ' ', 'reason'], ['01744-444444', str_repeat('a', 501), 'reason']]);

it('has a route with its key and the hourly limit of the look-ups by phone, and is closed to everybody else', function (): void {
    $route = Route::getRoutes()->getByName('admin.doctors.find');
    expect($route?->uri())->toBe('admin/doctors/find')
        ->and($route->methods())->toBe(['POST'])
        ->and($route->gatherMiddleware())->toContain('auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:foundation.second_step.reset', 'throttle:patient_lookup')->not->toContain('step_up');

    ReviewFixtures::setting('rate_limits.patient_lookup', [2, 60]);
    foreach (range(1, 3) as $try) {
        wp11r4_find('01855-555555');
    }
    expect(AccessFixtures::audits('doctor.looked_up'))->toHaveCount(2);

    foreach (['OPS', 'ML', 'FIN'] as $role) {
        AccessFixtures::actor([$role]);
        $this->postJson('/admin/doctors/find')->assertForbidden();
    }
    $doctor = ReviewFixtures::doctor();
    AccessFixtures::signIn($doctor->user);
    $this->postJson('/admin/doctors/find')->assertForbidden()->assertJsonPath('code', 'wrong_surface');
    auth()->logout();
    $this->flushSession();
    $this->postJson('/admin/doctors/find')->assertUnauthorized();
});

it('is offered on the list of doctors to the key alone', function (): void {
    $offer = fn (): ?array => ReviewPages::open($this, '/admin/doctors', 'admin/doctors/index')['findByPhone'];
    expect($offer())->toBe(['url' => url('/admin/doctors/find'), 'stepUp' => false]);

    AccessFixtures::actor(['ML']);
    expect($offer())->toBeNull();
});

it('is not needed for an application that was sent: its page leads to the account card', function (string $status): void {
    $doctor = ReviewFixtures::application($status);
    $link = fn (User $reader): ?string => ReviewPages::open($this, "/admin/doctor-applications/{$doctor->id}", 'admin/doctor-applications/show')['actions']['resetSecondStep'];

    expect($link($this->admin))->toBe(url("/admin/doctors/{$doctor->id}"))
        ->and(ReviewPages::open($this, "/admin/doctors/{$doctor->id}", 'admin/doctors/show')['account'])->not->toBeNull()
        ->and($link(AccessFixtures::actor(['ML'])))->toBeNull();

    // Each of the two keys of the card is enough, and nobody is led to their own.
    foreach ([PermissionKeys::ROLES_MANAGE, PermissionKeys::SECOND_STEP_RESET] as $key) {
        $reader = AccessFixtures::actor(['FIN']);
        FactorsFixtures::permissions([PermissionKeys::DOCTOR_APPLICATIONS_DECIDE, $key]);
        expect($link($reader))->toBe(url("/admin/doctors/{$doctor->id}"));
    }
    ReviewPages::samePerson($reader, $doctor);
    expect($link($reader))->toBeNull();
})->with(['applied', 'under_review', 'rejected']);
