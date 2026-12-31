<?php

declare(strict_types=1);

/*
 * `migrate:fresh` drops tables and not SQL functions (CLAUDE.md): a plain CREATE FUNCTION works on a new database and fails on the
 * second run on the same one. A new test machine never shows it, so the words of the migrations are read here.
 */
it('writes every SQL function of a migration so that it can be written again', function (): void {
    $files = glob(dirname(__DIR__, 2).'/database/migrations/*.php') ?: [];
    expect(count($files))->toBeGreaterThan(100);

    $plain = array_filter($files, fn (string $file): bool => preg_match('/\bCREATE\s+FUNCTION\b/i', (string) file_get_contents($file)) === 1);

    expect(array_values(array_map(basename(...), $plain)))->toBe([]);
});
