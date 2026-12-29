<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Calls\Actions\Room\AskToken;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\LiveKit\CallToken;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CallScene;
use Tests\Support\MessageFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/* plan-WP-16 decisions 4, 5, 6: who gets a place in a call, with which rights, and who gets none. */

/** @return array<string, mixed> what the token of this place says */
function call16_token_grant(string $token): array
{
    $claims = app(CallToken::class)->read($token);
    expect($claims)->not->toBeNull();

    return [...array_intersect_key($claims['video'], array_flip(['room', 'canPublish', 'canSubscribe', 'canPublishSources'])), 'sub' => $claims['sub'], 'seconds' => $claims['exp'] - $claims['nbf']];
}

function call16_refusal(Closure $work): string
{
    app()->forgetScopedInstances();
    try {
        $work();
    } catch (CallProblem $e) {
        return $e->problem;
    } catch (NotFoundHttpException) {
        return '404';
    }

    return 'let in';
}

function call16_ask(CallScene $scene, User $user, bool $takeOver = false): string
{
    return call16_refusal(fn () => app(AskToken::class)->handle($user, $scene->consultId, $takeOver));
}

beforeEach(fn () => $this->scene = CallScene::booked());

it('gives the patient a place that lets nobody hear or send yet, under a name that says nothing', function (): void {
    $place = $this->scene->enter($this->scene->patient);
    $session = $this->scene->session();
    $row = $this->scene->place($this->scene->patient);

    expect(call16_token_grant($place->token))->toBe(['room' => $session->livekit_room, 'canPublish' => false, 'canSubscribe' => false, 'canPublishSources' => ['camera', 'microphone'], 'sub' => $row->livekit_identity, 'seconds' => 600])
        ->and($session->livekit_room)->toMatch('/^c-[0-9a-f-]{36}-[0-9a-f]{16}$/')->not->toContain($this->scene->consultId)
        ->and($row->livekit_identity)->toBe($row->id)->not->toBe($this->scene->patient->id)
        ->and([$row->role, $session->opened_by_role, $session->started_at])->toBe(['patient', 'patient', null])
        ->and($this->scene->server->askedFor('createRoom'))->toBe([$session->livekit_room]);
});

it('lets both hear and send once the gate is open, and gives the same place again', function (): void {
    $this->scene->talking();
    $first = $this->scene->place($this->scene->patient)->id;
    $place = app(AskToken::class)->handle($this->scene->patient, $this->scene->consultId);

    expect(call16_token_grant($place->token))->toMatchArray(['canPublish' => true, 'canSubscribe' => true])
        ->and($place->place)->toBe($first)->and(CallParticipant::query()->count())->toBe(2)->and(CallSession::query()->count())->toBe(1);
});

it('takes no picture in a sound call', function (): void {
    DB::table('consults')->where('id', $this->scene->consultId)->update(['mode' => 'audio']);

    expect(call16_token_grant($this->scene->enter($this->scene->patient)->token)['canPublishSources'])->toBe(['microphone']);
});

it('opens the waiting room ten minutes before the start, not eleven', function (): void {
    $this->scene->clock->set('2027-01-15 06:49:59');
    expect(call16_ask($this->scene, $this->scene->patient))->toBe('too_early');
    $this->scene->clock->set('2027-01-15 06:50:00');
    expect(call16_ask($this->scene, $this->scene->patient))->toBe('let in');
});

it('lets nobody in who does not belong there', function (): void {
    $stranger = PeopleFixtures::patient()[0];
    $other = $this->scene->another();
    $ops = OfficeFixtures::office();
    $listens = BookingFixtures::caregiver($this->scene->person, ['bookings']);

    foreach ([$stranger, $other->patient, $other->doctorLogin, $ops, $listens] as $user) {
        expect(call16_ask($this->scene, $user))->toBe('404');
    }
    expect(CallParticipant::query()->count())->toBe(0);
});

it('shuts out a doctor whose licence has run out or who is locked', function (): void {
    DB::table('users')->where('id', $this->scene->doctorLogin->id)->update(['status' => 'locked']);
    expect(call16_ask($this->scene, $this->scene->doctorLogin->refresh()))->toBe('404');
    DB::table('users')->where('id', $this->scene->doctorLogin->id)->update(['status' => 'active']);
    DB::table('doctors')->where('id', $this->scene->doctor->id)->update(['credentials_valid_until' => '2027-01-14']);

    expect(call16_ask($this->scene, $this->scene->doctorLogin->refresh()))->toBe('404');
});

it('lets a caregiver in as long as the link stands, and never one the consult is hidden from', function (): void {
    $helper = BookingFixtures::caregiver($this->scene->person, ['consults', 'consult_on_behalf']);
    expect(call16_ask($this->scene, $helper))->toBe('let in');
    MyBookingFixtures::hide($this->scene->bookingRow(), $helper);
    expect(call16_ask($this->scene, $helper))->toBe('404');

    $second = BookingFixtures::caregiver($this->scene->person, ['consults']);
    expect(call16_ask($this->scene, $second))->toBe('let in');
    $link = CaregiverLink::query()->where('caregiver_user_id', $second->id)->sole();
    DB::table('access_grants')->where('caregiver_link_id', $link->id)->update(['revoked_at' => now()]);
    DB::table('caregiver_links')->where('id', $link->id)->update(['status' => 'revoked', 'revoked_at' => now()]);
    expect(call16_ask($this->scene, $second))->toBe('404');
});

it('asks for the consent before a place, and the doctor may wait inside', function (): void {
    $scene = CallScene::booked(agreed: false);

    expect(call16_ask($scene, $scene->patient))->toBe('consent_required')
        ->and(call16_ask($scene, $scene->doctorLogin))->toBe('let in');
    app(GiveBookingConsent::class)->handle($scene->patient, $scene->person->id, $scene->bookingId, 1, 'en');
    expect(call16_ask($scene, $scene->patient))->toBe('let in');
});

it('keeps a guest out of the call of a child until an adult of the family is there', function (): void {
    $scene = CallScene::booked(child: true);
    $guest = PeopleFixtures::patient('Uncle Kamal')[0];
    CallInvite::factory()->create(['consult_id' => $scene->consultId, 'invited_user_id' => $guest->id, 'accepted_at' => now(), 'terms_version' => 1, 'invited_by' => $scene->patient->id]);
    expect(call16_ask($scene, $guest))->toBe('adult_missing');
    $scene->enter($scene->patient);
    $scene->run(15);

    expect(call16_ask($scene, $guest))->toBe('let in')->and($scene->place($scene->patient)->role)->toBe('guardian')
        ->and($scene->place($guest)->role)->toBe('invitee');
});

it('lets no more people in than the setting says, and always whoever is in already', function (): void {
    MessageFixtures::setting('calls.max_people', 2);
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->enter($this->scene->patient);
    $this->scene->run(15);
    $third = BookingFixtures::caregiver($this->scene->person, ['consults']);

    expect(call16_ask($this->scene, $third))->toBe('room_full')->and(call16_ask($this->scene, $this->scene->patient))->toBe('let in');
});

it('says so on a second device, and hands the place over when asked', function (): void {
    $url = "/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call/token";
    OfficeFixtures::signIn($this->scene->patient, Surface::PatientWeb);
    $this->postJson($url)->assertOk()->assertJsonStructure(['url', 'token', 'place', 'session'])->assertHeader('Cache-Control', 'no-store, private');
    $this->scene->server->join($this->scene->session()->livekit_room, $this->scene->place($this->scene->patient)->livekit_identity);
    $this->scene->run(15);
    OfficeFixtures::signIn($this->scene->patient, Surface::PatientWeb);

    $this->postJson($url)->assertStatus(409)->assertJson(['code' => 'other_device']);
    $this->postJson($url, ['take_over' => true])->assertOk();
});

it('hears a "Leave" only from the device that has the place', function (): void {
    $side = "/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call";
    OfficeFixtures::signIn($this->scene->patient, Surface::PatientWeb);
    $this->postJson("{$side}/token")->assertOk();
    $this->scene->server->join($this->scene->session()->livekit_room, $this->scene->place($this->scene->patient)->livekit_identity);
    $this->scene->run(15);
    OfficeFixtures::signIn($this->scene->patient, Surface::PatientWeb);
    $this->postJson("{$side}/leave")->assertNoContent();
    expect($this->scene->place($this->scene->patient))->removed_at->toBeNull()->connected->toBeTrue();

    $this->postJson("{$side}/token", ['take_over' => true])->assertOk();
    $this->postJson("{$side}/leave")->assertNoContent();
    expect($this->scene->place($this->scene->patient))->removed_reason->toBe('left')->connected->toBeFalse();
});

it('gives no place in a consult that is over or called off', function (): void {
    MyBookingFixtures::cancel($this->scene->patient, $this->scene->bookingId, 0);

    expect(call16_ask($this->scene, $this->scene->patient))->toBe('call_over');
});

it('writes "could not, our service was away" when the call server gives no answer', function (): void {
    $this->scene->server->away();
    expect(call16_ask($this->scene, $this->scene->patient))->toBe('call_service_unavailable')
        ->and($this->scene->place($this->scene->patient)->tried_reason)->toBe('no_service');
    $this->scene->server->away(false);

    expect(call16_ask($this->scene, $this->scene->patient))->toBe('let in');
});
