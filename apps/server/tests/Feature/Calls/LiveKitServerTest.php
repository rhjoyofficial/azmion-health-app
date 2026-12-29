<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Calls\Support\LiveKit\CallRights;
use App\Modules\Calls\Support\LiveKit\CallServer;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use App\Modules\Calls\Support\LiveKit\CallToken;
use App\Modules\Calls\Support\LiveKit\LiveKitServer;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\BookingFixtures;

/*
 * plan-WP-16, "Files" (CallServer) and decisions 5, 10, 18: our questions to LiveKit and what we make of its answers. The answers
 * here have the shape that version 1.14.1 gave in wp08-scratch/p16; the group `livekit` (RemovedTest) asks a real one.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->seed(SettingDefinitionSeeder::class);
    BookingFixtures::shop();
    $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00', 'UTC'));
    $this->server = new LiveKitServer(new CallToken(app(Clock::class), 'devkey', 'a-secret-of-thirty-two-letters-xx'), app(SettingsService::class), app(Clock::class), 'http://calls.test:7880', 'http://calls.test:6789/metrics');
});

/** @return array<string, mixed> the grant of the token that went with it */
function call16_grant(Request $request): array
{
    return json_decode((string) base64_decode(strtr(explode('.', $request->header('Authorization')[0])[1], '-_', '+/'), true), true)['video'];
}

it('is what the container gives for the call server', function (): void {
    expect(app(CallServer::class))->toBeInstanceOf(LiveKitServer::class);
});

it('makes a room that stays as long as our setting says, before and after somebody was in it', function (): void {
    Http::fake(['calls.test:7880/twirp/livekit.RoomService/CreateRoom' => Http::response(['sid' => 'RM_1', 'name' => 'room-1'])]);

    $this->server->createRoom('room-1');

    Http::assertSent(fn (Request $request): bool => $request->data() === ['name' => 'room-1', 'empty_timeout' => 300, 'departure_timeout' => 300, 'max_participants' => 6]
        && call16_grant($request) === ['roomCreate' => true]);
});

it('tells a room without people from no room', function (): void {
    Http::fake([
        '*/ListRooms' => Http::sequence()->push([])->push(['rooms' => [['sid' => 'RM_1', 'name' => 'room-1']]]),
        '*/ListParticipants' => Http::response([]),
    ]);

    expect($this->server->look('room-1'))->toBeNull()->and($this->server->look('room-1')?->people)->toBe([]);
});

it('reads who is there, what they send and what they may', function (): void {
    Http::fake([
        '*/ListRooms' => Http::response(['rooms' => [['name' => 'room-1']]]),
        '*/ListParticipants' => Http::response(['participants' => [
            ['identity' => 'doc', 'state' => 'ACTIVE', 'joined_at' => '1799575200', 'joined_at_ms' => '1799575200250', 'permission' => ['can_publish' => true, 'can_subscribe' => true, 'can_publish_sources' => ['CAMERA', 'MICROPHONE']],
                'tracks' => [['sid' => 'TR_1', 'source' => 'MICROPHONE'], ['sid' => 'TR_2', 'type' => 'VIDEO', 'source' => 'CAMERA', 'muted' => true]]],
            ['identity' => 'pat', 'state' => 'ACTIVE', 'joined_at' => '1799575201', 'permission' => ['can_publish_sources' => ['MICROPHONE'], 'hidden' => true]],
            ['identity' => 'gone', 'state' => 'DISCONNECTED'],
            ['identity' => 'knocking'],
        ]]),
    ]);

    $view = $this->server->look('room-1');

    expect(array_column($view->people, 'identity'))->toBe(['doc', 'pat'])
        ->and($view->find('doc')->joinedAt->format('U.v'))->toBe('1799575200.250')
        ->and($view->find('doc')->has(new CallRights(true, true, true)))->toBeTrue()
        ->and($view->find('doc')->sendsSound)->toBeTrue()->and($view->find('doc')->sendsPicture)->toBeFalse()
        ->and($view->find('pat')->has(new CallRights(false, false, false)))->toBeTrue()
        ->and($view->find('pat')->hidden)->toBeTrue()->and($view->find('gone'))->toBeNull();
});

it('gives rights by name, and says when nobody is in that place', function (): void {
    Http::fake(['*/UpdateParticipant' => Http::sequence()->push(['identity' => 'pat'])->push(['code' => 'not_found', 'msg' => 'participant does not exist'], 404)]);

    expect($this->server->allow('room-1', 'pat', new CallRights(true, false, true)))->toBeTrue()
        ->and($this->server->allow('room-1', 'pat', new CallRights(true, false, true)))->toBeFalse();
    Http::assertSent(fn (Request $request): bool => $request['permission'] === ['can_publish' => true, 'can_subscribe' => false, 'can_publish_sources' => ['CAMERA', 'MICROPHONE'], 'can_publish_data' => false, 'can_update_metadata' => false, 'hidden' => false]
        && call16_grant($request) === ['roomAdmin' => true, 'room' => 'room-1']);
});

it('takes a person out together with every token of before this second', function (): void {
    Http::fake(['*/RemoveParticipant' => Http::response([])]);

    $this->server->remove('room-1', 'pat');

    Http::assertSent(fn (Request $request): bool => $request->data() === ['room' => 'room-1', 'identity' => 'pat', 'revoke_token_ts' => (string) CarbonImmutable::now()->getTimestamp()]);
});

it('does not mind a room that is gone already, and minds everything else', function (): void {
    Http::fake(['*/DeleteRoom' => Http::sequence()->push(['code' => 'not_found'], 404)->push(['code' => 'internal'], 500)->push('<html>', 404)]);

    $this->server->deleteRoom('room-1');

    expect(fn () => $this->server->deleteRoom('room-1'))->toThrow(CallServerAway::class, 'internal')
        ->and(fn () => $this->server->deleteRoom('room-1'))->toThrow(CallServerAway::class);
});

it('says "away" when there is no answer', function (): void {
    Http::fake(fn () => Http::failedConnection());

    expect(fn () => $this->server->look('room-1'))->toThrow(CallServerAway::class)
        ->and(fn () => $this->server->startedAt())->toThrow(CallServerAway::class);
});

it('reads when the call server was started', function (): void {
    Http::fake(['calls.test:6789/metrics' => Http::sequence()->push("# HELP x\nprocess_start_time_seconds 1.7995752005e+09\nother 1\n")->push('other 1')]);

    expect($this->server->startedAt()->format('U.v'))->toBe('1799575200.500')
        ->and(fn () => $this->server->startedAt())->toThrow(CallServerAway::class);
});
