<?php

declare(strict_types=1);

use App\Modules\Education\Support\Subtitles;
use App\Modules\Education\Support\VideoProblem;

/*
 * The subtitles of a video (plan-WP-23 decision 24): the file of the person is read, and the server writes a new one that holds the
 * times and the plain words only. No style, no place on the screen, no tag, no word of the server about what was in it.
 */

function subtitlesRefusal(string $file): ?string
{
    try {
        Subtitles::rewrite($file);
    } catch (VideoProblem $problem) {
        return $problem->problem;
    }

    return null;
}

it('writes the times and the words of each cue', function (): void {
    $file = "\u{FEFF}WEBVTT - made by a program\nKind: captions\n\nSTYLE\n::cue { background: url(https://example.test/x) }\n\nREGION\nid:one\n\nNOTE who made this\nand more\n\n"
        ."intro\n00:01.000 --> 00:02.500 line:0 position:20% align:start\nHello\nworld\n\n01:00:03.000 --> 01:00:04.000\nহাত ধোয়া\n";

    expect(Subtitles::rewrite($file))->toBe("WEBVTT\n\n00:00:01.000 --> 00:00:02.500\nHello\nworld\n\n01:00:03.000 --> 01:00:04.000\nহাত ধোয়া\n");
});

it('takes every tag out and leaves the signs of a text harmless', function (string $words, string $plain): void {
    expect(Subtitles::rewrite("WEBVTT\n\n00:01.000 --> 00:02.000\n{$words}\n"))->toBe("WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n{$plain}\n");
})->with([
    'a voice' => ['<v Doctor Sample>Good <b>morning</b></v>', 'Good morning'],
    'a time inside' => ['One <00:01.500><c.loud>two</c>', 'One two'],
    'a script' => ['<script>alert(1)</script>', 'alert(1)'],
    'a written tag' => ['&lt;img src=x&gt; &amp; more', '&lt;img src=x&gt; &amp; more'],
    'a tag that is not closed' => ['less <img src=x', 'less'],
    'an ampersand' => ['salt & water', 'salt &amp; water'],
    'a written arrow' => ['this --&gt; that', 'this --&gt; that'],
    'hidden signs' => ["a\u{0}b\u{7}c", 'abc'],
]);

it('reads the three ends of a line', function (string $end): void {
    expect(Subtitles::rewrite(implode($end, ['WEBVTT', '', '00:01.000 --> 00:02.000', 'One', '', '00:02.000 --> 00:03.000', 'Two'])))
        ->toBe("WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nOne\n\n00:00:02.000 --> 00:00:03.000\nTwo\n");
})->with(["\n", "\r\n", "\r"]);

it('leaves a cue without words out', function (): void {
    expect(Subtitles::rewrite("WEBVTT\n\n00:01.000 --> 00:02.000\n<i></i>\n\n00:02.000 --> 00:03.000\nTwo"))->toBe("WEBVTT\n\n00:00:02.000 --> 00:00:03.000\nTwo\n");
});

it('refuses what is no file of subtitles', function (string $file): void {
    expect(subtitlesRefusal($file))->toBe('captions_unreadable');
})->with([
    'empty' => [''], 'only the first word' => ['WEBVTT'], 'no first word' => ["00:01.000 --> 00:02.000\nHello"], 'glued to it' => ["WEBVTTX\n\n00:01.000 --> 00:02.000\nHello"],
    'SubRip' => ["1\n00:00:01,000 --> 00:00:02,000\nHello"], 'a comma in the time' => ["WEBVTT\n\n00:01,000 --> 00:02,000\nHello"],
    'the end before the start' => ["WEBVTT\n\n00:02.000 --> 00:01.000\nHello"], 'no length' => ["WEBVTT\n\n00:02.000 --> 00:02.000\nHello"],
    'a minute of 60 seconds' => ["WEBVTT\n\n00:60.000 --> 01:61.000\nHello"], 'no words at all' => ["WEBVTT\n\n00:01.000 --> 00:02.000\n\n"],
    'another alphabet' => [mb_convert_encoding("WEBVTT\n\n00:01.000 --> 00:02.000\nHello", 'UTF-16')], 'broken signs' => ["WEBVTT\n\n00:01.000 --> 00:02.000\n\xC3\x28"],
    'a picture' => ["\x89PNG\r\n\x1A\n"],
]);

it('refuses a file over 512 KB before it reads it, and one of too many cues', function (): void {
    $cue = "\n\n00:01.000 --> 00:02.000\nHello";
    expect(subtitlesRefusal('WEBVTT'.str_repeat($cue, 20_000)))->toBe('captions_too_large')
        ->and(subtitlesRefusal('WEBVTT'.str_repeat("\n\n00:01.000 --> 00:02.000\na", Subtitles::MAX_CUES + 1)))->toBe('captions_unreadable')
        ->and(subtitlesRefusal('WEBVTT'.str_repeat("\n\n00:01.000 --> 00:02.000\na", Subtitles::MAX_CUES)))->toBeNull();
});

it('reads its own file to the same file', function (): void {
    $once = Subtitles::rewrite("WEBVTT\n\n00:01.000 --> 00:02.000\nsalt &amp; <b>water</b> &lt;b&gt;");
    expect(Subtitles::rewrite($once))->toBe($once);
});
