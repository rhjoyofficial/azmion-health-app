<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Architecture\Support\SourceScan;

// Verifier round 2, seen outside the plan (plan-WP-07 B-X2): the starter kit's private channel `App.Models.User.{id}`
// is gone. A channel nobody uses is one more thing a signed-in session can ask the server to authorise. A module that needs live
// updates adds its channel (spec/05, the one list of channels) with its own rule, and its event to BROADCAST_EVENTS.

/** Each event that goes out live. */
const BROADCAST_EVENTS = [
    'app/Core/Notify/Events/NotificationCreated.php',
    // plan-WP-16: in a call, "ask again": a state, a bell, a word. No name, no text.
    'app/Modules/Calls/Events/ConsultMoved.php', 'app/Modules/Calls/Events/ConsultRing.php', 'app/Modules/Calls/Events/ConsultRingDeclined.php',
    'app/Modules/Calls/Events/ConsultMessageCreated.php', 'app/Modules/Calls/Events/ConsultFileShared.php',
];

it('registers the channel of the notice centre, the one of a call and no other', function (): void {
    expect(Broadcast::driver()->getChannels()->keys()->all())->toBe(['users.{id}', 'consults.{consult}']);
});

it('has one route for the live line, and none that names a login to the live server (user-auth)', function (): void {
    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => $route->uri())->filter(fn (string $uri): bool => str_starts_with($uri, 'broadcasting'))->values()->all();

    expect($uris)->toBe(['broadcasting/auth']);
});

it('opens a live line only for a login that is signed in on a live device and has agreed to the text of now', function (): void {
    $route = collect(Route::getRoutes()->getRoutes())->firstOrFail(fn ($route): bool => $route->uri() === 'broadcasting/auth');

    expect($route->gatherMiddleware())->toBe(['web', 'auth', 'device-session', 'consent-current', 'throttle:api']);
    $this->post('/broadcasting/auth', ['channel_name' => 'private-users.x', 'socket_id' => '1.1'], ['Accept' => 'application/json'])->assertUnauthorized();
});

it('nothing else on the server broadcasts: no event or notice implements a broadcast contract, nothing calls broadcast()', function (): void {
    $files = SourceScan::serverFiles(['app', 'routes', 'database']);
    // The channels stand in routes/channels.php, and the test above names each of them.
    $elsewhere = array_values(array_filter($files, fn (string $path): bool => ! Str::endsWith(str_replace('\\', '/', $path), 'routes/channels.php')));
    $hits = [...SourceScan::globalCalls($files, ['broadcast']), ...SourceScan::staticCalls($files, ['Broadcast'], ['private', 'presence', 'on', 'event']), ...SourceScan::staticCalls($elsewhere, ['Broadcast'], ['channel'])];
    foreach ($files as $path) {
        if (preg_match('/ShouldBroadcast|broadcastOn|toBroadcast|InteractsWithSockets/', (string) file_get_contents($path)) === 1 && ! Str::endsWith(str_replace('\\', '/', $path), BROADCAST_EVENTS)) {
            $hits[] = $path;
        }
    }

    expect($hits)->toBe([]);
});

// lib/echo.ts configures the Echo client for the modules that will need live updates and hands useEcho on. It is the one file that
// may name it, and it subscribes to nothing itself; whoever takes useEcho from it is found here.
it('only the notice centre and the page of a call listen, each on its own line, and nothing else names a channel in resources/js', function (): void {
    $hits = [];
    $client = resource_path('js/lib/echo.ts');
    expect((string) file_get_contents($client))->toContain('export { useEcho };')->not->toMatch('/useEcho\s*\(|\becho\(\)|\.private\(|\.listen\(/');
    // WP-15a: this file alone, loaded by the notice centre when it stands (plan-WP-15 decision 16).
    $centre = resource_path('js/kit/notices/live.tsx');
    expect((string) file_get_contents($centre))->toContain('useEcho(`users.${userId}`, \'.notification.created\'')
        ->and(substr_count((string) file_get_contents($centre), 'useEcho('))->toBe(1);
    // WP-16a: the page of a call on the channel the server names to those who may enter (plan-WP-16, step 1); three kinds of news, no content.
    $call = resource_path('js/kit/call/live.tsx');
    expect(preg_match_all('/useEcho\(channel, EVENTS\.(state|messages|papers), /', (string) file_get_contents($call)))->toBe(3)
        ->and(substr_count((string) file_get_contents($call), 'useEcho('))->toBe(3);
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js'), FilesystemIterator::SKIP_DOTS));
    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        // A test stands in for the line; it opens none.
        if (! in_array(str_replace('\\', '/', $file->getPathname()), array_map(static fn (string $one): string => str_replace('\\', '/', $one), [$client, $centre, $call]), true)
            && in_array($file->getExtension(), ['ts', 'tsx', 'js', 'jsx'], true) && ! str_contains($file->getFilename(), '.test.')
            && preg_match('/useEcho|\becho\(\)|new Echo\b|window\.Echo|App\.Models\.User|\.private\(|\.listen\(/', (string) file_get_contents($file->getPathname())) === 1) {
            $hits[] = $file->getPathname();
        }
    }

    expect($hits)->toBe([]);
});
