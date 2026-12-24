<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\PdfActiveContent;
use Tests\Support\HostilePdf;

/*
 * The time a PDF may take is bounded by its size, never by its square (plan-WP-11, "Lead decisions after round 1", R7
 * point 1; finding H-1 of review RW11-1KA). A clock on a busy PC proves nothing, so these cases compare: a file of four
 * times the size takes about 4 times the processor time, and about 16 times when the work grows with the square. The limit
 * of 8 is twice the one and half the other. The work is done inside native string functions, so it cannot be counted.
 */

/** Processor seconds of this process: what other programs on the PC do meanwhile is not in it. */
function wp11kf_cpu(): float
{
    $used = getrusage();
    assert($used !== false);

    return $used['ru_utime.tv_sec'] + $used['ru_stime.tv_sec'] + ($used['ru_utime.tv_usec'] + $used['ru_stime.tv_usec']) / 1e6;
}

/**
 * How many times longer the count takes for $file(4 * $size) than for $file($size), best of three.
 *
 * @param  Closure(int): string  $file
 * @return array{float, int|string, int|string} the growth, and both answers
 */
function wp11kf_growth(Closure $file, int $size): array
{
    $best = $answer = [];
    foreach ([$size, 4 * $size] as $i => $of) {
        $pdf = $file($of);
        $best[$i] = INF;
        for ($try = 0; $try < 3; $try++) {
            $started = wp11kf_cpu();
            $answer[$i] = HostilePdf::count($pdf);
            $best[$i] = min($best[$i], wp11kf_cpu() - $started);
        }
        unset($pdf);
    }

    // Below 20 ms the clock says little, and nothing is slow: a square starts far above that at these sizes.
    return [$best[1] / max($best[0], 0.02), $answer[0], $answer[1]];
}

/** The rows "5 1 / offset 0 n", $times over: one object listed again and again. */
function wp11kf_listedAgain(HostilePdf $file, int $times): string
{
    return str_repeat("5 1\n".sprintf('%010d 00000 n ', $file->listed[5])."\n", $times);
}

it('takes about four times as long for a file of four times the size', function (Closure $file, int $size): void {
    [$growth, $small, $large] = wp11kf_growth($file, $size);

    expect($small)->toBe(1)
        ->and($large)->toBe(1)
        ->and($growth)->toBeLessThan(8.0);
})->with([
    'p01 one text of parentheses' => [fn (int $kb): string => HostilePdf::onePage()
        ->object(5, '('.str_repeat('()', 512 * $kb).')')->end(), 1024],
    'p01 the same, read twice for the word Encrypt' => [fn (int $kb): string => HostilePdf::onePage()
        ->object(5, '('.str_repeat('()', 512 * $kb).')')->object(6, '(Encrypt)')->end(), 1024],
    'one text of escapes' => [fn (int $kb): string => HostilePdf::onePage()
        ->object(5, '('.str_repeat('\\a', 512 * $kb).')')->end(), 1024],
    'one name' => [fn (int $kb): string => HostilePdf::onePage()
        ->object(5, '/'.str_repeat('a', 1024 * $kb))->end(), 1900],
    'one comment' => [fn (int $kb): string => HostilePdf::onePage()
        ->object(5, '%'.str_repeat('a', 1024 * $kb))->end(), 1900],
    'p02 streams that share one length object, listed as often' => [function (int $times): string {
        $file = HostilePdf::onePage()->object(5, '1');
        for ($n = 0; $n < $times; $n++) {
            $file->raw(($n + 100)." 0 obj<</Length 5 0 R/Subtype/XML>>stream\nx\nendstream endobj\n");
        }

        return $file->end(rows: wp11kf_listedAgain($file, $times));
    }, 500],
    'w03 one length object under as many generations as streams' => [function (int $times): string {
        $file = HostilePdf::onePage();
        [$rows, $streams] = ['', ''];
        for ($n = 0; $n < $times; $n++) {
            $rows .= "5 1\n".sprintf('%010d %05d n ', strlen($file->bytes), $n)."\n";
            $file->raw("5 {$n} obj 1 endobj\n");
            $streams .= ($n + 100)." 0 obj<</Length 5 {$n} R/Subtype/XML>>stream\nx\nendstream endobj\n";
        }

        return $file->raw($streams)->end(rows: $rows);
    }, 3000],
    'p03 trailer references to one object, listed as often' => [function (int $times): string {
        $file = HostilePdf::onePage()->object(5, '<< >>');

        return $file->end(implode('', array_map(fn (int $i): string => " /K{$i} 5 0 R", range(1, $times))), rows: wp11kf_listedAgain($file, 20 * $times));
    }, 500],
]);

it('gives one answer wherever a read cuts a token', function (string $token, ?string $answer): void {
    // Reads are 64 KB: the token starts so near the end of the first one that each of its bytes is once the last.
    $file = fn (int $fill): string => HostilePdf::onePage()->object(4, '%'.str_repeat('x', $fill)."\n<< /A {$token} /B 1 >>")->end();
    $at = (int) strpos($file(0), $token);
    $answers = [];
    for ($shift = 0; $shift <= strlen($token) + 1; $shift++) {
        $answers[] = HostilePdf::check($file(65536 - $at - $shift));
    }

    expect(array_values(array_unique($answers)))->toBe([$answer]);
})->with([
    'escapes at the edge' => ['(a\\\\\\)b\\(\\))', null],
    'nested parentheses' => ['(a(b)(c(d))e)', null],
    'a text that is longer than it looks' => ['(a\\) /JS (b) c)', null],
    'an active name after a text' => ['(a\\\\) /JS (b)', 'active_content'],
    'a hex text' => ['<41 42 43>', null],
    'a name' => ['/Java#53cript', 'active_content'],
    'a name that only begins like one' => ['/JavaScripts', null],
]);

it('charges xref rows by their width, so a predictor cannot buy hours with zeros', function (): void {
    // p08: 990,000 rows of 24 bytes, each byte decoded by the Paeth filter, pack into 23 KB.
    $rows = 990_000;
    $file = HostilePdf::onePage()->raw('%'.str_repeat('x', 2 * $rows + 1000)."\n");
    $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
    assert($deflate !== false);
    $data = '';
    for ($n = 0; $n < 99; $n++) {
        $data .= deflate_add($deflate, str_repeat("\x04".str_repeat("\0", 24), 10_000), ZLIB_NO_FLUSH);
    }
    $data .= deflate_add($deflate, '', ZLIB_FINISH);
    $file->object(80, "<< /Type /XRef /Size {$rows} /W [8 8 8] /Root 1 0 R /DecodeParms << /Predictor 15 /Columns 24 >> /Filter /FlateDecode /Length "
        .strlen($data)." >>\nstream\n{$data}\nendstream");
    $started = wp11kf_cpu();

    expect(HostilePdf::count($file->end()))->toBe('pdf_unreadable')
        ->and(wp11kf_cpu() - $started)->toBeLessThan(5.0);
});

it('reads at most 200 tokens of filter parameters in one stream', function (int $entries, int|string $answer): void {
    $pdf = HostilePdf::onePage()->object(5, HostilePdf::stream(HostilePdf::jpeg(), '/Width 8 /Height 8 /Filter /DCTDecode /DecodeParms ['.str_repeat('null ', $entries).']'))->end();

    expect(HostilePdf::count($pdf))->toBe($answer);
})->with([
    'at the cap' => [200, 1],
    'one past it' => [201, 'pdf_unreadable'],
    'p06 as many as a list may hold' => [9_900, 'pdf_unreadable'],
]);

describe('the objects of one object stream', function (): void {
    /** Runs the count and gives [answer, peak megabytes above the start]. */
    $measure = function (string $pdf): array {
        $stream = HostilePdf::open($pdf);
        unset($pdf);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            $answer = PdfActiveContent::pages($stream);
        } catch (FileRefused $refused) {
            $answer = $refused->reason;
        }

        return [$answer, (memory_get_peak_usage() - $before) / 1048576];
    };
    /** One page and an object stream of $count times $value; its header may lie about how many there are. */
    $packed = function (int $count, string $value, ?int $says = null): string {
        $header = '';
        for ($n = 0; $n < $count; $n++) {
            $header .= (100 + $n).' '.($n * strlen($value)).' ';
        }

        return HostilePdf::onePage()->object(70, HostilePdf::stream($header.str_repeat($value, $count),
            '/Type /ObjStm /N '.($says ?? $count).' /First '.strlen($header), deflate: true))->end();
    };

    it('are read up to 100,000, and one more is refused', function () use ($measure, $packed): void {
        [$answer, $megabytes] = $measure($packed(100_000, '<<>>'));
        expect($answer)->toBe(1)
            ->and($megabytes)->toBeLessThan(96.0)
            ->and($measure($packed(100_001, '<<>>'))[0])->toBe('pdf_unreadable');
    });

    it('p04 cost bounded memory, also when the header says there is one', function (string $value, ?int $says) use ($measure, $packed): void {
        [$answer, $megabytes] = $measure($packed(130_000, $value, $says));

        expect($answer)->toBe('pdf_unreadable')
            ->and($megabytes)->toBeLessThan(80.0);
    })->with([
        'nodes' => ['<</Kids[]>>', null],
        'catalogs' => ['<</Type/Catalog/Pages[1 1 1]>>', null],
        'catalogs, /N 1' => ['<</Type/Catalog/Pages[1 1 1]>>', 1],
    ]);
});
