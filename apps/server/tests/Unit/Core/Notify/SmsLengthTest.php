<?php

declare(strict_types=1);

use App\Core\Notify\SmsLength;

/*
 * How many SMS a text is (plan-WP-15 decision 5): 160 letters of the GSM alphabet, else 153 a part; one letter outside it and
 * the whole text counts 70, else 67 a part, in UTF-16 units.
 */

it('counts the parts of a text', function (string $text, int $parts): void {
    expect(SmsLength::parts($text))->toBe($parts);
})->with([
    'nothing' => ['', 1],
    '160 letters' => [str_repeat('a', 160), 1],
    '161 letters' => [str_repeat('a', 161), 2],
    'two full parts' => [str_repeat('a', 306), 2],
    'one more' => [str_repeat('a', 307), 3],
    'the euro sign counts two' => [str_repeat('a', 158).'€', 1],
    'the euro sign does not fit any more' => [str_repeat('a', 159).'€', 2],
    'a sign of two is never cut: it moves to the next part' => [str_repeat('a', 152).'€'.str_repeat('a', 152), 3],
    'the same length without it' => [str_repeat('a', 306), 2],
    'every sign that counts two' => [str_repeat('^{}[]~\\|', 10), 1],
    'the same, one part full' => [str_repeat('^{}[]~\\|', 10).'a', 2],
    'letters of the GSM alphabet beyond ASCII' => [str_repeat('é', 160), 1],
    'a line break is one letter' => [str_repeat("\n", 160), 1],
    '70 Bangla letters' => [str_repeat('ক', 70), 1],
    '71 Bangla letters' => [str_repeat('ক', 71), 2],
    '134 Bangla letters' => [str_repeat('ক', 134), 2],
    '135 Bangla letters' => [str_repeat('ক', 135), 3],
    'one Bangla letter in an English text' => [str_repeat('a', 70).'ক', 2],
    'a back tick is not in the alphabet' => [str_repeat('a', 70).'`', 2],
    'an emoji counts two' => [str_repeat('ক', 68).'😀', 1],
    'an emoji does not fit any more' => [str_repeat('ক', 69).'😀', 2],
    'an emoji is never cut' => [str_repeat('ক', 66).'😀'.str_repeat('ক', 66), 3],
    'joiners and vowel signs are letters of their own' => [str_repeat('ক্ষি', 14), 1],
    'the same and one more' => [str_repeat('ক্ষি', 17).'কখগ', 2],
]);
