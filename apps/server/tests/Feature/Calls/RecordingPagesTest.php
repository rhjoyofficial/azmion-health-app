<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingModeRule;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\FlowsFixtures;
use Tests\Support\IncidentFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RecordingPagesContract;

uses(RefreshDatabase::class);

/*
 * plan-WP-16, routes of 16b: the props of every page are the ones the page is written for, and nobody opens a recording, a request, a
 * review or a rule that is not theirs. A new address with a recording in it turns the first test red until it stands in the table.
 */

/** Address => the roles of the office that come in; `side` and `doctor` are the two of the consult. */
const RECPAGE16_DOORS = [
    'GET app/people/{person}/recordings' => 'side',
    'GET app/people/{person}/consults/{consult}/recording' => 'side',
    'POST app/people/{person}/consults/{consult}/recording' => 'side',
    'POST app/people/{person}/consults/{consult}/recording/close' => 'side',
    'POST app/people/{person}/consults/{consult}/recording/request' => 'side',
    'GET app/media/recordings/{file}' => 'signed',
    'GET console/consults/{consult}/recording' => 'doctor',
    'POST console/consults/{consult}/recording' => 'doctor',
    'POST console/consults/{consult}/recording/close' => 'doctor',
    'GET console/media/recordings/{file}' => 'signed',
    'GET console/quality' => 'doctor',
    'POST admin/recordings/{recording}/open' => ['OPS', 'ML', 'ADM'],
    'POST admin/recordings/{recording}/close' => ['OPS', 'ML', 'ADM'],
    // A supervisor is a doctor, and their case lies on the console.
    'POST console/recordings/{recording}/open' => ['SUP'],
    'POST console/recordings/{recording}/close' => ['SUP'],
    'GET admin/media/recordings/{file}' => 'signed',
    'GET admin/recording-requests' => ['OPS', 'ML', 'ADM'],
    'POST admin/recording-requests/{recordingRequest}/decide' => ['ML', 'ADM'],
    'POST admin/recording-requests/{recordingRequest}/deliver' => ['OPS'],
    // Who looked at recordings, in numbers: the right to read the audit log (WP-24b).
    'GET admin/recording-views' => ['ML', 'ADM'],
    'GET admin/quality-reviews' => ['ML'],
    'GET admin/quality-reviews/{review}' => ['ML'],
    'POST admin/quality-reviews/{review}' => ['ML'],
    'GET admin/recording-rules' => ['ML', 'ADM'],
    'POST admin/recording-rules' => ['ML', 'ADM'],
    'DELETE admin/recording-rules/{rule}' => ['ML', 'ADM'],
];

/** @param  array<string, string>  $body */
function recpage16_try(User $user, Surface $surface, string $door, string $url, array $body = []): TestResponse
{
    app()->forgetScopedInstances();
    OfficeFixtures::signIn($user, $surface);
    // The PIN is fresh: what an old one does has a test of its own.
    DB::table('device_sessions')->where('user_id', $user->id)->update(['step_up_at' => app(Clock::class)->now()]);

    return test()->flushHeaders()->json(explode(' ', $door)[0], $url, $body, ['Idempotency-Key' => (string) Str::uuid7()]);
}

/** A consult that has a recording to watch. */
function recpage16_scene(): CallScene
{
    $scene = CallScene::booked();
    $scene->talking(60);
    Recording::factory()->create(['consult_id' => $scene->consultId, 'status' => 'ready', 'patient_replay_until' => $scene->clock->now()->addDays(7)]);

    return $scene;
}

it('has every address of a recording in its table', function (): void {
    $real = collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => str_contains($route->uri(), 'recording') || str_contains($route->uri(), 'quality'))
        ->reject(fn ($route): bool => str_contains($route->uri(), '/call/'))->map(fn ($route): string => $route->methods()[0].' '.$route->uri())->values()->all();

    expect($real)->toEqualCanonicalizing(array_keys(RECPAGE16_DOORS));
});

it('gives each page the props it is written for', function (): void {
    $scene = recpage16_scene();
    $recording = Recording::query()->sole();
    $open = function (User $user, Surface $surface, string $url): array {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($user, $surface);
        [$component, $wrong, $props] = RecordingPagesContract::page($url);
        expect([$component, $wrong])->toBe([$component, []]);

        return [$component, $props];
    };
    $lead = AccessFixtures::staff(['ML']);
    QualityReview::factory()->create(['consult_id' => $scene->consultId, 'reviewer_id' => $lead->id]);
    RecordingRequest::factory()->create(['recording_id' => $recording->id, 'requested_by' => $scene->patient->id]);
    RecordingModeRule::factory()->create(['speciality_id' => $scene->bookingRow()->speciality_id, 'booking_kind' => null, 'mode' => 'audio_only']);
    $page = "/app/people/{$scene->person->id}/consults/{$scene->consultId}/recording";
    $sup = FlowsFixtures::login(['DOC', 'SUP']);
    $shift = CalendarFixtures::shift([CalendarFixtures::doctor()], '2027-01-14 10:00', '2027-01-14 14:00');
    DB::table('doctors')->where('id', DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('role', 'supervisor')->value('doctor_id'))->update(['user_id' => $sup->id]);
    DB::table('consults')->where('id', $scene->consultId)->update(['duty_shift_id' => $shift]);
    $incident = IncidentFixtures::acted($lead, ['consult_id' => $scene->consultId]);

    $seen = [
        $open($scene->patient, Surface::PatientWeb, "/app/people/{$scene->person->id}/recordings"),
        $open($scene->patient, Surface::PatientWeb, $page),
        $open($scene->doctorLogin, Surface::Console, "/console/consults/{$scene->consultId}/recording"),
        $open($scene->doctorLogin, Surface::Console, '/console/quality'),
        $open(AccessFixtures::staff(['ADM']), Surface::Admin, '/admin/recording-rules'),
        $open($lead, Surface::Admin, '/admin/recording-requests'),
        $open($lead, Surface::Admin, '/admin/quality-reviews'),
        $open($lead, Surface::Admin, '/admin/quality-reviews/'.QualityReview::query()->sole()->id),
        $open($lead, Surface::Admin, '/admin/emergency-access'),
        $open($lead, Surface::Admin, '/admin/incidents/new'),
        $open($lead, Surface::Admin, '/admin/incidents'),
        $open($lead, Surface::Admin, "/admin/incidents/{$incident->id}"),
        $open($sup, Surface::Console, '/console/incidents'),
        $open($sup, Surface::Console, "/console/incidents/{$incident->id}"),
        $open($scene->doctorLogin, Surface::Console, '/console/incidents/new'),
    ];
    expect(array_column($seen, 0))->toEqualCanonicalizing(array_keys(RecordingPagesContract::PAGES))
        ->and($seen[0][1]['recordings']['data'])->toHaveCount(1)->and($seen[1][1]['urls'])->toBe(['play' => PublicUrl::to($page), 'close' => PublicUrl::to("{$page}/close"), 'request' => null])
        ->and($seen[2][1]['watchUntil'])->toBeNull()->and($seen[4][1]['rules']['data'])->toHaveCount(1)->and($seen[5][1]['requests']['data'])->toHaveCount(1);
});

it('leads the patient from the player to the question once the time is over', function (): void {
    $scene = recpage16_scene();
    $page = "/app/people/{$scene->person->id}/consults/{$scene->consultId}/recording";
    $scene->clock->advance('8 days');
    app()->forgetScopedInstances();
    OfficeFixtures::signIn($scene->patient, Surface::PatientWeb);
    [, $wrong, $props] = RecordingPagesContract::page($page);

    expect($wrong)->toBe([])->and($props['urls']['play'])->toBeNull()->and($props['urls']['request'])->toBe(PublicUrl::to("{$page}/request"));
    recpage16_try($scene->patient, Surface::PatientWeb, 'POST x', $page)->assertNotFound();
});

it('answers strangers, a reader without the right and another doctor with the 404 of a consult that does not exist', function (): void {
    $scene = recpage16_scene();
    $other = $scene->another();
    [$stranger, $strangerPerson] = PeopleFixtures::patient('Kamal Hossain');
    $reader = BookingFixtures::caregiver($scene->person, ['consults', 'bookings']);
    foreach (array_keys(array_filter(RECPAGE16_DOORS, fn ($who): bool => $who === 'side')) as $door) {
        foreach ([[$stranger, $scene->person->id], [$stranger, $strangerPerson->id], [$reader, $scene->person->id]] as [$user, $person]) {
            // Their own list is theirs, and it is empty.
            $expected = $person === $strangerPerson->id && str_ends_with($door, '/recordings') ? 200 : 404;
            $url = '/'.str_replace(['{person}', '{consult}'], [$person, $scene->consultId], explode(' ', $door)[1]);
            expect([$door, recpage16_try($user, Surface::PatientWeb, $door, $url, ['reason' => 'I want to hear it again'])->getStatusCode()])->toBe([$door, $expected]);
        }
    }
    foreach (array_keys(array_filter(RECPAGE16_DOORS, fn ($who): bool => $who === 'doctor')) as $door) {
        if (str_contains($door, '{consult}')) {
            $url = '/'.str_replace('{consult}', $scene->consultId, explode(' ', $door)[1]);
            expect([$door, recpage16_try($other->doctorLogin, Surface::Console, $door, $url)->getStatusCode()])->toBe([$door, 404]);
        }
    }
    expect(DB::table('recording_access_logs')->count())->toBe(0)->and(DB::table('recording_requests')->count())->toBe(0);
});

it('lets in exactly the roles of the office that the matrix names', function (): void {
    $scene = recpage16_scene();
    $ids = [
        '{recording}' => Recording::query()->sole()->id,
        '{recordingRequest}' => (string) Str::uuid7(),
        '{review}' => (string) Str::uuid7(),
        '{rule}' => (string) Str::uuid7(),
    ];
    $doors = array_filter(RECPAGE16_DOORS, is_array(...));
    foreach (['SUP', 'OPS', 'FIN', 'CE', 'ML', 'ADM'] as $role) {
        $isDoctor = $role === 'SUP';
        $staff = AccessFixtures::staff([$role], $isDoctor ? null : 'Sample Staff', $isDoctor ? 'doctor' : 'staff');
        foreach ($doors as $door => $roles) {
            $status = recpage16_try($staff, $isDoctor ? Surface::Console : Surface::Admin, $door, '/'.strtr(explode(' ', $door)[1], $ids))->getStatusCode();
            expect([$role, $door, $status === 403, $status >= 500])->toBe([$role, $door, ! in_array($role, $roles, true), false]);
        }
    }
    expect($scene->consultRow()->recording_mode)->not->toBeNull()->and(DB::table('recording_access_logs')->count())->toBe(0);
});

it('writes down who of the office read the words of a patient, and shows nobody a request of their own side', function (): void {
    $scene = recpage16_scene();
    $lead = AccessFixtures::staff(['ML']);
    $request = RecordingRequest::factory()->create(['recording_id' => Recording::query()->sole()->id, 'requested_by' => $scene->patient->id]);
    $row = function () use ($lead): array {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($lead, Surface::Admin);

        return RecordingPagesContract::page('/admin/recording-requests')[2]['requests']['data'][0];
    };
    $reads = fn (): int => DB::table('access_logs')->where('user_id', $lead->id)->where('person_id', $scene->person->id)->where('subject_id', $request->id)->count();
    expect($row())->toMatchArray(['isOwn' => false, 'decideUrl' => PublicUrl::to("/admin/recording-requests/{$request->id}/decide")])->and($reads())->toBe(1);

    // Whoever answered yes does not see the button of the second person.
    $request->update(['status' => 'approved', 'approved_by' => $lead->id]);
    DB::table('user_roles')->insert(['id' => (string) Str::uuid7(), 'user_id' => $lead->id, 'role_id' => DB::table('roles')->where('code', 'OPS')->value('id'), 'granted_by' => $lead->id]);
    expect($row()['deliverUrl'])->toBeNull();
    $request->update(['approved_by' => AccessFixtures::staff(['ADM'])->id]);
    expect($row()['deliverUrl'])->not->toBeNull()->and($reads())->toBe(3);

    // The lead is the caregiver of this patient at home, with another login of the same number.
    $atHome = BookingFixtures::caregiver($scene->person, ['consults']);
    DB::statement('UPDATE users SET phone_hash = p.phone_hash, phone_enc = p.phone_enc FROM users p WHERE p.id = ? AND users.id = ?', [$atHome->id, $lead->id]);
    expect($row())->toMatchArray(['isOwn' => true, 'patient' => '', 'consultAt' => null, 'reason' => '', 'answer' => null, 'decideUrl' => null, 'deliverUrl' => null])->and($reads())->toBe(3);
});

it('asks for the PIN again before a decision and before a delivery', function (string $what): void {
    CallScene::world();
    $staff = AccessFixtures::staff([$what === 'decide' ? 'ML' : 'OPS']);
    $request = RecordingRequest::factory()->create();
    OfficeFixtures::signIn($staff, Surface::Admin);
    DB::table('device_sessions')->where('user_id', $staff->id)->update(['step_up_at' => null]);
    $this->postJson("/admin/recording-requests/{$request->id}/{$what}", ['yes' => true, 'reason' => 'Own consult, no reason against it'])->assertForbidden()->assertJsonPath('code', 'step_up_required');
})->with(['decide', 'deliver']);

it('leads from an open review to the form of that booking, for whoever may read it', function (): void {
    CallScene::world();
    $lead = AccessFixtures::staff(['ML']);
    $review = QualityReview::factory()->create(['reviewer_id' => $lead->id]);
    $booking = DB::table('consults')->where('id', $review->consult_id)->value('booking_id');
    $form = fn () => recpage16_try($lead, Surface::Admin, 'GET x', "/admin/quality-reviews/{$review->id}")->assertOk()->viewData('page')['props']['form'];

    expect($form())->toBe(['url' => PublicUrl::to("/admin/bookings/{$booking}/form"), 'reasonMin' => 20, 'reasonMax' => 500]);
    // A review that is done, or of somebody beside the patient, leads nowhere.
    $booker = User::query()->findOrFail(DB::table('bookings')->where('id', $booking)->value('booked_by_user_id'));
    $number = ['phone_enc' => '+8801712000997', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801712000997')];
    $lead->forceFill($number)->save();
    expect($form())->not->toBeNull();
    $booker->forceFill($number)->save();
    expect($form())->toBeNull();
    $booker->forceFill(['phone_enc' => null, 'phone_hash' => null])->save();
    expect($form())->not->toBeNull();
    $review->update(['status' => 'done', 'done_at' => now(), 'scores' => ['history taken' => 'yes', 'advice clear' => 'partly'], 'total_score' => 75]);
    expect($form())->toBeNull();
});

it('keeps the review of one medical lead from another', function (): void {
    CallScene::world();
    $review = QualityReview::factory()->create(['reviewer_id' => AccessFixtures::staff(['ML'])->id]);
    recpage16_try(AccessFixtures::staff(['ML'], 'Dr. Other'), Surface::Admin, 'GET x', "/admin/quality-reviews/{$review->id}")->assertNotFound();
});
