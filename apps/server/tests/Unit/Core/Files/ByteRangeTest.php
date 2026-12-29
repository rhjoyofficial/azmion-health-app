<?php

declare(strict_types=1);

use App\Core\Files\ByteRange;

/*
 * One `Range` header read against a file of a known size (plan-WP-10 decision 24a, RFC 9110 section 14): one piece, cut to
 * the end of the file and to the largest piece, or null (the caller answers 416).
 */

it('reads one piece and cuts it to the file and to the cap', function (string $header, int $size, int $first, int $last): void {
    $range = ByteRange::read($header, $size, 1000);

    expect($range)->not->toBeNull()
        ->and([$range->first, $range->last, $range->length()])->toBe([$first, $last, $last - $first + 1]);
})->with([
    'the first two bytes' => ['bytes=0-1', 5000, 0, 1],
    'one byte' => ['bytes=7-7', 5000, 7, 7],
    'the last byte' => ['bytes=4999-4999', 5000, 4999, 4999],
    'an open end gets one piece' => ['bytes=0-', 5000, 0, 999],
    'an open end in the middle' => ['bytes=2500-', 5000, 2500, 3499],
    'an open end near the end' => ['bytes=4500-', 5000, 4500, 4999],
    'exactly the cap' => ['bytes=0-999', 5000, 0, 999],
    'one more than the cap' => ['bytes=0-1000', 5000, 0, 999],
    'an end past the file' => ['bytes=4990-9999', 5000, 4990, 4999],
    'an end no integer can hold' => ['bytes=10-'.str_repeat('9', 40), 5000, 10, 1009],
    'a suffix' => ['bytes=-10', 5000, 4990, 4999],
    'a suffix longer than the file' => ['bytes=-9999', 500, 0, 499],
    'a suffix no integer can hold' => ['bytes=-'.str_repeat('9', 40), 500, 0, 499],
    'a suffix longer than the cap begins where it was asked to' => ['bytes=-3000', 5000, 2000, 2999],
    'leading zeros' => ['bytes=0010-0011', 5000, 10, 11],
    'the unit in capitals' => ['Bytes=0-1', 5000, 0, 1],
    'a file of one byte' => ['bytes=0-', 1, 0, 0],
]);

it('refuses everything else', function (string $header, int $size): void {
    expect(ByteRange::read($header, $size, 1000))->toBeNull();
})->with([
    'a start at the size' => ['bytes=5000-', 5000],
    'a start past the size' => ['bytes=5001-6000', 5000],
    'a start no integer can hold' => ['bytes='.str_repeat('9', 40).'-', 5000],
    'the last zero bytes' => ['bytes=-0', 5000],
    'an end before the start' => ['bytes=10-9', 5000],
    'two pieces' => ['bytes=0-1,5-6', 5000],
    'two pieces with a space' => ['bytes=0-1, 5-6', 5000],
    'a hundred pieces' => ['bytes='.implode(',', array_fill(0, 100, '0-')), 5000],
    'no numbers' => ['bytes=-', 5000],
    'no piece' => ['bytes=', 5000],
    'a word' => ['bytes=a-b', 5000],
    'a sign' => ['bytes=+1-2', 5000],
    'a negative end' => ['bytes=1--2', 5000],
    'another unit' => ['items=0-1', 5000],
    'no unit' => ['0-1', 5000],
    'a line break at the end' => ["bytes=0-1\n", 5000],
    'spaces' => ['bytes= 0-1', 5000],
    'nothing' => ['', 5000],
    'other digits than 0 to 9' => ['bytes=০-১', 5000],
    'an empty file' => ['bytes=0-', 0],
    'the end of an empty file' => ['bytes=-5', 0],
]);
