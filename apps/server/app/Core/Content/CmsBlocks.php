<?php

declare(strict_types=1);

namespace App\Core\Content;

use Closure;
use Illuminate\Support\Str;

/**
 * Website content as structured blocks, never HTML (plan-WP-09 decision 39; BR-09: no embed, script, iframe, form or
 * tracking block exists). validate() takes the JSON list of blocks a page sends and answers its normal form, or throws
 * CmsBlockProblem naming the field and the reason. The closed set:
 *
 *   heading  {level: 2|3, text}            paragraph {spans}              list   {ordered: bool, items: [spans]}
 *   faq      {question, answer: spans}     callout   {tone: info|warning, spans}
 *   image    {fileId, alt, caption|null}   button    {label, href}        divider {}
 *   span     {text, marks?: [bold|italic], href?}
 *
 * Every text is 1 to 5,000 characters with no control character (an image's alt text and caption may be empty); at most
 * 200 blocks and 256 KB of JSON; every href goes through SafeHref and is stored rebuilt; an image names a picture only
 * when $isLiveImage says it is a live CMS original (the caller passes Admin's LiveCmsImage rule; with no rule, no image
 * passes). Fixed technical limits, not business values. The renderers print text as text nodes: XSS is impossible by
 * construction, not by filtering. Also reusable for other safe formatted text (plan-WP-09 Interfaces 11), unchanged.
 */
final class CmsBlocks
{
    public const int MAX_BLOCKS = 200;

    public const int MAX_TEXT = 5000;

    public const int MAX_BYTES = 262144;

    /** Block type => its keys besides `type`. */
    public const array TYPES = [
        'heading' => ['level', 'text'],
        'paragraph' => ['spans'],
        'list' => ['ordered', 'items'],
        'faq' => ['question', 'answer'],
        'callout' => ['tone', 'spans'],
        'image' => ['fileId', 'alt', 'caption'],
        'button' => ['label', 'href'],
        'divider' => [],
    ];

    public const array MARKS = ['bold', 'italic'];

    public const array TONES = ['info', 'warning'];

    private const array SPAN_KEYS = ['text', 'marks', 'href'];

    /**
     * @param  Closure(string): bool|null  $isLiveImage  whether a (lower-case uuid) file id is a live CMS original
     * @return list<array<string, mixed>> the normal form to store
     *
     * @throws CmsBlockProblem
     */
    public static function validate(mixed $blocks, ?Closure $isLiveImage = null): array
    {
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            throw new CmsBlockProblem('', 'not_list');
        }
        if (count($blocks) > self::MAX_BLOCKS) {
            throw new CmsBlockProblem('', 'too_many_blocks');
        }
        $json = json_encode($blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || strlen($json) > self::MAX_BYTES) {
            throw new CmsBlockProblem('', 'too_large');
        }

        $normal = [];
        foreach ($blocks as $i => $block) {
            $normal[] = self::block($block, (string) $i, $isLiveImage);
        }

        return $normal;
    }

    /**
     * The picture ids the blocks name, lower case, each once.
     *
     * @param  array<int, mixed>  $blocks
     * @return list<string>
     */
    public static function imageIds(array $blocks): array
    {
        $ids = [];
        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'image' && is_string($block['fileId'] ?? null)) {
                $ids[] = strtolower($block['fileId']);
            }
        }

        return array_values(array_unique($ids));
    }

    /** True when $text holds a control character (C0, DEL or C1) or is not UTF-8: plain text refuses both. */
    public static function hasControlCharacter(string $text): bool
    {
        return preg_match('/\p{Cc}/u', $text) !== 0;
    }

    /**
     * @return array<string, mixed>
     */
    private static function block(mixed $block, string $path, ?Closure $isLiveImage): array
    {
        if (! is_array($block) || array_is_list($block)) {
            throw new CmsBlockProblem($path, 'bad_value');
        }
        if (! array_key_exists('type', $block)) {
            throw new CmsBlockProblem("{$path}.type", 'required');
        }
        $type = $block['type'];
        if (! is_string($type) || ! array_key_exists($type, self::TYPES)) {
            throw new CmsBlockProblem("{$path}.type", 'unknown_type');
        }
        self::onlyKeys($block, ['type', ...self::TYPES[$type]], $path);

        return match ($type) {
            'heading' => [
                'type' => 'heading',
                'level' => self::level($block, $path),
                'text' => self::text($block, 'text', $path),
            ],
            'paragraph' => ['type' => 'paragraph', 'spans' => self::spans($block['spans'] ?? null, "{$path}.spans", array_key_exists('spans', $block))],
            'list' => [
                'type' => 'list',
                'ordered' => self::flag($block, 'ordered', $path),
                'items' => self::items($block, $path),
            ],
            'faq' => [
                'type' => 'faq',
                'question' => self::text($block, 'question', $path),
                'answer' => self::spans($block['answer'] ?? null, "{$path}.answer", array_key_exists('answer', $block)),
            ],
            'callout' => [
                'type' => 'callout',
                'tone' => self::choice($block, 'tone', self::TONES, $path),
                'spans' => self::spans($block['spans'] ?? null, "{$path}.spans", array_key_exists('spans', $block)),
            ],
            'image' => self::image($block, $path, $isLiveImage),
            'button' => [
                'type' => 'button',
                'label' => self::text($block, 'label', $path),
                'href' => self::href($block, $path, required: true),
            ],
            default => ['type' => 'divider'],
        };
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  list<string>  $allowed
     */
    private static function onlyKeys(array $value, array $allowed, string $path): void
    {
        foreach (array_keys($value) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new CmsBlockProblem(self::join($path, (string) $key), 'unknown_key');
            }
        }
    }

    /** @param array<array-key, mixed> $block */
    private static function level(array $block, string $path): int
    {
        if (! array_key_exists('level', $block)) {
            throw new CmsBlockProblem("{$path}.level", 'required');
        }
        if (! in_array($block['level'], [2, 3], true)) {
            throw new CmsBlockProblem("{$path}.level", 'bad_value');
        }

        return (int) $block['level'];
    }

    /** @param array<array-key, mixed> $block */
    private static function flag(array $block, string $key, string $path): bool
    {
        if (! array_key_exists($key, $block)) {
            throw new CmsBlockProblem("{$path}.{$key}", 'required');
        }
        if (! is_bool($block[$key])) {
            throw new CmsBlockProblem("{$path}.{$key}", 'bad_value');
        }

        return $block[$key];
    }

    /**
     * @param  array<array-key, mixed>  $block
     * @param  list<string>  $choices
     */
    private static function choice(array $block, string $key, array $choices, string $path): string
    {
        if (! array_key_exists($key, $block)) {
            throw new CmsBlockProblem("{$path}.{$key}", 'required');
        }
        if (! is_string($block[$key]) || ! in_array($block[$key], $choices, true)) {
            throw new CmsBlockProblem("{$path}.{$key}", 'bad_value');
        }

        return $block[$key];
    }

    /**
     * One text of a block: present, a string, 1 to MAX_TEXT characters (0 allowed when $optional), no control character.
     *
     * @param  array<array-key, mixed>  $block
     */
    private static function text(array $block, string $key, string $path, bool $optional = false): string
    {
        $field = self::join($path, $key);
        if (! array_key_exists($key, $block) || $block[$key] === null) {
            if ($optional) {
                return '';
            }
            throw new CmsBlockProblem($field, 'required');
        }

        return self::plain($block[$key], $field, $optional);
    }

    private static function plain(mixed $value, string $field, bool $optional): string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            throw new CmsBlockProblem($field, 'bad_value');
        }
        if ($value === '' && ! $optional) {
            throw new CmsBlockProblem($field, 'required');
        }
        if (mb_strlen($value) > self::MAX_TEXT) {
            throw new CmsBlockProblem($field, 'too_long');
        }
        if (self::hasControlCharacter($value)) {
            throw new CmsBlockProblem($field, 'control_character');
        }

        return $value;
    }

    /**
     * A list of at least one span.
     *
     * @return list<array<string, mixed>>
     */
    private static function spans(mixed $spans, string $path, bool $present): array
    {
        if (! $present || $spans === null || $spans === []) {
            throw new CmsBlockProblem($path, 'required');
        }
        if (! is_array($spans) || ! array_is_list($spans)) {
            throw new CmsBlockProblem($path, 'bad_value');
        }

        $normal = [];
        foreach ($spans as $i => $span) {
            $normal[] = self::span($span, "{$path}.{$i}");
        }

        return $normal;
    }

    /** @return array<string, mixed> */
    private static function span(mixed $span, string $path): array
    {
        if (! is_array($span) || array_is_list($span)) {
            throw new CmsBlockProblem($path, 'bad_value');
        }
        self::onlyKeys($span, self::SPAN_KEYS, $path);

        $normal = ['text' => self::text($span, 'text', $path)];
        $marks = self::marks($span['marks'] ?? null, "{$path}.marks");
        if ($marks !== []) {
            $normal['marks'] = $marks;
        }
        if (array_key_exists('href', $span) && $span['href'] !== null) {
            $normal['href'] = self::href($span, $path, required: false);
        }

        return $normal;
    }

    /** @return list<string> the marks in one order (bold before italic), each once */
    private static function marks(mixed $marks, string $path): array
    {
        if ($marks === null) {
            return [];
        }
        if (! is_array($marks) || ! array_is_list($marks)) {
            throw new CmsBlockProblem($path, 'bad_value');
        }
        foreach ($marks as $i => $mark) {
            if (! is_string($mark) || ! in_array($mark, self::MARKS, true)) {
                throw new CmsBlockProblem("{$path}.{$i}", 'bad_value');
            }
        }

        return array_values(array_intersect(self::MARKS, $marks));
    }

    /** @param array<array-key, mixed> $value */
    private static function href(array $value, string $path, bool $required): string
    {
        $field = self::join($path, 'href');
        if (! array_key_exists('href', $value) || $value['href'] === null) {
            if ($required) {
                throw new CmsBlockProblem($field, 'required');
            }
        }
        $rebuilt = is_string($value['href'] ?? null) ? SafeHref::rebuild($value['href']) : null;
        if ($rebuilt === null) {
            throw new CmsBlockProblem($field, 'bad_href');
        }

        return $rebuilt;
    }

    /**
     * @param  array<array-key, mixed>  $block
     * @return list<list<array<string, mixed>>>
     */
    private static function items(array $block, string $path): array
    {
        $items = $block['items'] ?? null;
        if ($items === null || $items === []) {
            throw new CmsBlockProblem("{$path}.items", 'required');
        }
        if (! is_array($items) || ! array_is_list($items)) {
            throw new CmsBlockProblem("{$path}.items", 'bad_value');
        }

        $normal = [];
        foreach ($items as $i => $item) {
            $normal[] = self::spans($item, "{$path}.items.{$i}", true);
        }

        return $normal;
    }

    /**
     * @param  array<array-key, mixed>  $block
     * @return array<string, mixed>
     */
    private static function image(array $block, string $path, ?Closure $isLiveImage): array
    {
        $fileId = $block['fileId'] ?? null;
        if (! array_key_exists('fileId', $block) || $fileId === null) {
            throw new CmsBlockProblem("{$path}.fileId", 'required');
        }
        if (! is_string($fileId) || ! Str::isUuid($fileId) || $isLiveImage === null || ! $isLiveImage(strtolower($fileId))) {
            throw new CmsBlockProblem("{$path}.fileId", 'image_not_live');
        }
        $caption = self::text($block, 'caption', $path, optional: true);

        return [
            'type' => 'image',
            'fileId' => strtolower($fileId),
            'alt' => self::text($block, 'alt', $path, optional: true),
            'caption' => $caption === '' ? null : $caption,
        ];
    }

    private static function join(string $path, string $key): string
    {
        return $path === '' ? $key : "{$path}.{$key}";
    }
}
