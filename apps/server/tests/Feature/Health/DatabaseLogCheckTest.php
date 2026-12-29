<?php

declare(strict_types=1);

use App\Core\Health\Checks\DatabaseLogCheck;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-12, T11: PostgreSQL writes a log of its own, past everything the app does. By itself it adds "DETAIL: Failing row contains
 * (...)" to every write that fails: a name, a reason, an answer about health in plain words. Three settings of the server stop it, and
 * the health page asks for them, because the database of the real website is another machine than this one.
 */

beforeEach(fn () => DB::beginTransaction());

afterEach(fn () => DB::rollBack());

/** @param array<string, string> $settings */
function databaseLogSays(array $settings): void
{
    foreach (['log_error_verbosity' => 'terse', 'log_parameter_max_length' => '0', 'log_parameter_max_length_on_error' => '0', ...$settings] as $name => $value) {
        DB::statement("SET LOCAL {$name} = '{$value}'");
    }
}

it('is content with a server whose log names no value', function (): void {
    databaseLogSays([]);

    (new DatabaseLogCheck)->run();
})->throwsNoExceptions();

it('names the setting of a server whose log would name values', function (string $name, string $value): void {
    databaseLogSays([$name => $value]);

    expect(fn () => (new DatabaseLogCheck)->run())->toThrow(RuntimeException::class, $name);
})->with([
    ['log_error_verbosity', 'default'], ['log_error_verbosity', 'verbose'],
    ['log_parameter_max_length', '-1'], ['log_parameter_max_length_on_error', '64'],
]);

it('is one of the checks of the health page', function (): void {
    expect(config('health.checks'))->toContain(DatabaseLogCheck::class);
});

it('finds the server of this machine set that way', function (): void {
    $says = rescue(fn () => (new DatabaseLogCheck)->run() ?? 'content', fn (Throwable $e): string => $e->getMessage(), false);

    expect($says)->toBe('content', 'Make the postgres container anew from infra/local/compose.yaml, or run the statements beside DatabaseLogCheck in app/Core/README.md. '.$says);
});
