<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Models\User;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CallScene;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;

uses(RefreshDatabase::class);

/* The home of the console (plan-WP-19 decision 1, FR-DPT-01): the own day and nobody else's, and nothing written down by a page that asks every ten seconds. */

beforeEach(function (): void {
    $this->withoutVite();
});

/** @return array<string, mixed>|null */
function w19DayOf(): ?array
{
    return test()->get('/console')->assertOk()->viewData('page')['props']['day'];
}

it('shows the patients of today in their order, with the way to the consult', function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    [$user, $person] = BookingFixtures::signedUp();
    $doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $other = RosterFixtures::doctor(['DUT'], 'Kamal Uddin');
    $late = OfficeFixtures::confirmed($user, $person->id, $doctor->id, '2027-01-15 17:00');
    $soon = OfficeFixtures::confirmed($user, $person->id, $doctor->id, '2027-01-15 15:00');
    OfficeFixtures::confirmed($user, $person->id, $doctor->id, '2027-01-16 15:00');
    OfficeFixtures::confirmed($user, $person->id, $other->id, '2027-01-15 16:00');
    OfficeFixtures::signIn(RosterFixtures::login($doctor), Surface::Console);
    $day = w19DayOf();

    expect($day)->toMatchArray(['day' => '2027-01-15', 'doctorId' => $doctor->id, 'isApproved' => true, 'duty' => null, 'unsigned' => ['rows' => [], 'hasMore' => false]])
        ->and(array_column($day['today']['rows'], 'url'))->toBe(["/console/bookings/{$soon->id}", "/console/bookings/{$late->id}"])
        ->and($day['today']['hasMore'])->toBeFalse();
});

it('leads to the workspace of a consult, and writes nothing into the access log', function (): void {
    $scene = CallScene::booked();
    OfficeFixtures::signIn($scene->doctorLogin, Surface::Console);
    $before = DB::table('access_logs')->count();
    $row = w19DayOf()['today']['rows'][0];

    expect($row)->toMatchArray(['patientName' => 'Rahima Begum', 'consultStatus' => 'waiting', 'workUrl' => "/console/consults/{$scene->consultId}/work"])
        ->and(DB::table('access_logs')->count())->toBe($before);
});

it('keeps an ended consult on the page until its doctor finishes it', function (): void {
    RxFixtures::bootWithRoles();
    [$consult] = RxFixtures::treating();
    $open = w19DayOf()['unsigned']['rows'];
    RxFixtures::post("/console/consults/{$consult->id}/close", ['kind' => 'no_prescription', 'reason' => 'The talk was enough for her'])->assertOk();

    expect(array_column($open, 'workUrl'))->toBe(["/console/consults/{$consult->id}/work"])
        ->and(w19DayOf()['unsigned']['rows'])->toBe([]);
});

it('shows nobody to a doctor who is suspended', function (): void {
    $scene = CallScene::booked();
    OfficeFixtures::signIn($scene->doctorLogin, Surface::Console);
    DB::table('doctors')->where('user_id', $scene->doctorLogin->id)->update(['status' => 'suspended', 'is_bookable' => false]);

    expect(w19DayOf())->toMatchArray(['isApproved' => false, 'today' => ['rows' => [], 'hasMore' => false], 'duty' => null]);
});

it('asks for the right to the queue', function (): void {
    $scene = CallScene::booked();
    OfficeFixtures::signIn($scene->doctorLogin, Surface::Console);
    app()->instance(PermissionLookup::class, new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return array_values(array_diff(PermissionKeys::all(), [BookingPermissions::QUEUE_READ_OWN]));
        }
    });

    expect(w19DayOf())->toBeNull();
});

// Finding 69: the supervisor of the shift saw the line and met a 403 behind it. Now the line speaks of what that login can do there.
it('speaks of the chats each login can do something about', function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    [, $person] = BookingFixtures::signedUp();
    $doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
    $shift = QueueFixtures::shift($doctor);
    $chat = DoctorChat::factory()->create(['person_id' => $person->id]);
    $leader = Doctor::query()->findOrFail(DB::table('duty_shift_members')->where('duty_shift_id', $shift->id)->where('role', 'supervisor')->value('doctor_id'));
    // One who only leads the shift: whoever is a doctor too may answer chats.
    UserRole::query()->where('user_id', $leader->user_id)->where('role_id', Role::query()->where('code', 'DOC')->value('id'))->delete();
    $chats = function (Doctor $who): array {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn(RosterFixtures::login($who), Surface::Console);

        return [w19DayOf()['chats'], test()->get('/console/chats')->getStatusCode()];
    };

    expect($chats($doctor))->toBe([1, 200])->and($chats($leader))->toBe([0, 200]);
    // A doctor of the shift has it: the one who leads can give it to another.
    $chat->update(['status' => 'assigned', 'assigned_doctor_id' => $doctor->id, 'assigned_at' => now(), 'claimed_shift_id' => $shift->id]);
    expect($chats($leader))->toBe([1, 200]);
});
