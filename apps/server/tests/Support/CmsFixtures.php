<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use Illuminate\Support\Facades\DB;

/**
 * Fixtures of the WP-09 CMS tests (group E: decisions 39 to 45 with 42a). A class, not Pest helper functions, so every
 * test file can use them without two files declaring the same global function (CLAUDE.md trap). `cms_entries` is a
 * guarded table (row version held by the database, decision 53): no fixture here ever writes its `updated_at`; the
 * pointers are moved with the query builder, which leaves `updated_at` to the trigger (plan-WP-09 Risks, test traps).
 */
final class CmsFixtures
{
    /** The 26 reserved slugs of decision 42 (11 + the 15 handed over by plan-WP-10). */
    public const array RESERVED = [
        'admin', 'app', 'console', 'api', 'dev', 'brand', 'media', 'sign-in', 'up', 'health', 'freeze',
        'bn', 'en', 'doctors', 'faq', 'blog', 'legal', 'consent', 'sitemap', 'robots', 'help', 'contact', 'partners',
        'verify', 'videos', 'emergency',
    ];

    /** @return array{type: string, spans: list<array{text: string}>} */
    public static function paragraph(string $text = 'Plain words for the website.'): array
    {
        return ['type' => 'paragraph', 'spans' => [['text' => $text]]];
    }

    /**
     * One entry with version 1 (a paragraph), in draft unless $attributes say otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function entry(string $kind = 'page', ?string $slug = null, string $locale = 'en', array $attributes = []): CmsEntry
    {
        $entry = CmsEntry::factory()->create([
            'kind' => $kind,
            'slug' => $slug ?? 'entry-'.bin2hex(random_bytes(4)),
            'locale' => $locale,
            'is_legal_draft' => $kind === 'legal',
            ...$attributes,
        ]);
        self::version($entry, ['title' => "Title {$locale} 1"]);

        return $entry->refresh();
    }

    /**
     * Both languages of one slug, each with version 1 (what CreateCmsEntry makes).
     *
     * @return array{bn: CmsEntry, en: CmsEntry}
     */
    public static function pair(string $kind = 'page', ?string $slug = null): array
    {
        $slug ??= 'pair-'.bin2hex(random_bytes(4));

        return ['bn' => self::entry($kind, $slug, 'bn'), 'en' => self::entry($kind, $slug, 'en')];
    }

    /**
     * The next version of an entry.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function version(CmsEntry $entry, array $attributes = []): CmsEntryVersion
    {
        $next = (int) CmsEntryVersion::query()->where('entry_id', $entry->id)->max('version') + 1;

        return CmsEntryVersion::factory()->create([
            'entry_id' => $entry->id,
            'version' => $next,
            'title' => "Title {$entry->locale} {$next}",
            'blocks' => [self::paragraph("Text of version {$next}.")],
            'seo' => ['title' => null, 'description' => null],
            ...$attributes,
        ]);
    }

    /** The newest version of an entry. */
    public static function newest(CmsEntry $entry): CmsEntryVersion
    {
        return CmsEntryVersion::query()->where('entry_id', $entry->id)->orderByDesc('version')->firstOrFail();
    }

    /** Publishes a version now (or at $at, a UTC time) by the query builder: the trigger moves the row version. */
    public static function publish(CmsEntry $entry, CmsEntryVersion $version, ?string $at = null): void
    {
        DB::table('cms_entries')->where('id', $entry->id)->update([
            'status' => 'published',
            'published_version_id' => $version->id,
            'published_at' => $at ?? app(Clock::class)->now()->format('Y-m-d H:i:s.uP'),
        ]);
    }

    /** Schedules a version for $for (a UTC time), as a saved schedule would. */
    public static function schedule(CmsEntry $entry, CmsEntryVersion $version, string $for): void
    {
        DB::table('cms_entries')->where('id', $entry->id)->update([
            'scheduled_version_id' => $version->id,
            'scheduled_for' => $for,
        ]);
    }

    /** The stored row of an entry, read from the table (never through a cache). */
    public static function row(CmsEntry|string $entry): object
    {
        $row = DB::table('cms_entries')->where('id', $entry instanceof CmsEntry ? $entry->id : $entry)->first();
        assert($row !== null);

        return $row;
    }

    /** A live CMS original, really stored: public-media, cms/images/{its own id}. */
    public static function liveImage(?string $png = null): StoredFile
    {
        return app(FileStore::class)->storeGenerated(ObjectPath::cmsImage(), $png ?? ContentFixtures::png(64, 48), 'image/png');
    }

    /** @return array{type: string, fileId: string, alt: string, caption: string|null} */
    public static function imageBlock(string $fileId, string $alt = 'A doctor at work', ?string $caption = null): array
    {
        return ['type' => 'image', 'fileId' => $fileId, 'alt' => $alt, 'caption' => $caption];
    }

    /** A real JPEG made by GD, with $segments put right after its start marker (an EXIF block, for example). */
    public static function jpeg(int $width = 400, int $height = 200, string ...$segments): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, 0x3366CC);
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();

        return substr($jpeg, 0, 2).implode('', $segments).substr($jpeg, 2);
    }

    /**
     * An APP1 EXIF block a phone writes: Orientation 6 (turn 90 degrees) and a GPS-like text the re-encode must drop.
     */
    public static function exifWithLocation(string $secret = 'GPS 22.1500N 90.1200E'): string
    {
        $tiff = "MM\x00\x2A".pack('N', 8).pack('n', 1).pack('nnN', 0x0112, 3, 1).str_pad(pack('n', 6), 4, "\0").pack('N', 0).$secret;
        $payload = "Exif\0\0".$tiff;

        return "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
    }

    /**
     * A true-colour PNG (colour type 2, no alpha channel) that marks one colour as see-through with a tRNS chunk (the
     * key-colour case of decision 44, verifier B-3), written by hand: $width x $height of that one colour.
     */
    public static function keyColourPng(int $width, int $height): string
    {
        $row = "\0".str_repeat("\x10\x20\x30", $width);
        $raw = str_repeat($row, $height);
        $ihdr = ContentFixtures::chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0));
        $trns = ContentFixtures::chunk('tRNS', pack('nnn', 0x10, 0x20, 0x30));

        return "\x89PNG\r\n\x1A\n".$ihdr.$trns.ContentFixtures::chunk('IDAT', (string) gzcompress($raw, 9)).ContentFixtures::chunk('IEND');
    }

    /**
     * The body of a draft save as the AD-39 editor posts it (types/admin-pages.d.ts CmsEditPageProps.actions.saveVersion).
     *
     * @param  list<array<string, mixed>>|null  $blocks
     * @return array<string, mixed>
     */
    public static function saveBody(CmsEntry $entry, ?array $blocks = null, ?int $basedOn = null, string $title = 'A new title'): array
    {
        return [
            'title' => $title,
            'summary' => 'A short summary.',
            'blocks' => $blocks ?? [self::paragraph()],
            'seo' => ['title' => 'Search title', 'description' => 'Search description.'],
            'basedOnVersion' => $basedOn ?? self::newest($entry)->version,
        ];
    }

    /** A staff user for rows that need an editor and no login. */
    public static function staff(): User
    {
        return User::factory()->kind('staff')->create();
    }
}
