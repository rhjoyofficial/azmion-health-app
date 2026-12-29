<?php

declare(strict_types=1);

use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Calls\Actions\Room\StartCall;
use App\Modules\Calls\Events\ConsultCallStarted;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Support\CallProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/* plan-WP-16 decision 7: nobody hears anybody before every condition holds, each of them alone keeps the gate shut. */

/** What the two browsers may do now. @return array{0: bool, 1: bool} [the patient hears, the patient may send] */
function call16_ears(CallScene $scene): array
{
    $there = $scene->server->look($scene->session()->livekit_room)?->find($scene->place($scene->patient)->livekit_identity);

    return [(bool) $there?->rights->mayHear, (bool) $there?->rights->maySend];
}

it('opens when both are in, the doctor has started and the consent holds', function (): void {
    Event::fake([ConsultCallStarted::class]);
    $scene = CallScene::booked();
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $scene->enter($scene->patient);
    $scene->run(60);
    expect(call16_ears($scene))->toBe([false, false])->and($scene->state())->toBe(['waiting', null, 'confirmed', null]);

    $scene->enter($scene->doctorLogin);
    $scene->run(15);
    expect(call16_ears($scene))->toBe([false, false])->and($scene->session()->gate_opened_at)->toBeNull();

    $scene->clock->advance('2 seconds');
    $scene->start();
    $session = $scene->session();
    expect(call16_ears($scene))->toBe([true, true])
        ->and($scene->state())->toBe(['in_progress', null, 'in_call', null])
        ->and($session->gate_reason)->toBe('practice')->and($session->gate_opened_at->equalTo($scene->clock->now()))->toBeTrue()
        ->and($scene->consultRow()->started_at?->equalTo($scene->clock->now()))->toBeTrue();
    Event::assertDispatchedTimes(ConsultCallStarted::class, 1);
    $scene->run(30);
    Event::assertDispatchedTimes(ConsultCallStarted::class, 1);
});

it('stays shut while the patient is not in the room', function (): void {
    $scene = CallScene::booked();
    $scene->enter($scene->doctorLogin);
    $scene->run(15);
    $scene->start();
    $scene->run(60);

    expect($scene->session()->gate_opened_at)->toBeNull()->and($scene->state()[0])->toBe('waiting');
});

it('stays shut for a guest alone with the doctor', function (): void {
    $scene = CallScene::booked();
    $guest = PeopleFixtures::patient('Uncle Kamal')[0];
    CallInvite::factory()->create(['consult_id' => $scene->consultId, 'invited_user_id' => $guest->id, 'accepted_at' => now(), 'terms_version' => 1, 'invited_by' => $scene->patient->id]);
    $scene->enter($scene->doctorLogin);
    $scene->enter($guest);
    $scene->run(15);
    $scene->start();
    $scene->run(60);

    expect($scene->session()->gate_opened_at)->toBeNull();
});

it('does not start without the consent, and starts with it', function (): void {
    $scene = CallScene::booked(agreed: false);
    $scene->enter($scene->doctorLogin);
    expect(fn () => $scene->start())->toThrow(CallProblem::class, 'consent_due');
    app(GiveBookingConsent::class)->handle($scene->patient, $scene->person->id, $scene->bookingId, 1, 'en');
    $scene->start();

    expect($scene->session()->started_at)->not->toBeNull();
});

it('does not open for a consent that was taken back after the start', function (): void {
    $scene = CallScene::booked();
    $scene->enter($scene->doctorLogin);
    $scene->run(15);
    $scene->start();
    DB::table('consent_records')->insert([...(array) DB::table('consent_records')->where('id', $scene->consultRow()->consent_record_id)
        ->first(['person_id', 'given_by_user_id', 'method', 'consent_document_id', 'context', 'target_type', 'target_id']), 'action' => 'withdrawn', 'recorded_at' => $scene->clock->now()]);
    app()->forgetScopedInstances();
    $scene->server->join($scene->session()->livekit_room, 'not-ours');
    $scene->run(30);

    expect($scene->session()->gate_opened_at)->toBeNull();
});

it('stays shut in the call of a child until the adult who manages the family is there', function (): void {
    $scene = CallScene::booked(child: true);
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $scene->enter($scene->doctorLogin);
    $scene->run(15);
    $scene->start();
    expect($scene->session()->gate_opened_at)->toBeNull();
    $scene->enter($scene->patient);
    $scene->run(15);

    expect($scene->session()->gate_opened_at)->not->toBeNull()->and($scene->place($scene->patient)->role)->toBe('guardian');
});

it('does not open while the door of the practice is shut', function (): void {
    $scene = CallScene::booked();
    $scene->enter($scene->doctorLogin);
    $scene->run(15);
    $scene->start();
    $scene->enter($scene->patient);
    MessageFixtures::setting('calls.enabled', false);
    $scene->run(30);
    expect($scene->session()->gate_opened_at)->toBeNull();
    MessageFixtures::setting('calls.enabled', true);
    $scene->run(15);

    expect($scene->session()->gate_opened_at)->not->toBeNull();
});

it('is started by the doctor of this consult only', function (): void {
    $scene = CallScene::booked();
    $scene->enter($scene->patient);

    expect(fn () => app(StartCall::class)->handle($scene->patient, $scene->consultId))->toThrow(CallProblem::class, 'only_doctor');
});

it('puts out whoever has no place of ours, whoever hides, and whoever has lost the right', function (): void {
    $scene = CallScene::booked()->talking(30);
    $room = $scene->session()->livekit_room;
    $scene->server->join($room, 'a-stranger');
    $scene->server->join($room, 'a-listener', hidden: true);
    $scene->run(15);
    expect(array_map(fn ($one) => $one->identity, $scene->server->look($room)->people))->toHaveCount(2)
        ->and($scene->server->askedFor('remove'))->toEqualCanonicalizing(['a-stranger', 'a-listener']);

    DB::table('users')->where('id', $scene->patient->id)->update(['status' => 'locked']);
    $scene->run(15);
    $place = $scene->place($scene->patient);
    expect([$place->connected, $place->removed_reason])->toBe([false, 'right_lost'])
        ->and($scene->server->look($room)->find($place->livekit_identity))->toBeNull();
});

it('gives back the rights a browser came in without', function (): void {
    $scene = CallScene::booked()->talking(30);
    $scene->server->join($scene->session()->livekit_room, $scene->place($scene->patient)->livekit_identity);
    expect(call16_ears($scene))->toBe([false, false]);
    $scene->run(15);

    expect(call16_ears($scene))->toBe([true, true]);
});
