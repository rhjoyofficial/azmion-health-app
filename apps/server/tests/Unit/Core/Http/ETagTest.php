<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use Illuminate\Http\Request;

/*
 * ETag, the parts that need no database (shared base of WP-08 and WP-09, piece 6; plan-WP-08 decision 8,
 * plan-WP-09 decision 53): the version of a set of ids, the comparison, and reading the version a request sent.
 * The row version (id + updated_at in microseconds, compared in SQL inside the row lock) is in
 * tests/Feature/Core/Http/ETagTest.php.
 */

it('gives a set of ids one version, whatever their order', function (): void {
    $a = '0194b3a0-0000-7000-8000-0000000000aa';
    $b = '0194b3a0-0000-7000-8000-0000000000bb';

    $version = ETag::ofSet('profile.sharing', [$a, $b]);

    expect($version)->toMatch('/^W\/"[0-9a-f]{32}"$/')
        ->and(ETag::ofSet('profile.sharing', [$b, $a]))->toBe($version)
        ->and(ETag::ofSet('profile.sharing', [$a]))->not->toBe($version)
        ->and(ETag::ofSet('profile.sharing', []))->toMatch('/^W\/"[0-9a-f]{32}"$/')
        ->and(ETag::ofSet('profile.sharing', []))->not->toBe($version)
        // The name is part of the version: the same ids under another name are another thing.
        ->and(ETag::ofSet('staff.roles', [$a, $b]))->not->toBe($version);
});

it('does not mix up two sets whose ids only join to the same text', function (): void {
    expect(ETag::ofSet('x', ['ab', 'c']))->not->toBe(ETag::ofSet('x', ['a', 'bc']));
});

it('matches the same version in the three ways a client may send it back', function (): void {
    $version = ETag::ofSet('x', ['1']);
    $bare = substr($version, 3, -1);

    expect(ETag::matches($version, $version))->toBeTrue()
        ->and(ETag::matches('"'.$bare.'"', $version))->toBeTrue()
        ->and(ETag::matches($bare, $version))->toBeTrue()
        ->and(ETag::matches(' '.$version.' ', $version))->toBeTrue();
});

it('never matches an empty, wildcard, listed or other version', function (string $sent): void {
    $version = ETag::ofSet('x', ['1']);

    expect(ETag::matches($sent, $version))->toBeFalse();
})->with([
    'empty' => [''],
    'the wildcard' => ['*'],
    'another version' => ['W/"00000000000000000000000000000000"'],
    'a list of versions' => [fn (): string => ETag::ofSet('x', ['1']).', '.ETag::ofSet('x', ['2'])],
    'upper case' => [fn (): string => strtoupper(substr(ETag::ofSet('x', ['1']), 3, -1))],
    'not a version at all' => ['version-7'],
    // Only blanks around a version are let go. A NUL or another control character is not a blank.
    'the version with a NUL after it' => [fn (): string => substr(ETag::ofSet('x', ['1']), 3, -1)."\0"],
    'the version with a NUL before it' => [fn (): string => "\0".ETag::ofSet('x', ['1'])],
    'the version with a vertical tab after it' => [fn (): string => ETag::ofSet('x', ['1'])."\v"],
]);

it('reads the version a request sent: the If-Match header, else the version field', function (): void {
    $header = Request::create('/x', 'PATCH', ['version' => 'from-field']);
    $header->headers->set('If-Match', 'W/"from-header"');
    $field = Request::create('/x', 'PATCH', ['version' => 'from-field']);
    $none = Request::create('/x', 'PATCH');
    $notText = Request::create('/x', 'PATCH', ['version' => ['a']]);

    expect(ETag::sent($header))->toBe('W/"from-header"')
        ->and(ETag::sent($field))->toBe('from-field')
        ->and(ETag::sent($none))->toBeNull()
        ->and(ETag::sent($notText))->toBeNull();
});
