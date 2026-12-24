<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\ResetDoctorSecondStep;
use App\Modules\Doctors\Enums\RecoveryStep;
use App\Modules\Doctors\Events\DoctorPhoneChanged;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Actions\ResetSecondStep;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RecoveryFixtures as Recovery;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * The reset of a doctor's PIN and second step, and the rule it shares with the change of the number (plan-WP-11 decision 50):
 * both on one doctor inside the window need two different admins. Who holds both a number and a fresh PIN is the doctor.
 */

const WP11R3_WINDOW = 'doctors.account_recovery.second_admin_hours';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->one = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->two = AccessFixtures::staff(['ADM'], 'Admin Two');
    $this->doctor = Recovery::doctor();
});

function wp11r3_do(RecoveryStep $step, User $by, Doctor $doctor, string $phone = '01922-222222'): bool
{
    return $step === RecoveryStep::Phone ? Recovery::change($by, $doctor, $phone) : Recovery::reset($by, $doctor);
}

/** The id of the newest audit row of this step on this doctor, and what its row says about the step before it. @return array{string, string|null} */
function wp11r3_audit(RecoveryStep $step): array
{
    $rows = AccessFixtures::audits("doctor.{$step->value}");
    $row = end($rows);

    return [$row->id, json_decode((string) $row->after, true)['paired_audit_id'] ?? null];
}

describe('the reset', function (): void {
    it('takes the PIN and the authenticator, signs every device out and lets an applicant set a new PIN', function (): void {
        $applicant = ReviewFixtures::application('draft');
        $device = DeviceSession::factory()->create(['user_id' => $applicant->user_id, 'app' => 'web', 'platform' => 'web']);
        $phone = $applicant->user->phone_enc;

        expect(Recovery::reset($this->one, $applicant))->toBeFalse();

        $row = DB::table('user_two_factor')->where('user_id', $applicant->user_id)->first();
        expect($applicant->user->refresh()->pin_hash)->toBeNull()
            ->and($applicant->user->phone_enc)->toBe($phone)
            ->and([$row->method, $row->secret_enc, $row->recovery_codes_enc, $row->enrol_opened_by])->toBe(['pin', null, null, $this->one->id])
            ->and($device->refresh()->revoked_at)->not->toBeNull()
            ->and(array_slice(Recovery::marks($applicant), 2))->toBe(['2027-01-15 06:00:00+00', $this->one->id])
            ->and(AccessFixtures::notices($this->one, 'security.second_step_reset'))->toBe(1)
            ->and(AccessFixtures::notices($this->two, 'security.second_step_reset'))->toBe(1)
            ->and(AccessFixtures::notices($this->two, 'security.doctor_recovery_paired'))->toBe(0);
        $audit = AccessFixtures::audits('doctor.second_step_reset');
        expect($audit)->toHaveCount(1)
            ->and([$audit[0]->subject_type, $audit[0]->subject_id, $audit[0]->actor_user_id, $audit[0]->reason])
            ->toBe(['doctors', $applicant->id, $this->one->id, 'Forgot the PIN, called back']);

        auth()->logout();
        $this->flushSession();
        FlowsFixtures::webSignIn($applicant->user, 'console', pin: null)->assertRedirect('/console/sign-in/gates/set-pin');
    });

    it('is only for an admin with the key and a fresh second step, and never for oneself', function (): void {
        foreach (['OPS', 'ML', 'FIN'] as $role) {
            expect(fn () => Recovery::reset(AccessFixtures::staff([$role], $role), $this->doctor))->toThrow(AuthorizationException::class);
        }
        $version = Recovery::version($this->doctor, RecoveryStep::SecondStep);
        AccessFixtures::signIn($this->one, stepUp: false);
        expect(fn () => app(ResetDoctorSecondStep::class)->handle($this->one, $this->doctor->id, 'x', $version))->toThrow(AuthProblem::class)
            ->and(ReviewFixtures::refusal(fn () => Recovery::reset($this->one, $this->doctor, reason: ' ')))->toBe(['reason_missing', 422]);
        ReviewPages::samePerson($this->one, $this->doctor);
        expect(ReviewFixtures::refusal(fn () => Recovery::reset($this->one, $this->doctor)))->toBe(['own_record', 403]);

        FactorsFixtures::permissions(PermissionKeys::all());
        DB::table('user_roles')->where('user_id', $this->two->id)->update(['revoked_at' => '2027-01-15 05:00:00+00']);
        expect(fn () => Recovery::reset($this->two, $this->doctor))->toThrow(AuthorizationException::class)
            ->and($this->doctor->user->refresh()->pin_hash)->not->toBeNull()
            ->and(Recovery::marks($this->doctor))->toBe([null, null, null, null]);
    });

    it('refuses the second click and finds no erased application', function (): void {
        $version = Recovery::version($this->doctor, RecoveryStep::SecondStep);
        Recovery::reset($this->one, $this->doctor, $version);
        expect(fn () => Recovery::reset($this->one, $this->doctor, $version))->toThrow(StaleWrite::class)
            ->and(AccessFixtures::audits('doctor.second_step_reset'))->toHaveCount(1);

        $erased = ReviewFixtures::application('rejected');
        DB::table('doctors')->where('id', $erased->id)->update(['erased_at' => '2027-01-14 06:00:00+00']);
        expect(fn () => Recovery::reset($this->one, $erased, 'W/"x"'))->toThrow(ModelNotFoundException::class);
    });

    it('leaves a locked and a left doctor locked and left', function (): void {
        DB::table('users')->where('id', $this->doctor->user_id)->update(['status' => 'locked']);
        DB::table('doctors')->where('id', $this->doctor->id)->update(['status' => 'left', 'is_bookable' => false]);
        Recovery::reset($this->one, $this->doctor);

        expect([$this->doctor->user->refresh()->status, $this->doctor->refresh()->status, $this->doctor->user->pin_hash])->toBe(['locked', 'left', null]);
    });

    it('is saved from the card, with one line that says so', function (): void {
        AccessFixtures::signIn($this->one);
        $card = ReviewPages::open($this, "/admin/doctors/{$this->doctor->id}", 'admin/doctors/show')['account'];
        ReviewPages::send($this, 'POST', $card['resetSecondStep']['url'], ['reason' => 'Forgot the PIN', 'version' => $card['secondStepVersion']])
            ->assertStatus(303)->assertSessionHasNoErrors()->assertRedirect("/admin/doctors/{$this->doctor->id}")->assertSessionHas('inertia.flash_data.toast');

        // The same admin and the number: refused in words of their own, on no field of the form.
        ReviewPages::send($this, 'POST', $card['changePhone']['url'], ['phone' => Recovery::NEW, 'phone_confirmation' => Recovery::NEW, 'reason' => 'Lost SIM', 'version' => $card['phoneVersion']])
            ->assertStatus(303)->assertSessionHasErrors(['form']);
        expect(session('errors')->first('form'))->not->toMatch('/^[a-z_.]+$/')
            ->and(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain('1922222222')->not->toContain('doctors_admin.');
    });
});

describe('both on one doctor', function (): void {
    $orders = [
        'the number, then the PIN' => ['phone_changed', 'second_step_reset'],
        'the PIN, then the number' => ['second_step_reset', 'phone_changed'],
    ];

    it('is refused to the same admin inside the window, and nothing is written', function (string $first, string $second): void {
        [$first, $second] = [RecoveryStep::from($first), RecoveryStep::from($second)];
        wp11r3_do($first, $this->one, $this->doctor);
        $this->clock->advance('+23 hours');
        $before = [Recovery::marks($this->doctor), Recovery::factors($this->doctor), $this->doctor->user->refresh()->phone_enc, DB::table('audit_logs')->count(),
            DB::table('auth_events')->count(), DB::table('notifications')->count(), DB::table('auth_tickets')->count()];
        Event::fake([DoctorPhoneChanged::class]);

        expect(ReviewFixtures::refusal(fn () => wp11r3_do($second, $this->one, $this->doctor)))->toBe(['second_admin_required', 409])
            ->and([Recovery::marks($this->doctor), Recovery::factors($this->doctor), $this->doctor->user->refresh()->phone_enc, DB::table('audit_logs')->count(),
                DB::table('auth_events')->count(), DB::table('notifications')->count(), DB::table('auth_tickets')->count()])->toBe($before);
        Event::assertNotDispatched(DoctorPhoneChanged::class);
    })->with($orders);

    it('is done by another admin as the paired case: every admin is told, the rows are linked, the hold is asked', function (string $first, string $second): void {
        [$first, $second] = [RecoveryStep::from($first), RecoveryStep::from($second)];
        expect(wp11r3_do($first, $this->one, $this->doctor))->toBeFalse();
        [$firstId] = wp11r3_audit($first);
        $changed = $this->clock->now();
        $this->clock->advance('+2 hours');
        $changed = $second === RecoveryStep::Phone ? $this->clock->now() : $changed;
        Event::fake([DoctorPhoneChanged::class]);

        expect(wp11r3_do($second, $this->two, $this->doctor))->toBeTrue()
            ->and(wp11r3_audit($second)[1])->toBe($firstId)
            ->and(wp11r3_audit($first)[1])->toBeNull()
            ->and(AccessFixtures::notices($this->one, 'security.doctor_recovery_paired'))->toBe(1)
            ->and(AccessFixtures::notices($this->two, 'security.doctor_recovery_paired'))->toBe(1)
            ->and(AccessFixtures::notices($this->doctor->user, 'security.doctor_recovery_paired'))->toBe(0);
        Event::assertDispatchedTimes(DoctorPhoneChanged::class, 1);
        Event::assertDispatched(DoctorPhoneChanged::class, fn (DoctorPhoneChanged $event): bool => $event->doctorId === $this->doctor->id
            && $event->withSecondStepReset && $event->changedAt->equalTo($changed));
    })->with($orders);

    it('may be done by the same admin again once the window is over', function (string $first, string $second): void {
        [$first, $second] = [RecoveryStep::from($first), RecoveryStep::from($second)];
        wp11r3_do($first, $this->one, $this->doctor);
        $this->clock->advance('+24 hours')->advance('-1 second');
        expect(ReviewFixtures::refusal(fn () => wp11r3_do($second, $this->one, $this->doctor)))->toBe(['second_admin_required', 409]);

        $this->clock->advance('+2 seconds');
        Event::fake([DoctorPhoneChanged::class]);
        expect(wp11r3_do($second, $this->one, $this->doctor))->toBeFalse()
            ->and(wp11r3_audit($second)[1])->toBeNull()
            ->and(AccessFixtures::notices($this->two, 'security.doctor_recovery_paired'))->toBe(0);
        // A plain change says so to WP-13; a plain reset has nothing to say to it.
        Event::assertDispatchedTimes(DoctorPhoneChanged::class, $second === RecoveryStep::Phone ? 1 : 0);
        Event::assertNotDispatched(DoctorPhoneChanged::class, fn (DoctorPhoneChanged $event): bool => $event->withSecondStepReset);
    })->with($orders);

    it('follows the setting', function (string $first, string $second): void {
        [$first, $second] = [RecoveryStep::from($first), RecoveryStep::from($second)];
        ReviewFixtures::setting(WP11R3_WINDOW, 48);
        wp11r3_do($first, $this->one, $this->doctor);
        $this->clock->advance('+47 hours');
        expect(ReviewFixtures::refusal(fn () => wp11r3_do($second, $this->one, $this->doctor)))->toBe(['second_admin_required', 409]);

        ReviewFixtures::setting(WP11R3_WINDOW, 1);
        expect(wp11r3_do($second, $this->one, $this->doctor))->toBeFalse();
    })->with($orders);

    it('counts for each doctor alone, and the same step twice is no pair', function (): void {
        $other = ReviewFixtures::doctor();
        Recovery::change($this->one, $this->doctor);
        expect(Recovery::reset($this->one, $other))->toBeFalse()
            ->and(Recovery::change($this->one, $this->doctor, '01833-333333'))->toBeFalse();
    });

    it('names no doctor and no admin in the notice, in both languages', function (): void {
        Recovery::change($this->one, $this->doctor);
        Recovery::reset($this->two, $this->doctor);

        $rows = DB::table('notification_templates')->where('key', 'security.doctor_recovery_paired')->where('channel', 'in_app')->get();
        expect($rows->pluck('locale')->sort()->values()->all())->toBe(['bn', 'en']);
        foreach ($rows as $row) {
            expect($row->title.$row->body)->not->toContain('{{');
        }
    });

    it('stands in the history of the doctor for an admin, with both numbers masked', function (): void {
        Recovery::change($this->one, $this->doctor);
        Recovery::reset($this->two, $this->doctor);
        $rows = ReviewPages::open($this, "/admin/doctors/{$this->doctor->id}?tab=history", 'admin/doctors/show')['history']['audit']['data'];

        expect(array_column($rows, 'action'))->toContain('doctor.phone_changed', 'doctor.second_step_reset')
            ->and(json_encode($rows, JSON_THROW_ON_ERROR))->toContain('*******222');
    });
});

/** Does this class get $wanted from the container, itself or through one of ours? @param array<string, bool> $seen */
function wp11r3_reaches(string $class, string $wanted, array &$seen): bool
{
    if ($class === $wanted) {
        return true;
    }
    if (isset($seen[$class]) || ! str_starts_with($class, 'App\\') || ! class_exists($class)) {
        return false;
    }
    $seen[$class] = true;

    return wp11r3_asks((new ReflectionClass($class))->getConstructor(), $wanted, $seen);
}

/** @param array<string, bool> $seen */
function wp11r3_asks(?ReflectionMethod $method, string $wanted, array &$seen): bool
{
    foreach ($method?->getParameters() ?? [] as $parameter) {
        $type = $parameter->getType();
        if ($type instanceof ReflectionNamedType && wp11r3_reaches($type->getName(), $wanted, $seen)) {
            return true;
        }
    }

    return false;
}

it('is the only way to the reset of Foundation for a doctor: no other route reaches it', function (): void {
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        [$class, $method] = [...explode('@', $route->getActionName()), '__invoke'];
        $seen = [];
        if ($class !== Closure::class && class_exists($class) && method_exists($class, $method)
            && (wp11r3_reaches($class, ResetSecondStep::class, $seen) || wp11r3_asks(new ReflectionMethod($class, $method), ResetSecondStep::class, $seen))) {
            $found[] = $route->getName();
        }
    }
    sort($found);
    expect($found)->toBe(['admin.doctors.second-step.reset', 'admin.staff-approvals.approve', 'admin.staff-approvals.cancel', 'admin.staff-approvals.refuse',
        'admin.staff.phone', 'admin.staff.reset-second-step']);

    // The two of the staff pages do not find a doctor, and an approval can only have come from one of them.
    AccessFixtures::signIn($this->one);
    $this->postJson("/admin/staff/{$this->doctor->user_id}/reset-second-step", ['reason' => 'x'])->assertNotFound();
    $this->postJson("/admin/staff/{$this->doctor->user_id}/phone", ['phone' => Recovery::NEW, 'phoneAgain' => Recovery::NEW, 'reason' => 'x'])->assertNotFound();
    expect($this->doctor->user->refresh()->pin_hash)->not->toBeNull();
});
