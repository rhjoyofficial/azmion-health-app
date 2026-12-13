<?php

declare(strict_types=1);

use App\Core\Logging\AllowlistTap;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
 * The log scan (plan-WP-07 decision 40, spec/03 section 8.6, T04, T11): run a journey with the REAL file channel and
 * prove the log file holds none of the secrets the journey used. This file is the scaffold: the helper, and proofs
 * that the allow-list is wired into every channel. The lead plugs every sign-in journey of decision 26 in at step 4
 * with `logScanAssertClean(fn () => <journey>, [<code>, <PIN>, <ticket>, <trust token>, <API token>, <TOTP secret>,
 * <recovery code>, <full phone in each written form>])`.
 */

/**
 * Run $journey with the default log channel pointed at a fresh file (the real `single` driver, with the taps of the
 * `single` channel in config/logging.php), then assert the file holds none of $secrets. Returns the log text so a
 * test can also check what it should hold.
 *
 * @param  list<string>  $secrets
 */
function logScanAssertClean(Closure $journey, array $secrets): string
{
    $path = storage_path('logs/logscan-'.Str::uuid()->toString().'.log');
    config([
        'logging.channels.logscan' => array_merge(config('logging.channels.single'), ['path' => $path]),
        'logging.default' => 'logscan',
    ]);
    Log::forgetChannel('logscan');

    try {
        $journey();
        $text = is_file($path) ? (string) file_get_contents($path) : '';
    } finally {
        Log::forgetChannel('logscan');
        if (is_file($path)) {
            unlink($path);
        }
    }

    foreach ($secrets as $secret) {
        expect($secret)->not->toBe('');
        expect(str_contains($text, $secret))->toBeFalse("the log holds a secret: {$secret}");
    }

    return $text;
}

it('taps the allow-list into every channel in config/logging.php', function (): void {
    $missing = [];
    foreach (config('logging.channels') as $name => $channel) {
        if (! in_array(AllowlistTap::class, $channel['tap'] ?? [], true)) {
            $missing[] = $name;
        }
    }

    expect($missing)->toBe([]);
});

it('writes no phone, PIN, code, ticket or token that a careless log call hands it', function (): void {
    $token = '9|'.Str::random(40);

    $text = logScanAssertClean(function () use ($token): void {
        Log::info('code sent to +8801712345678 for {phone}', [
            'request_id' => 'logscan-req-1',
            'phone' => '+8801712345678',
            'pin' => '482913',
            'code' => '135790',
            'ticket' => 'tkt-logscan-secret',
            'api_token' => $token,
        ]);
        Log::warning("bearer {$token} refused");
    }, ['8801712345678', '1712345678', '482913', '135790', 'tkt-logscan-secret', $token, Str::after($token, '|')]);

    expect($text)->toContain('logscan-req-1')
        ->and($text)->toContain('context_dropped');
});

it('writes a reported exception without the secret in its message', function (): void {
    logScanAssertClean(function (): void {
        report(new RuntimeException('PIN check failed for 01812345678 with token 5|'.str_repeat('Zx9', 14)));
    }, ['01812345678', '1812345678', str_repeat('Zx9', 14)]);
});

it('also cleans a channel used by name and a stack of channels', function (): void {
    $path = storage_path('logs/logscan-'.Str::uuid()->toString().'.log');
    config([
        'logging.channels.logscan_single' => array_merge(config('logging.channels.single'), ['path' => $path]),
        'logging.channels.logscan_stack' => array_merge(config('logging.channels.stack'), ['channels' => ['logscan_single']]),
    ]);

    try {
        Log::channel('logscan_stack')->info('stack to 01912345678', ['pin' => '246810']);
        Log::channel('logscan_single')->info('single to 01612345678', ['code' => '975310']);
        $text = (string) file_get_contents($path);
    } finally {
        Log::forgetChannel('logscan_stack');
        Log::forgetChannel('logscan_single');
        if (is_file($path)) {
            unlink($path);
        }
    }

    expect($text)->not->toContain('1912345678')
        ->and($text)->not->toContain('1612345678')
        ->and($text)->not->toContain('246810')
        ->and($text)->not->toContain('975310');
});
