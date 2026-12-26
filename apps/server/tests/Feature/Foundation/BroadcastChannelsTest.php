<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Broadcast;
use Tests\Architecture\Support\SourceScan;

// Verifier round 2, seen outside the plan (plan-WP-07 B-X2): the starter kit's private channel `App.Models.User.{id}`
// is gone. Nothing in WP-07 broadcasts or listens, and a channel nobody uses is one more thing a signed-in session
// can ask the server to authorise. The module that first needs live updates adds its channel with its own rule.

it('registers no broadcast channel', function (): void {
    expect(Broadcast::driver()->getChannels()->keys()->all())->toBe([]);
});

it('nothing on the server broadcasts: no event or notice implements a broadcast contract, nothing calls broadcast()', function (): void {
    $files = SourceScan::serverFiles(['app', 'routes', 'database']);
    $hits = [...SourceScan::globalCalls($files, ['broadcast']), ...SourceScan::staticCalls($files, ['Broadcast'], ['channel', 'private', 'presence', 'on', 'event'])];
    foreach ($files as $path) {
        if (preg_match('/ShouldBroadcast|broadcastOn|toBroadcast|InteractsWithSockets/', (string) file_get_contents($path)) === 1) {
            $hits[] = $path;
        }
    }

    expect($hits)->toBe([]);
});

// lib/echo.ts configures the Echo client for the modules that will need live updates and hands useEcho on. It is the one file that
// may name it, and it subscribes to nothing itself; whoever takes useEcho from it is found here.
it('nothing in the pages listens: no subscription and no channel name in resources/js', function (): void {
    $hits = [];
    $client = resource_path('js/lib/echo.ts');
    expect((string) file_get_contents($client))->toContain('export { useEcho };')->not->toMatch('/useEcho\s*\(|\becho\(\)|\.private\(|\.listen\(/');
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js'), FilesystemIterator::SKIP_DOTS));
    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if ($file->getPathname() !== $client && in_array($file->getExtension(), ['ts', 'tsx', 'js', 'jsx'], true)
            && preg_match('/useEcho|\becho\(\)|new Echo\b|window\.Echo|App\.Models\.User|\.private\(|\.listen\(/', (string) file_get_contents($file->getPathname())) === 1) {
            $hits[] = $file->getPathname();
        }
    }

    expect($hits)->toBe([]);
});
