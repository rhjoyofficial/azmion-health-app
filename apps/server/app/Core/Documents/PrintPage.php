<?php

declare(strict_types=1);

namespace App\Core\Documents;

use Dom\Comment;
use Dom\DocumentType;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\HTMLElement;
use Dom\Node;
use Dom\Text;
use InvalidArgumentException;

/**
 * One page of ours, ready to become a PDF, and how many sheets it must have. It names nothing outside of itself except our own fonts:
 * the PDF maker is a browser, and it answers 200 even when it has blocked an outside picture. So only what stands on the short lists
 * below may be in it; make it with a Blade view that prints every value with {{ }}.
 */
final readonly class PrintPage
{
    /** The fonts of the website, in resources/documents/fonts. A page names one as src:url("<name>"). */
    public const array FONTS = [
        'hind-siliguri-bengali-400.woff2', 'hind-siliguri-bengali-700.woff2', 'hind-siliguri-latin-400.woff2', 'hind-siliguri-latin-700.woff2',
        'inter-latin.woff2',
    ];

    private const array IN_HEAD = ['meta' => ['charset'], 'title' => [], 'style' => []];

    private const array IN_BODY = [
        'main' => [], 'header' => [], 'footer' => [], 'section' => [], 'div' => [], 'p' => [], 'span' => [], 'strong' => [], 'br' => [],
        'h1' => [], 'h2' => [], 'h3' => [], 'ul' => [], 'ol' => [], 'li' => [], 'dl' => [], 'dt' => [], 'dd' => [],
        'table' => [], 'caption' => [], 'thead' => [], 'tbody' => [], 'tfoot' => [], 'tr' => [], 'th' => ['scope', 'colspan'], 'td' => ['colspan'],
    ];

    private const array EVERYWHERE = ['class', 'lang'];

    /** Any way a style can name something to load; and the backslash, which can spell all of them in signs. */
    private const string LOADS_IN_CSS = '~\\\\|url|import|image|cross-fade|element|paint|src\s*\(|//~i';

    public function __construct(public string $html, public int $pages = 1)
    {
        if ($pages < 1) {
            throw new InvalidArgumentException('a page to print has at least one sheet');
        }
        if (trim($html) === '') {
            throw self::refused('it is empty');
        }
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        foreach ($document->childNodes as $node) {
            if ($node instanceof DocumentType) {
                continue;
            }
            self::check($node, ['html' => [], 'head' => [], 'body' => []]);
        }
    }

    public static function fontPath(string $font): string
    {
        return dirname(__DIR__, 3).'/resources/documents/fonts/'.$font;
    }

    /** @param array<string, list<string>> $allowed element => its own attributes */
    private static function check(Node $node, array $allowed): void
    {
        if ($node instanceof Text) {
            return;
        }
        if (! $node instanceof HTMLElement) {
            throw self::refused($node instanceof Element ? 'markup that is no HTML' : ($node instanceof Comment ? 'a comment' : 'something that is no text'));
        }
        $name = $node->localName;
        if (! array_key_exists($name, $allowed)) {
            throw self::refused("the element {$name}");
        }
        foreach ($node->attributes as $attribute) {
            if (! in_array($attribute->name, [...self::EVERYWHERE, ...$allowed[$name]], true)) {
                throw self::refused("an attribute of the element {$name}");
            }
        }
        if ($name === 'style') {
            self::checkStyle((string) $node->textContent);
        }
        $inside = match ($name) {
            'head' => self::IN_HEAD,
            'body' => self::IN_BODY,
            default => $allowed,
        };
        foreach ($node->childNodes as $child) {
            self::check($child, $inside);
        }
    }

    private static function checkStyle(string $css): void
    {
        $fonts = array_map(static fn (string $font): string => "url(\"{$font}\")", self::FONTS);
        if (preg_match(self::LOADS_IN_CSS, str_replace($fonts, '', $css)) === 1) {
            throw self::refused('a style that may load something');
        }
    }

    /** Never the text of the page: it may hold what a person typed. */
    private static function refused(string $what): InvalidArgumentException
    {
        return new InvalidArgumentException("a page to print may not hold {$what}");
    }
}
