<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Directory\DirectoryOptions;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\DoctorPage;
use App\Core\Directory\DoctorProfile;
use App\Core\Directory\PublicDoctorDirectory;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Testing\TestResponse;
use LogicException;
use SimpleXMLElement;

/** Helpers of the tests for search engines (plan-WP-10 group C): SiteSeoTest, SitemapTest, RobotsTest, SiteInputTest. */
final class SiteFixturesSeo
{
    /** The four cells of decision 12: sample mode, the indexing setting, and whether the website may be indexed. */
    public const array CELLS = [
        'the defaults' => [true, false, false],
        'sample mode with indexing on' => [true, true, false],
        'real data with indexing off' => [false, false, false],
        'real data with indexing on' => [false, true, true],
    ];

    /** The keys structured data may hold beside `@context` and `@type`, by type (decision 14, T7). Another type is foreign. */
    private const array KEYS = [
        'Organization' => ['name', 'url', 'logo'],
        'WebSite' => ['name', 'url'],
        'BlogPosting' => ['headline', 'datePublished', 'image', 'url', 'publisher'],
        'FAQPage' => ['mainEntity'],
        'Question' => ['name', 'acceptedAnswer'],
        'Answer' => ['text'],
        'VideoObject' => ['name', 'description', 'thumbnailUrl', 'uploadDate', 'duration'],
    ];

    /** @return array<string, array{bool, bool}> the cells in which nothing may be indexed */
    public static function closedCells(): array
    {
        return array_map(
            fn (array $cell): array => [$cell[0], $cell[1]],
            array_filter(self::CELLS, fn (array $cell): bool => ! $cell[2]),
        );
    }

    public static function cell(bool $sampleMode, bool $indexing): void
    {
        SiteFixtures::setting('system.sample_mode', $sampleMode);
        SiteFixtures::setting('site.indexing_enabled', $indexing);
    }

    public static function open(): void
    {
        self::cell(false, true);
    }

    /**
     * The addresses of a sitemap, each with its day and its languages. An address that stands in it twice throws.
     *
     * @return array<string, array{day: string|null, alternates: array<string, string>}>
     */
    public static function sitemap(TestResponse $answer): array
    {
        $found = [];
        foreach ((new SimpleXMLElement((string) $answer->getContent()))->children('http://www.sitemaps.org/schemas/sitemap/0.9')->url as $url) {
            $address = (string) $url->loc;
            if (isset($found[$address])) {
                throw new LogicException("{$address} stands in the sitemap twice.");
            }
            $alternates = [];
            foreach ($url->children('http://www.w3.org/1999/xhtml')->link as $link) {
                $alternates[(string) $link->attributes()['hreflang']] = (string) $link->attributes()['href'];
            }
            $found[$address] = ['day' => isset($url->lastmod) ? (string) $url->lastmod : null, 'alternates' => $alternates];
        }

        return $found;
    }

    /** May a crawler fetch this path? As search engines read the file: the longest rule that fits wins, "Allow" at a tie. */
    public static function mayFetch(string $robots, string $path): bool
    {
        $longest = -1;
        $allowed = true;
        foreach (explode("\n", $robots) as $line) {
            if (preg_match('/^(Allow|Disallow): (\S+)$/', $line, $rule) !== 1 || ! str_starts_with($path, $rule[2])) {
                continue;
            }
            $length = strlen($rule[2]);
            if ($length > $longest || ($length === $longest && $rule[1] === 'Allow')) {
                [$longest, $allowed] = [$length, $rule[1] === 'Allow'];
            }
        }

        return $allowed;
    }

    /**
     * What an XPath finds in the first HTML.
     *
     * @return list<DOMElement>
     */
    public static function find(string $html, string $path): array
    {
        $document = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $nodes = (new DOMXPath($document))->query($path);

        return array_values(array_filter($nodes === false ? [] : iterator_to_array($nodes), fn ($node): bool => $node instanceof DOMElement));
    }

    /**
     * The structured data in the first HTML, decoded; null when there is none.
     *
     * @return array<array-key, mixed>|null
     */
    public static function structured(string $html): ?array
    {
        $blocks = self::find($html, '//script[@type="application/ld+json"]');
        if (count($blocks) > 1) {
            throw new LogicException('More than one block of structured data.');
        }

        return $blocks === [] ? null : json_decode($blocks[0]->textContent, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Every key and every type of the structured data that decision 14 does not name.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    public static function foreignKeys(array $data): array
    {
        if (array_is_list($data)) {
            return array_merge([], ...array_map(fn (mixed $item): array => is_array($item) ? self::foreignKeys($item) : ['a bare value'], $data));
        }

        $type = is_string($data['@type'] ?? null) ? $data['@type'] : 'no type';
        $foreign = isset(self::KEYS[$type])
            ? array_map(fn (string $key): string => "{$type}.{$key}", array_values(array_diff(array_keys($data), ['@context', '@type', ...self::KEYS[$type]])))
            : [$type];
        foreach ($data as $value) {
            $foreign = is_array($value) ? [...$foreign, ...self::foreignKeys($value)] : $foreign;
        }

        return $foreign;
    }

    /**
     * A directory whose ids come one by one, as the contract allows, and may be read a single time.
     *
     * @param  list<string>  $ids
     */
    public static function streamedDoctors(array $ids): void
    {
        app()->instance(PublicDoctorDirectory::class, new class($ids) implements PublicDoctorDirectory
        {
            private bool $read = false;

            /** @param  list<string>  $ids */
            public function __construct(private readonly array $ids) {}

            public function publicIds(): iterable
            {
                if ($this->read) {
                    throw new LogicException('The ids of the doctors were read a second time.');
                }
                $this->read = true;
                yield from $this->ids;
            }

            public function list(DoctorFilters $filters, string $locale, ?string $cursor, int $limit): DoctorPage
            {
                return DoctorPage::empty();
            }

            public function find(string $idOrSlug, string $locale): ?DoctorProfile
            {
                return null;
            }

            public function options(string $locale): DirectoryOptions
            {
                return DirectoryOptions::none();
            }
        });
    }
}
