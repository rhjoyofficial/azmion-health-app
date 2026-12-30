<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\FileUnavailable;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageVariant;
use App\Core\Files\ImageVariants;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Files\ReencodedImage;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Admin\Support\CmsTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The small WebP copies of CMS pictures (plan-WP-10 decision 31). A copy is an object of its own with the key
 * `cms-variants/{file}/w{width}` beside the original `cms/images/{file}`; its address is `/media/{file}/{width}`.
 *
 * - An upload draws them (draw) and stores them in its own transaction (store): one per width of `site.image_widths` that
 *   is not wider than the picture. `cms:image-variants` does the same for older pictures and for widths added later (fill).
 * - The smallest one is what low data shows, so it must meet `low_data.image_max_kb`; when no quality does, it is left out.
 * - The original keeps its width and height in its row: an upload writes them, make() and fill() measure an older picture.
 * - A copy that does not fit the memory is left out too (ImageVariants), so an upload never fails for a copy's size.
 * - One picture has one object per width. Whoever stores a copy or deletes the picture (DeleteCmsImage) takes the row of the
 *   original first, so a deleted picture is never left with a copy and two writers never meet on one key.
 *
 * @phpstan-type Picture array{width: int|null, height: int|null, bytes: int, copies: list<array{width: int, bytes: int}>}
 */
final class CmsImageCopies
{
    private const string PRUNE_REASON = 'The original picture is gone (cms:image-variants --prune)';

    public function __construct(
        private readonly FileStore $files,
        private readonly ImageVariants $variants,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * The copies of every picture of a page: pictures() without the originals' own size and bytes.
     *
     * @param  list<string>  $fileIds
     * @return array<string, list<array{width: int, bytes: int}>>
     */
    public function forFiles(array $fileIds): array
    {
        return array_map(fn (array $picture): array => $picture['copies'], $this->pictures($fileIds));
    }

    /**
     * Every picture of a page, in one query: file id (small letters) => the original's width and height (null when not
     * measured yet), its bytes, and its copies, small to large. An empty list is a live picture without copies. A file that
     * is not there is no live CMS picture (LiveCmsImage's rule: it was taken back, or it never was one), whatever copies of
     * it survived.
     *
     * @param  list<string>  $fileIds
     * @return array<string, Picture>
     */
    public function pictures(array $fileIds): array
    {
        $ids = array_values(array_unique(array_map(strtolower(...), array_filter($fileIds, Str::isUuid(...)))));
        if ($ids === []) {
            return [];
        }

        // One look into the index for each picture (LATERAL with OFFSET 0). As a plain join the database takes the range of a key for a ninth
        // of all files, and reads the whole table for a page with a few pictures.
        $list = '{'.implode(',', $ids).'}';
        $rows = DB::select(
            <<<'SQL'
                SELECT k.object_key, k.size_bytes, k.width_px, k.height_px
                FROM unnest(?::uuid[]) c (id)
                JOIN files k ON k.bucket = ? AND k.deleted_at IS NULL AND k.object_key COLLATE "C" = 'cms/images/' || c.id
                UNION ALL
                SELECT k.object_key, k.size_bytes, NULL, NULL
                FROM unnest(?::uuid[]) c (id)
                CROSS JOIN LATERAL (SELECT f.object_key, f.size_bytes FROM files f WHERE f.bucket = ? AND f.deleted_at IS NULL
                    AND f.object_key COLLATE "C" >= 'cms-variants/' || c.id || '/w'
                    AND f.object_key COLLATE "C" < 'cms-variants/' || c.id || '/x' OFFSET 0) k
                SQL,
            [$list, Bucket::PublicMedia->value, $list, Bucket::PublicMedia->value],
        );

        $live = $copies = [];
        foreach ($rows as $row) {
            if (preg_match('~\Acms-variants/([^/]+)/w([1-9][0-9]*)\z~', (string) $row->object_key, $copy) === 1) {
                $copies[$copy[1]][(int) $copy[2]] = ['width' => (int) $copy[2], 'bytes' => (int) $row->size_bytes];
            } elseif (str_starts_with((string) $row->object_key, 'cms/images/')) {
                $live[substr((string) $row->object_key, strlen('cms/images/'))] = [
                    'width' => $row->width_px === null ? null : (int) $row->width_px,
                    'height' => $row->height_px === null ? null : (int) $row->height_px,
                    'bytes' => (int) $row->size_bytes,
                ];
            }
        }

        $found = [];
        foreach ($live as $id => $original) {
            $own = $copies[$id] ?? [];
            ksort($own);
            $found[$id] = [...$original, 'copies' => array_values($own)];
        }

        return $found;
    }

    /** The stored copy of this width, or null. Ask LiveCmsImage about the original first. */
    public function find(StoredFile $original, int $width): ?StoredFile
    {
        return StoredFile::query()
            ->where('bucket', Bucket::PublicMedia->value)
            ->where('object_key', $this->key($original->id, $width))
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * Draws the copies of a picture; nothing is stored. $only narrows the widths of the setting to the ones still missing.
     *
     * @param  list<int>|null  $only
     * @return list<ImageVariant>
     */
    public function draw(ReencodedImage $picture, ?array $only = null): array
    {
        $widths = array_values(array_filter($this->widths(), fn (int $width): bool => $width <= $picture->width));
        if ($widths === []) {
            return [];
        }
        $smallest = [$widths[0]];
        $larger = array_slice($widths, 1);
        if ($only !== null) {
            $smallest = array_values(array_intersect($smallest, $only));
            $larger = array_values(array_intersect($larger, $only));
        }

        return [
            ...$this->variants->make($picture, $smallest, $this->settings->int('low_data.image_max_kb') * 1024),
            ...$this->variants->make($picture, $larger),
        ];
    }

    /**
     * Stores drawn copies of a live picture and gives how many. None when the picture was deleted meanwhile; a width that
     * is there already is left as it is.
     *
     * @param  list<ImageVariant>  $copies
     */
    public function store(string $fileId, array $copies, ?string $createdBy = null): int
    {
        if ($copies === []) {
            return 0;
        }

        return CmsTransaction::run(function () use ($fileId, $copies, $createdBy): int {
            // Written, not only locked: at REPEATABLE READ a delete that waited here must start again and see the copies.
            DB::update('UPDATE files SET updated_at = updated_at WHERE id = ?', [$fileId]);
            if (LiveCmsImage::find($fileId) === null) {
                return 0;
            }

            $stored = 0;
            $taken = $this->takenWidths($fileId);
            foreach ($copies as $copy) {
                if (in_array($copy->width, $taken, true)) {
                    continue;
                }
                $this->files->storeGenerated(ObjectPath::cmsImageVariant($fileId, $copy->width), $copy->bytes, ImageVariants::MIME, createdBy: $createdBy);
                $stored++;
            }

            return $stored;
        });
    }

    /**
     * Makes the copies one stored picture still misses and gives how many. Writes its width and height when they are missing.
     *
     * @throws FileUnavailable the original cannot be read
     */
    public function make(string $fileId): int
    {
        return $this->complete($fileId)['made'];
    }

    /**
     * Makes the missing copies of every live picture and writes the sizes that are missing. A picture that cannot be read is
     * reported and does not stop the rest.
     *
     * @return array{pictures: int, made: int, sized: int, failed: list<string>}
     */
    public function fill(): array
    {
        $done = ['pictures' => 0, 'made' => 0, 'sized' => 0, 'failed' => []];
        $originals = StoredFile::query()
            ->where('bucket', Bucket::PublicMedia->value)
            ->whereRaw("object_key = 'cms/images/' || id::text")
            ->whereNull('deleted_at')
            ->select('id');
        foreach ($originals->lazyById(200) as $original) {
            $done['pictures']++;
            try {
                $one = $this->complete($original->id);
                $done['made'] += $one['made'];
                $done['sized'] += $one['sized'];
            } catch (Throwable $e) {
                report($e);
                $done['failed'][] = $original->id;
            }
        }

        return $done;
    }

    /**
     * Removes the copies whose original is no live picture any more. DeleteCmsImage already takes them with the picture:
     * this finds what a restored backup or a change by hand left behind.
     *
     * @return array{removed: int, failed: list<string>}
     */
    public function prune(): array
    {
        $done = ['removed' => 0, 'failed' => []];
        $orphans = StoredFile::query()
            ->where('bucket', Bucket::PublicMedia->value)
            ->where('object_key', 'like', 'cms-variants/%')
            ->whereNull('deleted_at')
            ->whereNotExists(fn ($original) => $original->from('files', 'o')
                ->where('o.bucket', Bucket::PublicMedia->value)
                ->whereRaw("o.object_key = 'cms/images/' || split_part(files.object_key, '/', 2)")
                ->whereRaw("o.id::text = split_part(files.object_key, '/', 2)")
                ->whereNull('o.deleted_at'));
        foreach ($orphans->lazyById(200) as $copy) {
            try {
                $this->files->delete($copy, self::PRUNE_REASON);
                $done['removed']++;
            } catch (Throwable $e) {
                report($e);
                $done['failed'][] = $copy->id;
            }
        }

        return $done;
    }

    /**
     * Gives one stored picture what it still misses: its size in its row, then its copies.
     *
     * @return array{made: int, sized: int}
     *
     * @throws FileUnavailable the original cannot be read
     */
    private function complete(string $fileId): array
    {
        $original = LiveCmsImage::find($fileId);
        if ($original === null) {
            return ['made' => 0, 'sized' => 0];
        }
        $missing = array_values(array_diff($this->widths(), $this->takenWidths($original->id)));
        if ($missing === [] && $original->width_px !== null) {
            return ['made' => 0, 'sized' => 0];
        }

        $picture = $this->picture($original);
        $sized = $original->width_px === null ? $this->writeSize($original->id, $picture) : 0;

        return ['made' => $missing === [] ? 0 : $this->store($original->id, $this->draw($picture, $missing)), 'sized' => $sized];
    }

    /** Gives 1, or 0 when another run wrote it or the picture was deleted meanwhile. */
    private function writeSize(string $fileId, ReencodedImage $picture): int
    {
        return CmsTransaction::run(fn (): int => DB::update(
            'UPDATE files SET width_px = ?, height_px = ? WHERE id = ? AND width_px IS NULL AND deleted_at IS NULL',
            [$picture->width, $picture->height, $fileId],
        ));
    }

    /** @return list<int> the widths of the setting, smallest first */
    private function widths(): array
    {
        $widths = array_values(array_unique(array_map(intval(...), $this->settings->list('site.image_widths'))));
        sort($widths);

        return $widths;
    }

    /**
     * The widths whose key is in use, by a deleted copy too: the key of an object is unique among all rows of the bucket.
     *
     * @return list<int>
     */
    private function takenWidths(string $fileId): array
    {
        $widths = $this->widths();
        $keys = array_combine($widths, array_map(fn (int $width): string => $this->key($fileId, $width), $widths));
        $taken = DB::table('files')->where('bucket', Bucket::PublicMedia->value)->whereIn('object_key', array_values($keys))->pluck('object_key')->all();

        return array_keys(array_intersect($keys, $taken));
    }

    private function key(string $fileId, int $width): string
    {
        // Neither the own id of the copy nor the date takes part in this key.
        return ObjectPath::cmsImageVariant($fileId, $width)->key($fileId, $this->clock->now());
    }

    /** The stored original as ImageReencoder once wrote it. */
    private function picture(StoredFile $original): ReencodedImage
    {
        $bytes = $this->files->read($original);
        $size = @getimagesizefromstring($bytes);
        if ($size === false || ! in_array($size['mime'], ImageLimits::TYPES, true)) {
            throw FileUnavailable::damaged($original->id, 'not a JPEG or PNG picture');
        }

        return new ReencodedImage($bytes, $size['mime'], $size[0], $size[1]);
    }
}
