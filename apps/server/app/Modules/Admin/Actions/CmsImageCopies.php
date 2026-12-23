<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Files\Bucket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The small WebP copies of CMS pictures (plan-WP-10 decision 31). A copy is an object of its own with the key
 * `cms-variants/{file}/w{width}` beside the original `cms/images/{file}`; its address is `/media/{file}/{width}`.
 * Group D of WP-10 adds what makes and prunes them.
 */
final class CmsImageCopies
{
    /**
     * The copies of every picture of a page, in one query: file id (small letters) => its copies, small to large. An
     * empty list is a live picture without copies. A file that is not there is no live CMS picture (LiveCmsImage's rule: it
     * was taken back, or it never was one), whatever copies of it survived.
     *
     * @param  list<string>  $fileIds
     * @return array<string, list<array{width: int, bytes: int}>>
     */
    public function forFiles(array $fileIds): array
    {
        $ids = array_values(array_unique(array_map(strtolower(...), array_filter($fileIds, Str::isUuid(...)))));
        if ($ids === []) {
            return [];
        }

        // The ids are uuids, so no pattern character reaches the LIKE.
        $keys = [
            ...array_map(fn (string $id): string => "cms/images/{$id}", $ids),
            ...array_map(fn (string $id): string => "cms-variants/{$id}/w%", $ids),
        ];
        $rows = DB::select(
            'SELECT object_key, size_bytes FROM files WHERE bucket = ? AND deleted_at IS NULL AND object_key LIKE ANY (?::text[])',
            [Bucket::PublicMedia->value, '{'.implode(',', $keys).'}'],
        );

        $live = $copies = [];
        foreach ($rows as $row) {
            if (preg_match('~\Acms-variants/([^/]+)/w([1-9][0-9]*)\z~', (string) $row->object_key, $copy) === 1) {
                $copies[$copy[1]][(int) $copy[2]] = ['width' => (int) $copy[2], 'bytes' => (int) $row->size_bytes];
            } elseif (str_starts_with((string) $row->object_key, 'cms/images/')) {
                $live[] = substr((string) $row->object_key, strlen('cms/images/'));
            }
        }

        $found = [];
        foreach ($live as $id) {
            $own = $copies[$id] ?? [];
            ksort($own);
            $found[$id] = array_values($own);
        }

        return $found;
    }
}
