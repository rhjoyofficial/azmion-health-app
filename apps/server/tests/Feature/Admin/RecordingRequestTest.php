<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Admin\Actions\Recordings\RecordingRequests;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Admin\Support\CasesOfRecordings;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

uses(RefreshDatabase::class);

/* plan-WP-16 decision 36: a recording after its time is asked for, decided by one person of the office and delivered by another. */

beforeEach(fn () => MessageFixtures::boot());

function request16_code(Closure $do): ?string
{
    try {
        $do();
    } catch (ReviewRefused $refused) {
        return $refused->problem;
    }

    return null;
}

/** Somebody of the office, signed in with a fresh PIN. */
function request16_office(string $role): User
{
    $staff = AccessFixtures::staff([$role]);
    AccessFixtures::signIn($staff);

    return $staff;
}

it('goes from the question to a new window of three days, and closes by itself', function (): void {
    $user = User::factory()->create();
    $recording = Recording::factory()->create();
    $requests = app(RecordingRequests::class);
    $request = $requests->ask($user, $recording->id, 'I forgot what the doctor said about the tablets.');
    expect(DB::table('recording_requests')->value('reason_enc'))->not->toContain('tablets')
        ->and(request16_code(fn () => $requests->ask($user, $recording->id, 'Once more, please.')))->toBe('request_open');

    $lead = request16_office('ML');
    expect(request16_code(fn () => $requests->deliver($lead, $request->id)))->toBe('already_decided');
    $requests->decide($lead, $request->id, true, 'Own consult, no reason against it');
    expect(request16_code(fn () => $requests->decide($lead, $request->id, false, 'Changed my mind')))->toBe('already_decided')
        ->and(app(CasesOfRecordings::class)->deliveredTo($recording->id))->toBeNull();

    expect(request16_code(fn () => $requests->deliver($lead, $request->id)))->toBe('second_person')->and($request->refresh()->status)->toBe('approved');
    $second = request16_office('OPS');
    $requests->deliver($second, $request->id);
    expect($request->refresh()->delivered_by)->toBe($second->id);
    $window = app(CasesOfRecordings::class)->deliveredTo($recording->id);
    expect($window?->requestId)->toBe($request->id)->and((int) round(app(Clock::class)->now()->diffInHours($window?->until)))->toBe(72)
        ->and(DB::table('notifications')->where('user_id', $user->id)->where('template_key', 'recording.request_ready')->count())->toBe(1);

    TestClock::install(app(Clock::class)->now()->addHours(73)->format('Y-m-d H:i:s'));
    app()->forgetScopedInstances();
    $requests = app(RecordingRequests::class);
    expect(app(CasesOfRecordings::class)->deliveredTo($recording->id))->toBeNull()->and($requests->closeOld())->toBe(1)
        ->and($request->refresh()->status)->toBe('closed')->and(request16_code(fn () => $requests->ask($user, $recording->id, 'I need it once more.')))->toBeNull();
});

it('tells whoever asked when it is refused, and nobody decides about their own', function (): void {
    $staff = request16_office('ML');
    $requests = app(RecordingRequests::class);
    $own = RecordingRequest::factory()->create(['requested_by' => $staff->id]);
    expect(request16_code(fn () => $requests->decide($staff, $own->id, true, 'It is mine')))->toBe('own_request');

    $other = RecordingRequest::factory()->create();
    $requests->decide($staff, $other->id, false, 'The recording is part of a court case');
    expect($other->refresh()->status)->toBe('rejected')->and(DB::table('notifications')->where('user_id', $other->requested_by)->where('template_key', 'recording.request_refused')->count())->toBe(1);
});

it('is decided and opened by nobody who stands on a side of it', function (Closure $of): void {
    [$manager, , $group, $child] = RightsFixtures::family();
    [$husband, $his] = PeopleFixtures::patient('Karim Uddin', '1985-01-01');
    PeopleFixtures::adult($group, $his);
    $consult = Consult::factory()->inProgress()->create(['booking_id' => Booking::factory()->create(['person_id' => $child->id])->id]);
    $recording = Recording::factory()->create(['consult_id' => $consult->id]);
    $staff = $of($consult, $husband, $child);
    AccessFixtures::signIn($staff);
    $requests = app(RecordingRequests::class);

    $asked = RecordingRequest::factory()->create(['recording_id' => $recording->id, 'requested_by' => $manager->id]);
    expect(request16_code(fn () => $requests->decide($staff, $asked->id, true, 'I know this family well')))->toBe('own_request')
        ->and(request16_code(fn () => $requests->decide($staff, $asked->id, false, 'I know this family well')))->toBe('own_request');
    $asked->update(['status' => 'approved', 'approved_by' => User::factory()->kind('staff')->create()->id]);
    expect(request16_code(fn () => $requests->deliver($staff, $asked->id)))->toBe('own_request')->and($asked->refresh()->only(['status', 'delivered_by']))->toBe(['status' => 'approved', 'delivered_by' => null]);
})->with([
    'the husband of the mother who asked' => [fn (Consult $consult, User $husband, Person $child): User => $husband],
    'the husband with his login of the office' => [fn (Consult $consult, User $husband, Person $child): User => request16_sameNumber(AccessFixtures::staff(['ML']), $husband)],
    'who only cares for the child' => [fn (Consult $consult, User $husband, Person $child): User => BookingFixtures::caregiver($child, ['bookings'], null, $husband)],
    'the doctor of the consult with a role in the office' => [fn (Consult $consult, User $husband, Person $child): User => request16_sameNumber(AccessFixtures::staff(['ADM']), User::query()->findOrFail(Doctor::query()->findOrFail($consult->doctor_id)->user_id))],
    'a guest of the call' => [function (Consult $consult, User $husband, Person $child): User {
        $guest = AccessFixtures::staff(['OPS']);
        CallParticipant::factory()->create(['call_session_id' => CallSession::factory()->create(['consult_id' => $consult->id])->id, 'user_id' => $guest->id, 'role' => 'guardian']);

        return $guest;
    }],
]);

/** One human with two logins: the same phone number. */
function request16_sameNumber(User $office, User $atHome): User
{
    // A login of a factory has no number yet.
    if ($atHome->refresh()->phone_hash === null) {
        $made = User::factory()->withPhone()->make();
        $atHome->forceFill(['phone_enc' => $made->phone_enc, 'phone_hash' => $made->phone_hash])->save();
    }
    DB::statement('UPDATE users SET phone_hash = p.phone_hash, phone_enc = p.phone_enc FROM users p WHERE p.id = ? AND users.id = ?', [$atHome->id, $office->id]);

    return $office->refresh();
}

it('changes nothing without a fresh PIN', function (): void {
    $staff = AccessFixtures::staff(['ML']);
    AccessFixtures::signIn($staff, stepUp: false);
    $request = RecordingRequest::factory()->create();
    foreach ([fn () => app(RecordingRequests::class)->decide($staff, $request->id, true, 'Own consult, no reason against it'), fn () => app(RecordingRequests::class)->deliver($staff, $request->id)] as $do) {
        expect($do)->toThrow(AuthProblem::class);
    }
    expect($request->refresh()->status)->toBe('requested');
});
