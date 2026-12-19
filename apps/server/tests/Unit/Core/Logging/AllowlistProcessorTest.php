<?php

declare(strict_types=1);

use App\Core\Logging\AllowlistProcessor;
use Monolog\Level;
use Monolog\LogRecord;

/*
 * Logs never hold secrets (plan-WP-07 decision 40, spec/03 section 8.6, T04, T11): the processor keeps only
 * allow-listed context and extra keys and masks long digit runs, phone numbers and Sanctum tokens in the text.
 */

function allowlistRecord(string $message, array $context = [], array $extra = []): LogRecord
{
    return new LogRecord(new DateTimeImmutable('2027-01-15 06:00:00'), 'testing', Level::Info, $message, $context, $extra);
}

function allowlistRun(string $message, array $context = [], array $extra = []): LogRecord
{
    return (new AllowlistProcessor)(allowlistRecord($message, $context, $extra));
}

it('keeps the allow-listed context keys and drops every other key, naming what it dropped', function (): void {
    $record = allowlistRun('sign-in step', [
        'request_id' => '01JF3X8M9Q',
        'route_name' => 'api.me.permissions',
        'status' => 200,
        'duration_ms' => 12,
        'actor_role' => 'ADM',
        'event' => 'pin_failed',
        'attempts_count' => 3,
        'phone' => '+8801712345678',
        'pin' => '482913',
        'code' => '135790',
        'ticket' => 'tkt_secret_value',
        'trust_token' => 'abc',
        'totp_secret' => 'JBSWY3DPEHPK3PXP',
        'recovery_code' => 'ABCDE-FGHJK',
        'body' => 'Your Dorodi code is 135790',
    ]);

    expect($record->context)->toBe([
        'request_id' => '01JF3X8M9Q',
        'route_name' => 'api.me.permissions',
        'status' => 200,
        'duration_ms' => 12,
        'actor_role' => 'ADM',
        'event' => 'pin_failed',
        'attempts_count' => 3,
        'context_dropped' => ['body', 'code', 'phone', 'pin', 'recovery_code', 'ticket', 'totp_secret', 'trust_token'],
    ]);
});

it('keeps an *_id key only when its value is an id (a uuid or a small number)', function (): void {
    $record = allowlistRun('x', [
        'user_id' => '0194b3a0-0000-7000-8000-0000000000aa',
        'device_session_id' => '0194b3a0-0000-7000-8000-0000000000bb',
        'token_id' => 42,
        'device_id' => 'install-1234-secretish',
    ]);

    expect($record->context)->toBe([
        'user_id' => '0194b3a0-0000-7000-8000-0000000000aa',
        'device_session_id' => '0194b3a0-0000-7000-8000-0000000000bb',
        'token_id' => 42,
        'device_id' => '[not an id]',
    ]);
});

it('masks a run of 10 or more digits, Latin or Bangla, keeping the last 3', function (): void {
    $record = allowlistRun('sent to +8801712345678 and ০১৭১২৩৪৫৬৭৮, order 12345 at 2027-01-15 06:00:00');

    expect($record->message)->toBe('sent to +**********678 and ********৬৭৮, order 12345 at 2027-01-15 06:00:00');
});

it('masks a Bangladesh mobile number written with spaces or dashes', function (string $written): void {
    expect(allowlistRun("call {$written} now")->message)->not->toMatch('/1712/');
})->with(['01712 345678', '01712-345678', '+880 1712-345678', '880-1712 345678']);

it('masks a Sanctum token and a bearer header in the text', function (): void {
    $token = '7|'.str_repeat('aB3', 14);

    $record = allowlistRun("token {$token} sent; header Authorization: Bearer {$token}");

    expect($record->message)->not->toContain(str_repeat('aB3', 14))
        ->and($record->message)->toContain('[token]');
});

it('masks the values it keeps, nested lists included', function (): void {
    $record = allowlistRun('audit seal check failed', [
        'reason' => 'user typed +8801712345678',
        'problems' => ['row of 01812345678 changed', ['deep' => '01912345678']],
        'days' => 3,
    ]);

    expect($record->context['reason'])->toBe('user typed +**********678')
        ->and($record->context['problems'])->toBe(['row of ********678 changed', ['deep' => '********678']])
        ->and($record->context['days'])->toBe(3);
});

it('turns an exception into its class, a masked message and the frames without arguments', function (): void {
    $inner = new RuntimeException('database said +8801712345678');
    $exception = new LogicException('pin check failed for 01812345678', 0, $inner);

    $record = allowlistRun('boom', ['exception' => $exception]);
    $shown = $record->context['exception'];

    expect($shown)->toBeArray()
        ->and($shown['class'])->toBe(LogicException::class)
        ->and($shown['message'])->toBe('pin check failed for ********678')
        ->and($shown['file'])->toContain('AllowlistProcessorTest.php:')
        ->and($shown['previous']['class'])->toBe(RuntimeException::class)
        ->and($shown['previous']['message'])->toBe('database said +**********678')
        ->and(json_encode($shown))->not->toContain('1712345678')
        ->and($shown['trace'])->each->toBeString();
});

it('applies the same rules to the extra fields other processors add', function (): void {
    $record = allowlistRun('x', [], ['request_id' => 'r-1', 'url' => '/freeze/secret-token', 'ip' => '203.0.113.9']);

    expect($record->extra)->toBe(['request_id' => 'r-1', 'extra_dropped' => ['ip', 'url']]);
});

it('replaces an object it keeps by its class name, never its contents', function (): void {
    $record = allowlistRun('x', ['status' => new ArrayObject(['phone' => '+8801712345678'])]);

    expect($record->context['status'])->toBe('[object ArrayObject]');
});

it('gives the same answer when it runs twice (a stack channel runs it per channel)', function (): void {
    $processor = new AllowlistProcessor;
    $once = $processor(allowlistRecord('to 01712345678', ['pin' => '1', 'status' => 2]));
    $twice = $processor($once);

    expect($twice->message)->toBe($once->message)
        ->and($twice->context)->toBe($once->context);
});
