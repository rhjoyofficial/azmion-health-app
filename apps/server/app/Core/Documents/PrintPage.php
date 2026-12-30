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
 * One page of ours, ready to become a PDF, and how many sheets it must have; a paper whose length nobody knows before says how many it may
 * have at most. It names nothing outside of itself except our own fonts:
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

    /**
     * Shapes drawn on the page itself: element => its attributes and what each may say. Nothing here can name something to load, take a text or
     * move: no `use`, no `image`, no `style`, no `href`, and a colour is black, the colour of the text, or none.
     */
    private const array SHAPES = [
        'svg' => ['viewBox' => '/\A0 0 [0-9]{1,4} [0-9]{1,4}\z/', 'xmlns' => '~\Ahttp://www\.w3\.org/2000/svg\z~', ...self::DRAWN],
        'path' => ['d' => '/\A[MmLlHhVvCcSsQqTtAaZz0-9 .-]{1,60000}\z/', ...self::DRAWN],
        'circle' => ['cx' => self::NUMBER, 'cy' => self::NUMBER, 'r' => self::NUMBER, ...self::DRAWN],
        'rect' => ['x' => self::NUMBER, 'y' => self::NUMBER, 'width' => self::NUMBER, 'height' => self::NUMBER, ...self::DRAWN],
    ];

    private const array DRAWN = [
        'class' => '/\A[a-z0-9 -]{1,60}\z/', 'fill' => self::COLOUR, 'stroke' => self::COLOUR, 'stroke-width' => self::NUMBER,
        'stroke-linecap' => '/\Around\z/', 'stroke-linejoin' => '/\Around\z/',
    ];

    private const string NUMBER = '/\A[0-9]{1,4}(\.[0-9]{1,3})?\z/';

    private const string COLOUR = '/\A(none|currentColor|#000)\z/';

    /** Any way a style can name something to load; and the backslash, which can spell all of them in signs. */
    private const string LOADS_IN_CSS = '~\\\\|url|import|image|cross-fade|element|paint|src\s*\(|//~i';

    /** @param  int|null  $atMost  so many sheets it may have; null: exactly $pages */
    public function __construct(public string $html, public int $pages = 1, public ?int $atMost = null)
    {
        if ($pages < 1 || ($atMost !== null && $atMost < $pages)) {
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

    public function mayHave(int $sheets): bool
    {
        return $sheets >= $this->pages && $sheets <= ($this->atMost ?? $this->pages);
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
        if ($node instanceof Element && $node->localName === 'svg' && array_key_exists('p', $allowed)) {
            self::checkShape($node);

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

    private static function checkShape(Element $shape): void
    {
        $may = self::SHAPES[$shape->localName] ?? throw self::refused('a drawing with something else than shapes in it');
        foreach ($shape->attributes as $attribute) {
            if (! array_key_exists($attribute->name, $may) || preg_match($may[$attribute->name], $attribute->value) !== 1) {
                throw self::refused("an attribute of a drawn {$shape->localName}");
            }
        }
        foreach ($shape->childNodes as $child) {
            if ($child instanceof Element && $child->localName !== 'svg') {
                self::checkShape($child);
            } elseif (! $child instanceof Text || trim((string) $child->textContent) !== '') {
                throw self::refused('a drawing with something else than shapes in it');
            }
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
