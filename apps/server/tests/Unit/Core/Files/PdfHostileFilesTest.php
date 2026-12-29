<?php

declare(strict_types=1);

use App\Core\Files\PdfTokens;
use Tests\Support\HostilePdf;

/*
 * The hostile files of review RW11-1KA and what the page count and the active content check answer (plan-WP-11, "Lead
 * decisions after round 1", R7). The rule: what they cannot decide they refuse. The number in the name of a file is its
 * number in the review; the others were found while the findings were fixed. Every file is written here, none is stored.
 */

const WP11KF_OTHER_CATALOG = '<< /Type /Catalog /Pages 81 0 R >>';

/** One page, and beside it catalog 80 with a tree of 40 pages that do not say they are pages. */
function wp11kf_twoCatalogs(bool $listed): HostilePdf
{
    return HostilePdf::onePage()->object(80, WP11KF_OTHER_CATALOG, $listed)->object(81, HostilePdf::fortyPages(), $listed)->pages(listed: $listed);
}

/** One page, and a second object 2 no xref lists, with 40 pages; $header is a sprintf pattern of the object number. */
function wp11kf_hiddenTree(string $page = HostilePdf::UNTYPED_PAGE, ?string $header = null): HostilePdf
{
    return HostilePdf::onePage()
        ->object(2, HostilePdf::fortyPages(), listed: false, header: $header === null ? null : sprintf($header, 2))
        ->pages($page, header: $header);
}

describe('a reader that rebuilds the file shows the same page tree, or the file is refused', function (): void {
    it('refuses it in the count, and check() answers as before', function (string $pdf): void {
        expect(HostilePdf::count($pdf))->toBe('pdf_unreadable')
            ->and(HostilePdf::check($pdf))->toBeNull();
    })->with([
        'u01 a second page tree no xref lists' => fn (): string => wp11kf_hiddenTree()->end(),
        'u02 the same, startxref out of reach' => fn (): string => wp11kf_hiddenTree()->end(after: str_repeat(' ', 6000)."\n"),
        'u03 the same, behind a comment' => fn (): string => wp11kf_hiddenTree()->end(after: HostilePdf::padding()),
        'u04 headers written 2.0 0 obj' => fn (): string => HostilePdf::onePage()
            ->object(2, HostilePdf::fortyPages(), false, '2.0 0 obj')->pages(HostilePdf::PAGE, header: '%d.0 0 obj')->end(after: HostilePdf::padding()),
        'u05 headers written +2 0 obj' => fn (): string => wp11kf_hiddenTree(HostilePdf::PAGE, '+%d 0 obj')->end(after: HostilePdf::padding()),
        'u06 the second tree holds real pages' => fn (): string => wp11kf_hiddenTree(HostilePdf::PAGE)->end(after: HostilePdf::padding()),
        'u09 the second tree in an object stream no xref lists' => fn (): string => HostilePdf::onePage()
            ->object(70, HostilePdf::objectStream([2 => HostilePdf::fortyPages()] + array_fill(10, 40, HostilePdf::UNTYPED_PAGE)), listed: false)
            ->end(after: HostilePdf::padding()),
        'u15 a /Size too small' => fn (): string => wp11kf_hiddenTree()->end(size: 2),
        'u16 a second catalog no xref lists' => fn (): string => HostilePdf::onePage()
            ->object(1, WP11KF_OTHER_CATALOG, listed: false)->object(81, HostilePdf::fortyPages(), listed: false)->pages()->end(after: HostilePdf::padding()),
        'a header glued to its keyword' => fn (): string => wp11kf_hiddenTree(header: '%d 0obj')->end(after: HostilePdf::padding()),
        'a header followed by a byte only some readers take for space' => fn (): string => wp11kf_hiddenTree(header: "%d 0 obj\x0B")->end(after: HostilePdf::padding()),
        'the same inside a dictionary' => fn (): string => HostilePdf::onePage()
            ->object(4, "<< /A\n2 0 obj\xA0\n>>")->end(after: HostilePdf::padding()),
    ]);

    it('refuses a dictionary outside the newest xref section that names another catalog, wherever it stands', function (string $pdf): void {
        expect(HostilePdf::count($pdf))->toBe('pdf_unreadable')
            ->and(HostilePdf::check($pdf))->toBeNull();
    })->with([
        'u17 a trailer after the end' => fn (): string => wp11kf_twoCatalogs(true)
            ->end(after: "trailer\n<< /Size 90 /Root 80 0 R >>\n".HostilePdf::padding()),
        'u18 a trailer before the xref' => fn (): string => wp11kf_twoCatalogs(true)
            ->raw("trailer\n<< /Size 90 /Root 80 0 R >>\n")->end(after: HostilePdf::padding()),
        'u19 a trailer after the end, its catalog not listed' => fn (): string => wp11kf_twoCatalogs(false)
            ->end(after: "trailer\n<< /Size 90 /Root 80 0 R >>\n".HostilePdf::padding()),
        'an xref stream nobody points at' => fn (): string => wp11kf_twoCatalogs(true)
            ->object(82, HostilePdf::xrefStream([3 => [0, 0, 0]], '80 0 R'))->end(after: HostilePdf::padding()),
        'an object that only says /Type /XRef' => fn (): string => wp11kf_twoCatalogs(true)
            ->object(82, '<< /Type /XRef /Size 90 /Root 80 0 R >>')->end(after: HostilePdf::padding()),
        'a dictionary that stands alone after the end' => fn (): string => wp11kf_twoCatalogs(true)
            ->end(after: "<< /Size 90 /Root 80 0 R >>\n".HostilePdf::padding()),
        'the older section of the chain stands last' => function (): string {
            $file = wp11kf_twoCatalogs(true);
            $rows = '';
            foreach ($file->listed as $number => $offset) {
                $rows .= "{$number} 1\n".sprintf('%010d 00000 n ', $offset)."\n";
            }
            $newest = strlen($file->bytes);
            $table = "xref\n{$rows}trailer\n<< /Size 90 /Root 1 0 R /Prev ";
            $older = $newest + strlen($table) + 14;
            $file->raw($table.sprintf('%010d', $older)." >>\nxref\n{$rows}trailer\n<< /Size 90 /Root 80 0 R >>\n");

            return $file->bytes."startxref\n{$newest}\n%%EOF\n".HostilePdf::padding();
        },
    ]);

    it('refuses an earlier version of the page tree with another generation number, which some readers prefer', function (string $pdf): void {
        expect(HostilePdf::count($pdf))->toBe('pdf_unreadable')
            ->and(HostilePdf::check($pdf))->toBeNull();
    })->with([
        'with another generation number' => fn (): string => (new HostilePdf)
            ->object(1, HostilePdf::CATALOG)->object(2, HostilePdf::fortyPages(), false, '2 5 obj')
            ->object(2, HostilePdf::ONE_PAGE)->object(3, HostilePdf::PAGE)->pages(listed: true)->end(after: HostilePdf::padding()),
    ]);

    it('keeps an earlier version no reader prefers, as an honest later save leaves it', function (string $pdf, int $pages): void {
        expect(HostilePdf::count($pdf))->toBe($pages)
            ->and(HostilePdf::check($pdf))->toBeNull();
    })->with([
        'in an object stream, the later one plain' => function (): array {
            $file = (new HostilePdf)->object(1, HostilePdf::CATALOG)->object(3, HostilePdf::PAGE)->pages(listed: true)
                ->object(70, HostilePdf::objectStream([2 => HostilePdf::fortyPages()]));

            return [$file->object(2, HostilePdf::ONE_PAGE)->endWithStream([], HostilePdf::padding()), 1];
        },
        'in an object stream with a higher number' => fn (): array => [(new HostilePdf)
            ->object(1, HostilePdf::CATALOG)->object(3, HostilePdf::PAGE)->pages(listed: true)
            ->object(71, HostilePdf::objectStream([2 => HostilePdf::fortyPages()]))
            ->object(70, HostilePdf::objectStream([2 => HostilePdf::ONE_PAGE]))
            ->endWithStream([2 => [2, 70, 0]], HostilePdf::padding()), 1],
        'a page written anew after an object stream' => fn (): array => [(new HostilePdf)
            ->object(1, HostilePdf::CATALOG)
            ->object(70, HostilePdf::objectStream([2 => HostilePdf::ONE_PAGE, 3 => HostilePdf::PAGE]))
            ->object(3, '<< /Type /Page /Parent 2 0 R /Rotate 90 >>')
            ->endWithStream([2 => [2, 70, 0]]), 1],
        'an object of another kind written twice' => fn (): array => [HostilePdf::onePage()->object(5, '(old)')->object(5, '(new)', listed: false)->end(), 1],
        'a trailer that names the same catalog once more' => fn (): array => [HostilePdf::onePage()->end(after: "trailer\n<< /Root 1 0 R >>\n"), 1],
    ]);

    it('still finds active content in an object no xref lists', function (): void {
        $pdf = HostilePdf::onePage()->object(9, '<< /S /JavaScript /JS (app.alert) >>', listed: false)->end(after: HostilePdf::padding());

        expect(HostilePdf::count($pdf))->toBe('active_content')
            ->and(HostilePdf::check($pdf))->toBe('active_content');
    });
});

it('counts or refuses the other files of the review', function (string $pdf, int|string $answer): void {
    expect(HostilePdf::count($pdf))->toBe($answer);
})->with([
    'u00 one page' => fn (): array => [HostilePdf::onePage()->end(), 1],
    'c01 cut short' => fn (): array => [substr(HostilePdf::onePage()->end(), 0, -60), 'pdf_unreadable'],
    'c02 saved again with a page less: the page objects count' => fn (): array => [(new HostilePdf)
        ->object(1, HostilePdf::CATALOG)->object(2, '<< /Type /Pages /Kids [3 0 R 4 0 R 5 0 R] /Count 3 >>')
        ->object(3, HostilePdf::PAGE)->object(4, HostilePdf::PAGE)->object(5, HostilePdf::PAGE)
        ->object(2, '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>')->end(), 3],
    'u07 an inner /Count larger than all else' => fn (): array => [(new HostilePdf)
        ->object(1, HostilePdf::CATALOG)->object(2, '<< /Type /Pages /Kids [4 0 R] /Count 0 >>')
        ->object(3, HostilePdf::PAGE)->object(4, '<< /Type /Pages /Parent 2 0 R /Kids [3 0 R] /Count 40 >>')->end(), 40],
    'an inner /Count that is no plain whole number' => fn (): array => [(new HostilePdf)
        ->object(1, HostilePdf::CATALOG)->object(2, '<< /Type /Pages /Kids [4 0 R] /Count 1 >>')->object(5, '40')
        ->object(3, HostilePdf::PAGE)->object(4, '<< /Type /Pages /Parent 2 0 R /Kids [3 0 R] /Count 5 0 R >>')->end(), 'pdf_unreadable'],
    'u08 a hybrid file whose table calls the catalog free' => function (): array {
        $file = wp11kf_hiddenTree();
        $at = strlen($file->bytes);
        $file->object(60, HostilePdf::xrefStream([1 => [1, $file->listed[1], 0]]), listed: false);

        return [$file->end(" /XRefStm {$at}", free: [1]), 'pdf_unreadable'];
    },
    'u10 a node with a /Count of 40 and no /Kids' => fn (): array => [(new HostilePdf)
        ->object(1, HostilePdf::CATALOG)->object(2, HostilePdf::ONE_PAGE)->object(3, '<< /Type /Pages /Parent 2 0 R /Count 40 >>')->end(), 'pdf_unreadable'],
    'u11 comments between the tokens' => fn (): array => [(new HostilePdf)
        ->object(1, "<</Type%c\r/Catalog/Pages 2%x\n0\x00\x0CR>>")
        ->object(2, "<</Type/Pages/Kids[%(((\n".implode(' ', array_map(fn (int $n): string => "{$n}%z\r0 R", range(10, 49))).']/Count 1>>')
        ->pages(listed: true)->end(), 40],
    'u12 /Kids given twice' => fn (): array => [(new HostilePdf)
        ->object(1, HostilePdf::CATALOG)->object(2, str_replace('/Count 40', '/Count 1 /Kids [10 0 R]', HostilePdf::fortyPages()))
        ->pages(listed: true)->end(), 'pdf_unreadable'],
    'u13 pages that do not say so, /Count 1' => fn (): array => [(new HostilePdf)
        ->object(1, HostilePdf::CATALOG)->object(2, str_replace('/Count 40', '/Count 1', HostilePdf::fortyPages()))->pages(listed: true)->end(), 40],
    'u14 the same with a /Size too small' => fn (): array => [(new HostilePdf)
        ->object(1, HostilePdf::CATALOG)->object(2, str_replace('/Count 40', '/Count 1', HostilePdf::fortyPages()))->pages(listed: true)->end(size: 3), 40],
]);

describe('where a reader finds an object, and what it follows', function (): void {
    it('takes the newest section: a later save hangs 40 pages in the tree that do not say they are pages', function (): void {
        $first = HostilePdf::onePage()->end();
        preg_match('/startxref\n(\d+)\n/', $first, $match);
        $update = (new HostilePdf)->raw(substr($first, 9));
        $update->object(2, str_replace('/Count 40', '/Count 1', HostilePdf::fortyPages()))->pages(listed: true);

        expect(HostilePdf::count($update->end(" /Prev {$match[1]}")))->toBe(40);
    });

    it('takes an object in use before a free one: a hybrid file calls free in its table what its /XRefStm lists', function (): void {
        $file = (new HostilePdf)->object(1, HostilePdf::CATALOG)
            ->object(70, HostilePdf::objectStream([2 => '<< /Type /Pages /Kids [3 0 R 3 0 R] /Count 1 >>', 3 => '<< /Parent 2 0 R >>']));
        $at = strlen($file->bytes);
        $file->object(60, HostilePdf::xrefStream([2 => [2, 70, 0], 3 => [2, 70, 1]]));
        [$file->listed[2], $file->listed[3]] = [0, 0];

        expect(HostilePdf::count($file->end(" /XRefStm {$at}", free: [2, 3])))->toBe(2);
    });

    it('never follows a page that has /Kids: a page to one reader, a node to another', function (): void {
        $file = (new HostilePdf)->object(1, HostilePdf::CATALOG)->object(2, HostilePdf::ONE_PAGE)
            ->object(3, str_replace('/Type /Pages', '/Type /Page', HostilePdf::fortyPages()))->pages(listed: true);

        expect(HostilePdf::count($file->end()))->toBe('pdf_unreadable');
    });
});

/** One page and a stream with no filter and no type, as Office writes a font's /CIDToGIDMap. */
function wp11kf_glyphs(string $data): string
{
    return HostilePdf::onePage()->object(6, '<< /Type /Font /Subtype /CIDFontType2 /CIDToGIDMap 7 0 R >>')->object(7, HostilePdf::stream($data))->end();
}

/** Glyph numbers as a /CIDToGIDMap holds them. */
function wp11kf_glyphMap(int ...$glyphs): string
{
    return pack('n*', ...$glyphs);
}

/** @return list<string> every spelling of a name a reader takes for it: plain, one escape at each end, all escapes */
function wp11kf_spellings(string $name): array
{
    $escape = fn (string $bytes): string => implode('', array_map(fn (string $byte): string => '#'.bin2hex($byte), str_split($bytes)));

    return [$name, $escape($name[0]).substr($name, 1), substr($name, 0, -1).strtoupper($escape(substr($name, -1))), $escape($name)];
}

describe('a stream with no filter and no type that is no page content', function (): void {
    it('is no refusal by itself: a list of glyph numbers', function (string $data): void {
        $pdf = wp11kf_glyphs($data);

        expect(HostilePdf::check($pdf))->toBeNull()
            ->and(HostilePdf::count($pdf))->toBe(1);
    })->with([
        'a capital E, 0x28 is "("' => fn (): string => wp11kf_glyphMap(0, 0x24, 0x28, 0x3C),
        'a hex text that never ends' => fn (): string => wp11kf_glyphMap(0x24, 0x3C, 0x24),
        'an inline image that never ends' => fn (): string => ' ID '.wp11kf_glyphMap(0x24, 0x25),
        'every glyph a font can have' => fn (): string => wp11kf_glyphMap(...range(0, 65535)),
        'words that only begin like an active name' => fn (): string => '( /JSON /AAA /Launches /OpenActions /J#53x /#4',
    ]);

    it('is refused for an active name after the broken point, however it is spelled', function (string $name): void {
        foreach (wp11kf_spellings($name) as $spelling) {
            foreach (["/{$spelling} 5 0 R", "/{$spelling}", "\x01/{$spelling}/x"] as $tail) {
                $pdf = wp11kf_glyphs(wp11kf_glyphMap(0, 0x24, 0x28, 0x3C).$tail);
                expect([$spelling, HostilePdf::check($pdf), HostilePdf::count($pdf)])->toBe([$spelling, 'active_content', 'active_content']);
            }
        }
    })->with([...PdfTokens::ACTIVE_NAMES, 'OpenAction']);

    it('is refused for an active name whatever broke the content, also when the name stands before it', function (string $data): void {
        expect(HostilePdf::check(wp11kf_glyphs($data)))->toBe('active_content');
    })->with([
        'before the broken point' => '/JS (never closed',
        'after a hex text that never ends' => "\x00< /JS ",
        'after an inline image that never ends' => ' ID /JS ',
        'after nesting past the cap' => fn (): string => str_repeat('[', 70).' /JS ',
        'after a list past the cap' => fn (): string => '['.str_repeat('1 ', 10_001).' /JS ',
        'far behind, across a read' => fn (): string => '('.str_repeat('x', 70_000).'/J#53',
    ]);

    it('stays refused for what cannot be judged there', function (string $data): void {
        expect(HostilePdf::check(wp11kf_glyphs($data)))->toBe('pdf_unreadable');
    })->with([
        'a link after the broken point' => '( /URI (javascript:x) ',
        'a link base after the broken point' => '( /#42ase ',
        'an encryption after the broken point' => '( /Encrypt 5 0 R',
        'a link that is no text' => '<< /URI 5 0 R >>',
        'more tokens than a file may hold' => fn (): string => str_repeat('1 ', 2_000_001),
        'object syntax in its bytes' => '( 9 0 obj << >> endobj',
        'a stream inside it' => "<< /A 1 >> stream\nx",
    ]);

    it('does not soften an object stream: broken there is refused', function (string $content): void {
        $pdf = HostilePdf::onePage()->object(4, HostilePdf::stream($content, '/Type /ObjStm /N 1 /First 4'))->end();

        expect(HostilePdf::check($pdf))->toBe('pdf_unreadable');
    })->with(['a text' => '5 0 (never closed', 'a hex text' => '5 0 <3C3C', 'nesting' => fn (): string => '5 0 '.str_repeat('[', 70).str_repeat(']', 70)]);
});
