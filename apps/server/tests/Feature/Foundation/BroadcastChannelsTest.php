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
    // plan-WP-21: in a talk with the helper, "ask again". Nothing else.
    'app/Modules/AI/Events/HelperTalkMoved.php',
    // plan-WP-12b: the line of "a doctor now": something moved, an offer came or went.
    'app/Modules/Booking/Events/QueueMoved.php', 'app/Modules/Booking/Events/OfferChanged.php',
    // plan-WP-19 decision 20: the board of a shift: its id and two counts.
    'app/Modules/Booking/Events/BoardMoved.php',
];

it('registers the channel of the notice centre, the two of "a doctor now", the one of a call, the one of a talk with the helper, the one of a shift and no other', function (): void {
    expect(Broadcast::driver()->getChannels()->keys()->all())->toBe(['users.{id}', 'consults.{consult}', 'ai-chat-sessions.{talk}', 'bookings.{id}', 'doctors.{id}', 'duty-shifts.{shift}']);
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

// lib/echo.ts configures the Echo client for the modules that need live updates and hands useEcho on. It is the one file that may name
// it, and it subscribes to nothing itself; whoever takes useEcho from it stands in this list with the one line it listens on.
const BROADCAST_LISTENERS = [
    // WP-15a: loaded by the notice centre when it stands (plan-WP-15 decision 16).
    'js/kit/notices/live.tsx' => ['useEcho(`users.${userId}`, \'.notification.created\''],
    // WP-12b: the waiting page of the patient and the page of the duty doctor (plan-WP-12 decision 44).
    'js/kit/queue/live.tsx' => ['useEcho(`bookings.${bookingId}`, \'.queue.moved\'', 'useEcho(`doctors.${doctorId}`, \'.offer.changed\'',
        // plan-WP-19 decision 20: the board of a shift.
        "useEcho(\n        `duty-shifts.\${shiftId}`,\n        '.board.moved',"],
    // WP-16a: the page of a call on the channel the server names to those who may enter (plan-WP-16, step 1); three kinds of news, no content.
    'js/kit/call/live.tsx' => ['useEcho(channel, EVENTS.state, ', 'useEcho(channel, EVENTS.messages, ', 'useEcho(channel, EVENTS.papers, '],
    // WP-21a: a talk with the helper on its own channel, which the server opens to whoever may read the talk; it says only "ask again".
    'js/kit/helper/live.tsx' => ['useEcho(`ai-chat-sessions.${talkId}`, MOVED, '],
];

it('only the files of this list listen, each on its own line, and nothing else names a channel in resources/js', function (): void {
    $client = resource_path('js/lib/echo.ts');
    expect((string) file_get_contents($client))->toContain('export { useEcho };')->not->toMatch('/useEcho\s*\(|\becho\(\)|\.private\(|\.listen\(/');
    $known = [str_replace('\\', '/', $client)];
    foreach (BROADCAST_LISTENERS as $file => $lines) {
        $code = (string) file_get_contents(resource_path($file));
        $known[] = str_replace('\\', '/', resource_path($file));
        foreach ($lines as $line) {
            expect($code)->toContain($line);
        }
        expect(substr_count($code, 'useEcho('))->toBe(count($lines));
    }
    $hits = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js'), FilesystemIterator::SKIP_DOTS));
    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        // A test stands in for the line; it opens none.
        if (! in_array(str_replace('\\', '/', $file->getPathname()), $known, true)
            && in_array($file->getExtension(), ['ts', 'tsx', 'js', 'jsx'], true) && ! str_contains($file->getFilename(), '.test.')
            && preg_match('/useEcho|\becho\(\)|new Echo\b|window\.Echo|App\.Models\.User|\.private\(|\.listen\(/', (string) file_get_contents($file->getPathname())) === 1) {
            $hits[] = $file->getPathname();
        }
    }

    expect($hits)->toBe([]);
});
