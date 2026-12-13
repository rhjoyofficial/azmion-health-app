<?php

declare(strict_types=1);

use App\Core\Database\Casts\PgArray;
use Illuminate\Support\Facades\DB;

it('writes a quoted literal and reads it back', function (array $values): void {
    expect(PgArray::parse(PgArray::literal($values)))->toBe($values);
})->with([
    'empty' => [[]],
    'one' => [['video']],
    'two' => [['video', 'audio']],
    'comma, quote, brace, backslash' => [['a,b', 'say "hi"', '{x}', 'back\\slash']],
    'the word NULL as text' => [['NULL']],
    'spaces and Bangla' => [[' padded ', 'বাংলা']],
]);

it('reads the unquoted form PostgreSQL returns for simple values', function (): void {
    expect(PgArray::parse('{video,audio}'))->toBe(['video', 'audio'])
        ->and(PgArray::parse('{}'))->toBe([]);
});

it('round-trips through a real text[] and uuid[] column', function (): void {
    $values = ['a,b', 'say "hi"', 'NULL', 'বাংলা'];
    $text = DB::selectOne('SELECT ?::text[] AS v', [PgArray::literal($values)]);
    $uuid = DB::selectOne(
        'SELECT ?::uuid[] AS v',
        [PgArray::literal(['0193b2c4-0000-7000-8000-000000000001', '0193b2c4-0000-7000-8000-000000000002'])],
    );

    expect(PgArray::parse($text->v))->toBe($values)
        ->and(PgArray::parse($uuid->v))->toBe(['0193b2c4-0000-7000-8000-000000000001', '0193b2c4-0000-7000-8000-000000000002']);
});

it('refuses NULL elements, non-strings and non-literals', function (): void {
    expect(fn () => PgArray::parse('{a,NULL}'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PgArray::literal(['a', null]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PgArray::literal([1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PgArray::parse('video'))->toThrow(InvalidArgumentException::class);
});
