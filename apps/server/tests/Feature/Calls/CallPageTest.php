<?php

declare(strict_types=1);

use App\Modules\Calls\Models\CallInvite;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CallPagesContract;
use Tests\Support\CallScene;
use Tests\Support\MessageFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/* The page of a call and the answers of its addresses, field by field as types/calls-pages.d.ts says them (plan-WP-16, step 1). */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->side = "/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call";
    $this->room = "/console/consults/{$this->scene->consultId}/call";
    $this->asPatient = fn () => OfficeFixtures::signIn($this->scene->patient, Surface::PatientWeb);
    $this->asDoctor = fn () => OfficeFixtures::signIn($this->scene->doctorLogin, Surface::Console);
    /** A write of the page. */
    $this->write = function (string $method, string $url, array $body = []) {
        app()->forgetScopedInstances();

        return $this->flushHeaders()->json($method, $url, $body, ['Idempotency-Key' => (string) Str::uuid7()]);
    };
});

it('gives the patient the page before the call: who will be there, and when', function (): void {
    ($this->asPatient)();
    $props = CallPagesContract::props($this->side);

    expect(CallPagesContract::mismatches('CallPage', $props))->toBe([])
        ->and($props['consult'])->toBe(['id' => $this->scene->consultId, 'mode' => 'video', 'startsAt' => '2027-01-15T07:00:00Z', 'opensAt' => '2027-01-15T06:50:00Z', 'isInstant' => false])
        ->and([$props['role'], $props['isPatientSide'], $props['enoughMinutes'], $props['channel']])->toBe(['patient', true, null, "consults.{$this->scene->consultId}"])
        ->and($props['doctor']['name'])->toBe('Farhana Haque')->and($props['doctor']['bmdcNumber'])->toStartWith('SAMPLE-')
        ->and($props['patient'])->toBe(['name' => 'Rahima Begum', 'age' => null, 'sex' => null])
        ->and($props['media'])->toBe(['lines' => 540, 'kbps' => 900, 'reconnectSeconds' => 20, 'maxPeople' => 6, 'startsWithPicture' => true])
        ->and([$props['urls']['token'], $props['urls']['start'], $props['urls']['ringAnswer'], $props['urls']['prescription']])->toBe(["{$this->side}/token", null, "{$this->side}/ring/answer", null])
        ->and($props['state'])->toMatchArray(['status' => 'waiting', 'isOver' => false, 'room' => null, 'waitsFor' => 'doctor', 'people' => [], 'me' => null, 'ring' => null, 'held' => null, 'doctor' => null]);
});

it('gives the doctor the page with the checklist, the age and the sex', function (): void {
    ($this->asDoctor)();
    DB::table('persons')->where('id', $this->scene->person->id)->update(['sex' => 'female']);
    $props = CallPagesContract::props($this->room);

    expect(CallPagesContract::mismatches('CallPage', $props))->toBe([])
        ->and($props['patient'])->toBe(['name' => 'Rahima Begum', 'age' => 36, 'sex' => 'female'])
        ->and([$props['enoughMinutes'], $props['urls']['ringAnswer'], $props['urls']['invitations'], $props['urls']['end'], $props['urls']['prescription']])
        ->toBe([5, null, null, "{$this->room}/end", "/console/consults/{$this->scene->consultId}/work"])
        ->and($props['state']['doctor']['checklist'])->toBe([['key' => 'said_name_degree', 'state' => 'open'], ['key' => 'confirmed_age_identity', 'state' => 'open']]);
});

it('tells the next doctor no more than first name and age before the patient has said yes to them', function (): void {
    DB::table('persons')->where('id', $this->scene->person->id)->update(['sex' => 'female']);
    $next = RosterFixtures::doctor(['DUT'], 'Nasrin Jahan');
    $this->scene->passTo($next);
    OfficeFixtures::signIn(RosterFixtures::login($next), Surface::Console);
    $props = CallPagesContract::props($this->room);

    expect($props['patient'])->toBe(['name' => 'Rahima', 'age' => 36, 'sex' => null])->and($props['state']['doctor']['consentDue'])->toBeTrue()
        ->and((string) json_encode($props))->not->toContain('Begum');
});

it('begins without the camera for whoever saves data, as long as the office wants it so (FR-WEB-06)', function (): void {
    ($this->asPatient)();
    $starts = function (): bool {
        app()->forgetScopedInstances();

        return CallPagesContract::props($this->side)['media']['startsWithPicture'];
    };
    expect($starts())->toBeTrue();

    MessageFixtures::setting('low_data.default_on', true);
    expect($starts())->toBeFalse();

    MessageFixtures::setting('low_data.video_off_by_default', false);
    expect($starts())->toBeTrue();
});

it('gives a guest a page without an id of the person or of the booking', function (): void {
    $guest = PeopleFixtures::patient('Uncle Kamal')[0];
    CallInvite::factory()->create(['consult_id' => $this->scene->consultId, 'invited_user_id' => $guest->id, 'accepted_at' => now(), 'terms_version' => 1, 'invited_by' => $this->scene->patient->id]);
    OfficeFixtures::signIn($guest, Surface::PatientWeb);
    $props = CallPagesContract::props("/app/calls/{$this->scene->consultId}/call");

    expect(CallPagesContract::mismatches('CallPage', $props))->toBe([])->and([$props['role'], $props['isPatientSide'], $props['urls']['back']])->toBe(['invitee', false, '/app'])
        ->and((string) json_encode($props))->not->toContain($this->scene->person->id)->not->toContain($this->scene->bookingId);
});

it('leads the two through a call: a place, start, together, end', function (): void {
    $server = $this->scene->server;
    $this->scene->clock->set('2027-01-15 07:00:00');
    ($this->asPatient)();
    $place = ($this->write)('POST', "{$this->side}/token")->assertOk()->json();
    expect(CallPagesContract::mismatches('CallPlace', $place))->toBe([])->and($place['url'])->toBe(config('services.livekit.public_url'));
    $room = $this->scene->session()->livekit_room;
    $server->join($room, $place['place']);
    $this->scene->clock->advance('1 second');
    ($this->write)('POST', "{$this->side}/published")->assertNoContent();
    $state = ($this->write)('GET', "{$this->side}/state")->assertOk()->json();
    expect(CallPagesContract::mismatches('CallState', $state))->toBe([])->and($state['me'])->toBe(['place' => $place['place'], 'isIn' => true, 'takenOut' => null])
        ->and($state['people'])->toBe([['place' => $place['place'], 'role' => 'patient', 'name' => 'Rahima Begum', 'isMe' => true]])->and($state['waitsFor'])->toBe('doctor');

    ($this->asDoctor)();
    $doctor = ($this->write)('POST', "{$this->room}/token")->assertOk()->json();
    $server->join($room, $doctor['place']);
    $this->scene->clock->advance('1 second');
    ($this->write)('POST', "{$this->room}/published")->assertNoContent();
    expect(($this->write)('GET', "{$this->room}/state")->json('waitsFor'))->toBe('start');
    $this->scene->clock->advance('1 second');
    $answer = ($this->write)('POST', "{$this->room}/start")->assertOk()->json();
    expect(CallPagesContract::mismatches('CallDoctorAnswer', $answer))->toBe([])
        ->and([$answer['state']['status'], $answer['state']['waitsFor'], $answer['state']['room']['hearsSince'], $answer['state']['doctor']['endAsks']])->toBe(['in_progress', null, '2027-01-15T07:00:03Z', true])
        ->and($answer['state']['people'])->toHaveCount(2)->and(array_column($answer['state']['people'], 'name'))->toEqualCanonicalizing(['Rahima Begum', 'Farhana Haque']);

    $ended = ($this->write)('POST', "{$this->room}/end")->assertOk()->json('state');
    expect([$ended['status'], $ended['room'], $ended['doctor']['question'], $ended['doctor']['canCallAgain'], $ended['held']['lost']])->toBe(['interrupted', null, 'open', true, null]);
    ($this->write)('POST', "{$this->room}/enough", ['is_enough' => false])->assertStatus(422)->assertJson(['code' => 'note_missing']);
    $done = ($this->write)('POST', "{$this->room}/enough", ['is_enough' => true])->assertOk()->json();
    expect(CallPagesContract::mismatches('CallDoctorAnswer', $done))->toBe([])->and([$done['isInTime'], $done['state']['isOver'], $done['state']['doctor']['outcome']])->toBe([true, true, 'enough']);
});

it('says on both pages whether the call is recorded, and on none how to go on without it', function (): void {
    $this->scene->talking(5);
    ($this->asPatient)();
    $side = ($this->write)('GET', "{$this->side}/state")->assertOk()->json();
    ($this->asDoctor)();
    $doctor = ($this->write)('GET', "{$this->room}/state")->assertOk()->json();
    expect(CallPagesContract::mismatches('CallState', $side))->toBe([])->and(CallPagesContract::mismatches('CallState', $doctor))->toBe([])
        ->and([$side['recording'], $side['consentTalk'], $side['doctor']])->toBe(['practice', null, null])
        ->and([$doctor['recording'], $doctor['doctor']['mayBeginWithout'], $doctor['doctor']['byVoice']])->toBe(['practice', false, false]);
});

it('ticks the points of the checklist, and only those of the list', function (): void {
    ($this->asDoctor)();
    ($this->write)('PUT', "{$this->room}/checklist", ['key' => 'said_name_degree', 'state' => 'done'])->assertOk()->assertJsonPath('state.doctor.checklist.0.state', 'done');
    ($this->write)('PUT', "{$this->room}/checklist", ['key' => 'said_name_degree', 'state' => 'open'])->assertOk()->assertJsonPath('state.doctor.checklist.0.state', 'open');
    ($this->write)('PUT', "{$this->room}/checklist", ['key' => 'something', 'state' => 'done'])->assertStatus(422);
    ($this->write)('PUT', "{$this->room}/checklist", ['key' => 'said_name_degree', 'state' => 'maybe'])->assertStatus(422);
});

it('says in words why somebody cannot come in, and takes the word of the browser from a list', function (): void {
    ($this->asPatient)();
    $this->scene->clock->set('2027-01-15 06:40:00');
    ($this->write)('POST', "{$this->side}/token")->assertStatus(409)->assertJson(['code' => 'too_early', 'opens_at' => '2027-01-15T06:50:00Z']);
    $this->scene->clock->set('2027-01-15 06:55:00');
    ($this->write)('POST', "{$this->side}/tried", ['reason' => 'no_microphone'])->assertNoContent();
    ($this->write)('POST', "{$this->side}/tried", ['reason' => 'no_service'])->assertStatus(422);
    expect($this->scene->place($this->scene->patient)->tried_reason)->toBe('no_microphone');
    $this->scene->server->away();
    ($this->write)('POST', "{$this->side}/token")->assertStatus(503)->assertJson(['code' => 'call_service_unavailable']);
    $this->scene->server->away(false);
    MyBookingFixtures::cancel($this->scene->patient, $this->scene->bookingId, 0);
    ($this->asPatient)();
    ($this->write)('POST', "{$this->side}/token")->assertStatus(409)->assertJson(['code' => 'call_over']);
});

it('takes somebody out at once who leaves, and lets them in again', function (): void {
    $this->scene->talking(30);
    ($this->asPatient)();
    // Only the device that has the place can leave it, so the place is taken from this one.
    ($this->write)('POST', "{$this->side}/token", ['take_over' => true])->assertOk();
    ($this->write)('POST', "{$this->side}/leave")->assertNoContent();
    $state = ($this->write)('GET', "{$this->side}/state")->json();
    expect($state['me']['takenOut'])->toBe('left')->and($state['people'])->toHaveCount(1)
        ->and($this->scene->server->askedFor('remove'))->toBe([$this->scene->place($this->scene->patient)->livekit_identity]);

    ($this->write)('POST', "{$this->side}/token", ['take_over' => true])->assertOk();
    expect($this->scene->place($this->scene->patient)->removed_at)->toBeNull();
});

it('lets the camera and the microphone work on the page of a call alone, and speaks to nobody but us and the call server', function (): void {
    config(['services.livekit.public_url' => 'wss://calls.dorodi.test', 'services.live.public_url' => 'wss://live.dorodi.test:443']);
    ($this->asPatient)();
    $page = $this->get($this->side)->assertOk();
    expect($page->headers->get('Permissions-Policy'))->toBe('camera=(self), microphone=(self)')
        // Also while the whole policy only tells: a call spoke to nobody else before there was one.
        ->and($page->headers->get('Content-Security-Policy'))->toBe("object-src 'none'; base-uri 'self'; frame-ancestors 'none'; connect-src 'self' wss://live.dorodi.test:443 wss://calls.dorodi.test https://calls.dorodi.test")
        ->and($page->headers->get('Content-Security-Policy-Report-Only'))->toContain("connect-src 'self' wss://live.dorodi.test:443 wss://calls.dorodi.test https://calls.dorodi.test;")->toContain("script-src 'self' ");
    config(['core.page_policy' => 'strict']);
    expect($this->get($this->side)->headers->get('Content-Security-Policy'))->toContain("connect-src 'self' wss://live.dorodi.test:443 wss://calls.dorodi.test https://calls.dorodi.test;")->toContain("script-src 'self' ");
    config(['core.page_policy' => 'report']);

    $other = $this->get('/app')->headers;
    expect($other->get('Permissions-Policy'))->toBe('camera=(), microphone=(self)')->and((string) $other->get('Content-Security-Policy'))->not->toContain('connect-src');
});

it('makes a move inside the app to a call a load of its own, or the camera would stay switched off', function (): void {
    ($this->asDoctor)();
    $this->withHeaders(['X-Inertia' => 'true'])->get($this->room)->assertStatus(409)->assertHeader('X-Inertia-Location', url($this->room));
});
