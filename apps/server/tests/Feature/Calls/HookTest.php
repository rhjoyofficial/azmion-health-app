<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Modules\Calls\Jobs\LookAtRoomJob;
use App\Modules\Calls\Support\LiveKit\CallToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\CallScene;

uses(RefreshDatabase::class);

/* plan-WP-16 decision 9: a notice of the call server is a doorbell. It is checked, it makes us look, and it is believed in nothing. */

/** @param  array<string, mixed>  $notice */
function call16_ring_bell(array $notice, ?string $signature = null, ?string $body = null): TestResponse
{
    $sent = (string) json_encode($notice);
    $part = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    $now = now()->getTimestamp();
    $signed = $part('{"alg":"HS256","typ":"JWT"}').'.'.$part((string) json_encode(['iss' => config('services.livekit.key'), 'nbf' => $now, 'exp' => $now + 300, 'sha256' => base64_encode(hash('sha256', $sent, true))]));
    $signature ??= $signed.'.'.$part(hash_hmac('sha256', $signed, (string) config('services.livekit.secret'), true));

    return test()->call('POST', '/webhooks/livekit', [], [], [], ['CONTENT_TYPE' => 'application/webhook+json', 'HTTP_AUTHORIZATION' => $signature], $body ?? $sent);
}

/** Every row of the calls, to say "nothing has changed". @return list<mixed> */
function call16_rows(): array
{
    return [DB::table('call_sessions')->orderBy('id')->get()->toArray(), DB::table('call_participants')->orderBy('id')->get()->toArray(), DB::table('consults')->orderBy('id')->get()->toArray()];
}

beforeEach(function (): void {
    $this->scene = CallScene::booked()->talking(30);
    $this->room = $this->scene->session()->livekit_room;
});

it('starts one look at the room it names, with who left and when', function (): void {
    Queue::fake();
    $place = $this->scene->place($this->scene->patient)->livekit_identity;
    $left = $this->scene->clock->now()->getTimestamp();
    call16_ring_bell(['event' => 'participant_left', 'room' => ['name' => $this->room], 'participant' => ['identity' => $place], 'createdAt' => (string) $left])->assertOk();
    call16_ring_bell(['event' => 'participant_joined', 'room' => ['name' => $this->room], 'participant' => ['identity' => $place], 'createdAt' => (string) $left])->assertOk();

    Queue::assertPushedOn(QueueName::Calls->value, LookAtRoomJob::class);
    expect(Queue::pushed(LookAtRoomJob::class)->all())->toEqual([new LookAtRoomJob($this->room, $place, $left * 1000), new LookAtRoomJob($this->room)]);
});

// plan-WP-16 decision 21: a notice about a recording names its room elsewhere.
it('looks as well when the recorder has begun or ended', function (string $event, int $looks): void {
    Queue::fake();
    call16_ring_bell(['event' => $event, 'egressInfo' => ['egressId' => 'EG_1', 'roomName' => $this->room], 'createdAt' => '1798126820'])->assertOk();

    expect(Queue::pushed(LookAtRoomJob::class)->all())->toEqual($looks === 0 ? [] : [new LookAtRoomJob($this->room)]);
})->with(['begun' => ['egress_started', 1], 'changed' => ['egress_updated', 1], 'ended' => ['egress_ended', 1], 'something else' => ['ingress_started', 0]]);

it('refuses a wrong signature, a changed body and the token of a patient', function (): void {
    Queue::fake();
    $notice = ['event' => 'participant_left', 'room' => ['name' => $this->room]];
    $mine = $this->scene->enter($this->scene->patient)->token;
    call16_ring_bell($notice, 'nonsense')->assertUnauthorized();
    call16_ring_bell($notice, '')->assertUnauthorized();
    call16_ring_bell($notice, body: '{"event":"room_finished"}')->assertUnauthorized();
    call16_ring_bell($notice, $mine)->assertUnauthorized();
    call16_ring_bell($notice, app(CallToken::class)->server(['roomList' => true]))->assertUnauthorized();

    Queue::assertNothingPushed();
});

it('believes nothing: "the patient has left" changes nothing while the patient is there', function (): void {
    $before = $this->scene->place($this->scene->patient)->only(['connected', 'left_at', 'drop_count']);
    $this->scene->clock->advance('3 seconds');
    call16_ring_bell(['event' => 'participant_left', 'room' => ['name' => $this->room], 'participant' => ['identity' => $this->scene->place($this->scene->patient)->livekit_identity], 'createdAt' => (string) now()->getTimestamp()])->assertOk();

    expect($this->scene->place($this->scene->patient)->only(['connected', 'left_at', 'drop_count']))->toBe($before);
});

it('takes the time of a leaving from the notice, and ends the same without one', function (): void {
    $place = $this->scene->place($this->scene->patient)->livekit_identity;
    $this->scene->clock->advance('4 seconds');
    $left = now();
    $this->scene->drop($this->scene->patient);
    $this->scene->clock->advance('6 seconds');
    call16_ring_bell(['event' => 'participant_left', 'room' => ['name' => $this->room], 'participant' => ['identity' => $place], 'createdAt' => (string) $left->getTimestamp()])->assertOk();
    $row = $this->scene->place($this->scene->patient);
    expect($row->connected)->toBeFalse()->and($row->left_at?->getTimestamp())->toBe($left->getTimestamp());

    // The same notice again, late, and one of a room that is not ours: nothing moves.
    $rows = call16_rows();
    call16_ring_bell(['event' => 'participant_left', 'room' => ['name' => $this->room], 'participant' => ['identity' => $place], 'createdAt' => (string) $left->getTimestamp()])->assertOk();
    call16_ring_bell(['event' => 'participant_left', 'room' => ['name' => 'c-'.str_repeat('0', 8).'-0000-7000-8000-000000000000-'.str_repeat('a', 16)]])->assertOk();
    call16_ring_bell(['event' => 'egress_ended', 'room' => ['name' => $this->room]])->assertOk();
    expect(call16_rows())->toEqual($rows);
});

it('sets no cookie and asks for no form token', function (): void {
    expect(call16_ring_bell(['event' => 'room_started', 'room' => ['name' => $this->room]])->assertOk()->headers->getCookies())->toBe([]);
});
