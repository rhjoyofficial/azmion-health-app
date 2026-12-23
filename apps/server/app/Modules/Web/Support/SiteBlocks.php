<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use App\Core\Content\CmsBlocks;
use App\Core\Content\SafeHref;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Modules\Admin\Actions\CmsImageCopies;

/**
 * The stored blocks of a CMS text as the website sends them (SiteBlock in types/site-pages.d.ts; plan-WP-10 decisions 31, 32
 * and 40).
 *
 * - Each block is built key by key, never passed through: an unknown key of a stored block would be published with it.
 * - Every link goes through SafeHref::rebuild() again. A link into a place that is not for visitors (STAFF_AREAS) is sent
 *   without its address, and a button that leads there is not sent.
 * - A picture that was taken back sends an empty alt and no caption (`missing: gone`): what it showed goes with it. The
 *   stored file id is never a key.
 * - In low data the smallest copy, or the original of a picture without copies, and only when it is at most
 *   low_data.image_max_kb (`missing: low_data`).
 *
 * All pictures of one page are looked up in ONE query: a page with several texts asks copies() once and gives the answer to
 * build(), picture() and largest().
 *
 * @phpstan-type Copies array<string, list<array{width: int, bytes: int}>>
 * @phpstan-type Picture array{url: string, copies: list<array{url: string, width: int}>}
 */
final class SiteBlocks
{
    /** First path parts a visitor is never sent to: the admin panel, the API and the tools of the developers. */
    private const array STAFF_AREAS = ['admin', 'api', 'dev', 'horizon'];

    /** @var array<string, int> file id => bytes of the originals looked up so far */
    private array $originals = [];

    public function __construct(
        private readonly CmsImageCopies $images,
        private readonly SettingsService $settings,
    ) {}

    /**
     * The live pictures of these texts with their small copies, in one query (none when there is no picture).
     *
     * @param  list<array<string, mixed>>  ...$texts  the blocks of each text
     * @return Copies
     */
    public function copies(array ...$texts): array
    {
        return $this->images->forFiles(array_merge(...array_map(CmsBlocks::imageIds(...), array_values($texts))));
    }

    /**
     * The same for pictures known by their file ids.
     *
     * @param  list<string|null>  $fileIds
     * @return Copies
     */
    public function copiesOf(array $fileIds): array
    {
        return $this->images->forFiles(array_values(array_filter($fileIds, is_string(...))));
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  Copies|null  $copies  from copies(); null: looked up here
     * @return list<array<string, mixed>>
     */
    public function build(array $blocks, bool $lowData, ?array $copies = null): array
    {
        $copies ??= $this->copies($blocks);

        $sent = [];
        foreach ($blocks as $block) {
            $built = match ($block['type'] ?? null) {
                'heading' => ['type' => 'heading', 'level' => ($block['level'] ?? null) === 3 ? 3 : 2, 'text' => self::text($block, 'text')],
                'paragraph' => ['type' => 'paragraph', 'spans' => self::spans($block['spans'] ?? null)],
                'list' => [
                    'type' => 'list',
                    'ordered' => ($block['ordered'] ?? null) === true,
                    'items' => array_map(self::spans(...), array_values(is_array($block['items'] ?? null) ? $block['items'] : [])),
                ],
                'faq' => ['type' => 'faq', ...self::question($block)],
                'callout' => [
                    'type' => 'callout',
                    'tone' => ($block['tone'] ?? null) === 'warning' ? 'warning' : 'info',
                    'spans' => self::spans($block['spans'] ?? null),
                ],
                'image' => $this->image($block, $lowData, $copies),
                'button' => self::button($block),
                'divider' => ['type' => 'divider'],
                default => null,
            };
            if ($built !== null) {
                $sent[] = $built;
            }
        }

        return $sent;
    }

    /**
     * One picture outside a text (SitePicture): the hero of the home page, the picture of a post in the list. Null when
     * it was taken back or is too large for low data.
     *
     * @param  Copies|null  $copies  from copies() or copiesOf(); null: looked up here
     * @return Picture|null
     */
    public function picture(string $fileId, bool $lowData, ?array $copies = null): ?array
    {
        $id = strtolower($fileId);
        $copies ??= $this->copiesOf([$id]);
        if (! array_key_exists($id, $copies)) {
            return null;
        }
        $own = $copies[$id];

        if ($lowData) {
            // A picture narrower than every copy has none: then the original counts.
            $smallest = $own[0] ?? ['width' => null, 'bytes' => $this->originalBytes($id, $copies)];

            return $smallest['bytes'] <= $this->settings->int('low_data.image_max_kb') * 1024
                ? ['url' => self::address($id, $smallest['width']), 'copies' => []]
                : null;
        }

        return [
            'url' => self::largest($id, $copies) ?? self::address($id),
            'copies' => array_map(fn (array $copy): array => ['url' => self::address($id, $copy['width']), 'width' => $copy['width']], $own),
        ];
    }

    /**
     * The path of the largest copy of a live picture (the original when it has none), for the link preview in the head. It
     * is the same for every reader, whatever this one's data saving says. Null when there is no picture to show.
     *
     * @param  Copies  $copies
     */
    public static function largest(?string $fileId, array $copies): ?string
    {
        $id = strtolower((string) $fileId);
        if (! array_key_exists($id, $copies)) {
            return null;
        }
        $own = $copies[$id];

        return self::address($id, $own === [] ? null : $own[count($own) - 1]['width']);
    }

    /**
     * The first picture of a text, live or not: its file id and its alt text.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return array{fileId: string, alt: string}|null
     */
    public static function firstImage(array $blocks): ?array
    {
        foreach ($blocks as $block) {
            if (($block['type'] ?? null) === 'image' && is_string($block['fileId'] ?? null)) {
                return ['fileId' => strtolower($block['fileId']), 'alt' => self::text($block, 'alt')];
            }
        }

        return null;
    }

    /**
     * The questions of a FAQ entry (SiteQuestion), in order.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array{question: string, answer: list<array<string, mixed>>}>
     */
    public static function questions(array $blocks): array
    {
        return array_values(array_map(self::question(...), array_filter($blocks, fn (array $block): bool => ($block['type'] ?? null) === 'faq')));
    }

    /**
     * The first $most points of the first list of a text, as plain words.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<string>
     */
    public static function firstList(array $blocks, int $most): array
    {
        foreach ($blocks as $block) {
            if (($block['type'] ?? null) === 'list' && is_array($block['items'] ?? null)) {
                return array_map(
                    fn (mixed $item): string => implode('', array_column(self::spans($item), 'text')),
                    array_slice(array_values($block['items']), 0, $most),
                );
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  Copies  $copies
     * @return array<string, mixed>
     */
    private function image(array $block, bool $lowData, array $copies): array
    {
        $id = strtolower(self::text($block, 'fileId'));
        $picture = $this->picture($id, $lowData, $copies);
        $gone = ! array_key_exists($id, $copies);
        $caption = self::text($block, 'caption');

        return [
            'type' => 'image',
            'url' => $picture['url'] ?? null,
            // The size of the original is not stored (files.width_px and files.height_px do not exist yet); it is never
            // read from the file at a page view.
            'width' => null,
            'height' => null,
            'copies' => $picture['copies'] ?? [],
            'alt' => $gone ? '' : self::text($block, 'alt'),
            'caption' => $gone || $caption === '' ? null : $caption,
            'missing' => match (true) {
                $gone => 'gone',
                $picture === null => 'low_data',
                default => null,
            },
        ];
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array{type: string, label: string, href: string}|null
     */
    private static function button(array $block): ?array
    {
        $href = self::link($block['href'] ?? null);

        return $href === null ? null : ['type' => 'button', 'label' => self::text($block, 'label'), 'href' => $href];
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array{question: string, answer: list<array<string, mixed>>}
     */
    private static function question(array $block): array
    {
        return ['question' => self::text($block, 'question'), 'answer' => self::spans($block['answer'] ?? null)];
    }

    /** @return list<array{text: string, marks?: list<string>, href?: string}> */
    private static function spans(mixed $spans): array
    {
        $sent = [];
        foreach (is_array($spans) ? $spans : [] as $span) {
            if (! is_array($span)) {
                continue;
            }
            $marks = array_values(array_intersect(CmsBlocks::MARKS, is_array($span['marks'] ?? null) ? $span['marks'] : []));
            $href = self::link($span['href'] ?? null);
            $sent[] = [
                'text' => is_string($span['text'] ?? null) ? $span['text'] : '',
                ...($marks === [] ? [] : ['marks' => $marks]),
                ...($href === null ? [] : ['href' => $href]),
            ];
        }

        return $sent;
    }

    /** The address a visitor may follow, or null. */
    private static function link(mixed $href): ?string
    {
        $safe = is_string($href) ? SafeHref::rebuild($href) : null;

        return $safe === null || self::leadsToStaff($safe) ? null : $safe;
    }

    /**
     * Does this rebuilt link lead into STAFF_AREAS of this very site? The path is read the way a browser and the router read
     * it: escapes undone, "." and ".." walked, empty parts skipped.
     */
    private static function leadsToStaff(string $href): bool
    {
        if (! str_starts_with($href, '/')) {
            $host = parse_url($href, PHP_URL_HOST);
            if (! is_string($host) || strtolower($host) !== strtolower((string) parse_url(PublicUrl::base(), PHP_URL_HOST))) {
                return false;
            }
        }

        $parts = [];
        foreach (explode('/', rawurldecode((string) parse_url($href, PHP_URL_PATH))) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.' && strtolower($part) !== 'index.php') {
                $parts[] = strtolower($part);
            }
        }

        return in_array($parts[0] ?? '', self::STAFF_AREAS, true);
    }

    /**
     * The size of a stored original. The first picture that asks reads the sizes of every picture without a copy among
     * these, in one query: a page in low data makes at most one read more.
     *
     * @param  Copies  $copies
     */
    private function originalBytes(string $id, array $copies): int
    {
        if (! array_key_exists($id, $this->originals)) {
            $plain = array_keys(array_filter($copies, fn (array $own): bool => $own === []));
            foreach (StoredFile::query()->whereKey($plain)->whereNull('deleted_at')->get(['id', 'size_bytes']) as $file) {
                $this->originals[$file->id] = $file->size_bytes;
            }
        }

        return $this->originals[$id] ?? PHP_INT_MAX;
    }

    /** @param  array<string, mixed>  $block */
    private static function text(array $block, string $key): string
    {
        return is_string($block[$key] ?? null) ? $block[$key] : '';
    }

    private static function address(string $fileId, ?int $width = null): string
    {
        return "/media/{$fileId}".($width === null ? '' : "/{$width}");
    }
}
