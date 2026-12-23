<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * How many pages a PDF has (plan-WP-11 decision 13), counted in PdfActiveContent's own pass: a file that check()
 * refuses is refused here with the same reason before anything is counted, and there is no second reader of PDF syntax
 * that could see the file differently.
 *
 * The number is a limit for the upload, not a promise of what every reader shows (plan-WP-11 R13).
 *
 * A hostile file may lie, so the number is the largest of three:
 *  - the objects that say /Type /Page, in the plain file and in object streams, wherever they are named from;
 *  - the pages the page tree reaches from the catalog (/Kids): a page object named forty times is forty pages to a
 *    reader, and an object with no /Type that hangs in the tree is a page too;
 *  - the largest /Count of a node of the tree, which some readers trust.
 *
 * Refused as pdf_unreadable, because it cannot be decided: a /Count that is not one plain whole number (the root must
 * have one); a node whose /Kids is not a direct list of references; a page tree that names one node twice (a loop, or a
 * bomb that doubles at every level), an object the file does not hold or one the xref lists in two places; a file with
 * no page; and a file that shows another page tree to a reader that rebuilds it from its objects, as the engine of Chrome
 * and Edge does when the last startxref is not near the end (PdfActiveContent::sameWhenRebuilt).
 *
 * Stricter than check() in one point: an /OpenAction is active content (Joy's answer D5) unless it only goes to a place
 * in the file (PdfTokens::opens(); FPDF and LaTeX write that). check() lets every open action through, as before.
 *
 * @phpstan-type PageFact int|array{bool, string|null, int|null}
 */
final class PdfPageCount
{
    /** What fact() says of an object that is a dictionary, but no page and no node of a tree. */
    public const int OTHER = 0;

    /** What fact() says of an object that says /Type /Page. */
    public const int PAGE = 1;

    /**
     * @param  resource  $stream  read from its current position to the end; the caller rewinds
     *
     * @throws FileRefused active_content, pdf_encrypted or pdf_unreadable
     */
    public static function of($stream): int
    {
        return PdfActiveContent::pages($stream);
    }

    /**
     * What one object's dictionary means for the count, small enough to keep for every object of the file: OTHER, PAGE,
     * or for a node of a page tree (it has /Kids, or says /Type /Pages) [says it is a page, its kids as packed object keys
     * or null when they cannot be followed, its /Count: null when missing, -1 when it is no plain whole number].
     *
     * @param  list<string>  $tokens
     * @return PageFact
     *
     * @throws FileRefused
     */
    public static function fact(array $tokens): int|array
    {
        if (! in_array('/Page', $tokens, true) && ! in_array('/Kids', $tokens, true) && ! in_array('/Pages', $tokens, true)) {
            return self::OTHER;
        }
        $entries = PdfTokens::entries($tokens);
        $isPage = ($entries['Type'] ?? null) === ['/Page'];
        if (! isset($entries['Kids']) && ($entries['Type'] ?? null) !== ['/Pages']) {
            return $isPage ? self::PAGE : self::OTHER;
        }
        $count = $entries['Count'] ?? null;

        // A page with kids is a page to one reader and a node to another: it is never followed.
        return [
            $isPage,
            $isPage || ! isset($entries['Kids']) ? null : self::kids($entries['Kids']),
            match (true) {
                $count === null => null,
                count($count) === 1 && ctype_digit($count[0]) => (int) $count[0],
                default => -1,
            },
        ];
    }

    /** @param PageFact $fact */
    public static function isPage(int|array $fact): bool
    {
        return is_array($fact) ? $fact[0] : $fact === self::PAGE;
    }

    /**
     * The objects a node names, as object keys (PdfTokens::objectKey).
     *
     * @param  PageFact  $fact
     * @return array<int, int>
     */
    public static function kidsOf(int|array $fact): array
    {
        $keys = is_array($fact) && $fact[1] !== null && $fact[1] !== '' ? unpack('J*', $fact[1]) : [];

        return $keys === false ? [] : array_map(intval(...), $keys);
    }

    /**
     * The number of pages.
     *
     * @param  int  $root  object key of the page tree's root
     * @param  array<int, PageFact>  $facts  object key => what a reader finds there; an object that is no dictionary,
     *                                       is not in the file or cannot be placed is not in the list
     * @param  int  $pageObjects  how many objects say /Type /Page
     *
     * @throws FileRefused
     */
    public static function total(int $root, array $facts, int $pageObjects): int
    {
        $tree = $facts[$root] ?? null;
        if (! is_array($tree) || $tree[2] === null) {
            throw FileRefused::pdfUnreadable('a page tree without a plain /Count and /Kids');
        }

        // Every node is followed once, so the walk is never longer than the file.
        [$reached, $claimed, $seen, $next] = [0, 0, [$root => true], [$root]];
        while ($next !== []) {
            $node = $facts[array_pop($next)];
            if (! is_array($node) || $node[1] === null) {
                throw FileRefused::pdfUnreadable('a page tree node whose /Kids is no direct list of references');
            }
            if ($node[2] === -1) {
                throw FileRefused::pdfUnreadable('a page tree node whose /Count is no plain whole number');
            }
            $claimed = max($claimed, $node[2] ?? 0);
            foreach (self::kidsOf($node) as $kid) {
                if (! isset($facts[$kid])) {
                    throw FileRefused::pdfUnreadable('a page tree that names an object this check can not place');
                }
                if (! is_array($facts[$kid])) {
                    $reached++;

                    continue;
                }
                if (isset($seen[$kid])) {
                    throw FileRefused::pdfUnreadable('a page tree that names one node twice');
                }
                $seen[$kid] = true;
                $next[] = $kid;
            }
        }

        $pages = max($pageObjects, $reached, $claimed);

        return $pages > 0 ? $pages : throw FileRefused::pdfUnreadable('a file with no page');
    }

    /**
     * "[ 3 0 R 4 0 R ]" as packed object keys, eight bytes each; null for anything else.
     *
     * @param  list<string>  $value
     */
    private static function kids(array $value): ?string
    {
        $last = count($value) - 1;
        if ($value[0] !== '[' || $value[$last] !== ']' || ($last - 1) % 3 !== 0) {
            return null;
        }
        $keys = '';
        for ($at = 1; $at < $last; $at += 3) {
            [$number, $generation, $word] = [$value[$at], $value[$at + 1], $value[$at + 2]];
            if ($word !== 'R' || ! ctype_digit($number) || ! ctype_digit($generation)
                || (int) $number > 0xFFFFFFFF || (int) $generation > 0xFFFF) {
                return null;
            }
            $keys .= pack('J', PdfTokens::objectKey((int) $number, (int) $generation));
        }

        return $keys;
    }
}
