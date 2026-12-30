<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Calls\Support\LiveKit\CallRights;
use App\Modules\Calls\Support\LiveKit\CallToken;
use App\Modules\Calls\Support\LiveKit\LiveKitServer;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\SignalLine;

/*
 * "Taken out is out" (plan-WP-16 decision 5), on a REAL call server of our version and our file. It needs LIVEKIT_TEST_URL (http://host:port),
 * LIVEKIT_TEST_METRICS and LIVEKIT_TEST_SECRET; without them the group is skipped, and the skip is counted in the hand-back.
 *
 * The call server hands out tokens of its own during a call, so a browser can come back after a break. Such a token must die with the
 * others, or a caregiver whose link has ended comes back in by themself.
 */

uses(RefreshDatabase::class)->group('livekit');

beforeEach(function (): void {
    $url = (string) getenv('LIVEKIT_TEST_URL');
    if ($url === '') {
        $this->markTestSkipped('no call server for tests');
    }
    $this->seed(SettingDefinitionSeeder::class);
    $this->url = $url;
    $this->tokens = new CallToken(app(Clock::class), 'devkey', (string) getenv('LIVEKIT_TEST_SECRET'));
    $this->server = new LiveKitServer($this->tokens, app(SettingsService::class), app(Clock::class), $url, (string) getenv('LIVEKIT_TEST_METRICS'));
    $this->room = 'c-'.Str::uuid7().'-test';
    $this->place = (string) Str::uuid7();
    $this->token = fn (): string => $this->tokens->join($this->room, $this->place, new CallRights(false, false, true), 10);
});

afterEach(function (): void {
    if (isset($this->room)) {
        $this->server->deleteRoom($this->room);
    }
});

it('opens no room for a token alone', function (): void {
    expect(SignalLine::open($this->url, ($this->token)()))->toBeNull()->and($this->server->look($this->room))->toBeNull();
});

it('lets a removed person in with no token of before, also not with one the call server handed out itself', function (): void {
    $this->server->createRoom($this->room);
    $ours = ($this->token)();
    $line = SignalLine::open($this->url, $ours);
    expect($line)->not->toBeNull();

    // New rights are one of the moments at which it hands out a token.
    expect($this->server->allow($this->room, $this->place, new CallRights(true, true, true)))->toBeTrue();
    $theirs = $line->refreshedToken(10);
    expect($theirs)->not->toBeNull('the call server handed out no token: this test would prove nothing')->and($theirs)->not->toBe($ours);
    // It works before the removal, so a refusal afterwards is the removal's.
    $again = SignalLine::open($this->url, (string) $theirs);
    expect($again)->not->toBeNull();

    // The call server compares whole seconds.
    sleep(1);
    $this->server->remove($this->room, $this->place);
    expect($again?->isShut(5))->toBeTrue('the person is still in the room')
        ->and(SignalLine::open($this->url, $ours))->toBeNull('our old token')
        ->and(SignalLine::open($this->url, (string) $theirs))->toBeNull('the token of the call server')
        ->and($this->server->look($this->room)?->people)->toBe([]);

    // Whoever gets the right back gets a new token from us, and comes in.
    sleep(1);
    $new = SignalLine::open($this->url, ($this->token)());
    expect($new)->not->toBeNull();
    $new?->close();
});

it('kills a token that was given and never used: its doctor lost the patient before they came in', function (): void {
    $this->server->createRoom($this->room);
    $unused = ($this->token)();
    sleep(1);
    // Nobody of this name is in the room, and all the same the token must open nothing any more.
    expect($this->server->look($this->room)?->people)->toBe([]);
    $this->server->remove($this->room, $this->place);

    expect(SignalLine::open($this->url, $unused))->toBeNull();
});

it('says when it was started, and does not count somebody who has only knocked', function (): void {
    $this->server->createRoom($this->room);
    $line = SignalLine::open($this->url, ($this->token)());
    usleep(500_000);

    expect($this->server->startedAt()->isPast())->toBeTrue()
        // Without a line for sound and picture nobody is there. What it says about people who are, two real browsers show (call-journeys).
        ->and($this->server->look($this->room)?->people)->toBe([]);
    $line?->close();
});
