<?php

declare(strict_types=1);

use Tests\Architecture\Support\SourceScan;

/*
 * One way to erase a login (plan-WP-08 decision 33): TombstoneLogin. It also ends the messages of the login, so a second way would leave
 * them. Whoever adds one is stopped here: the word "erased" is written into `users` in one file, no login is deleted, and the callers of
 * TombstoneLogin are named.
 */

const ERASED_LOGIN = 'app/Modules/Foundation/Actions/TombstoneLogin.php';

/** @return list<string> the files of the app whose code, without its comments, has this */
function erasedLoginFiles(string $pattern): array
{
    $found = [];
    foreach (SourceScan::appFiles() as $path) {
        $code = implode(' ', array_map(fn (PhpToken $token): string => $token->text,
            array_filter(PhpToken::tokenize((string) file_get_contents($path)), fn (PhpToken $token): bool => ! $token->isIgnorable())));
        if (preg_match($pattern, $code) === 1) {
            $found[] = str_replace([str_replace('\\', '/', dirname(__DIR__, 2)).'/'], '', str_replace('\\', '/', $path));
        }
    }
    sort($found);

    return $found;
}

it('marks a login as erased in one place only', function (): void {
    // In SQL, in an array of values, and set on the model.
    expect(erasedLoginFiles('/UPDATE\s+users\b[^;]*status\s*=\s*\W?erased/i'))->toBe([ERASED_LOGIN])
        ->and(erasedLoginFiles('/([\'"])status\1\s*=>\s*([\'"])erased\2|->\s*status\s*=\s*([\'"])erased\3/'))->toBe([]);
});

it('deletes no login: its row stays, emptied', function (): void {
    expect(erasedLoginFiles('/DELETE\s+FROM\s+users\b|table\s*\(\s*([\'"])users\1\s*\)[^;]*->\s*delete\s*\(|\bUser\s*::[^;]*->\s*(force)?delete\s*\(|\$user\s*->\s*(force)?delete\s*\(/i'))->toBe([]);
});

it('knows everybody who erases a login', function (): void {
    expect(erasedLoginFiles('/\bTombstoneLogin\s+\$|\bTombstoneLogin\s*::\s*class/'))->toBe([
        'app/Modules/Accounts/Actions/DataRights/EraseAccount.php',
        // After a restore from a copy: the person again, and a login whose person or application came after the copy (plan-WP-25 decision 14).
        'app/Modules/Accounts/Actions/DataRights/EraseAgain.php',
        'app/Modules/Doctors/Actions/Review/EraseDoctorApplication.php',
        // Who worked here and left, years later; after a restore the same again.
        'app/Modules/Foundation/Actions/EraseFormerLogin.php',
        'app/Modules/Foundation/Backups/EraseLoginAgain.php',
    ]);
});
