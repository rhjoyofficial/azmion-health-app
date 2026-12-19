<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The one rule for "a live CMS original" (plan-WP-09 decision 44, handed over by plan-WP-10 R13): a `files` row that
 * is not deleted, in public-media, whose object key is EXACTLY `cms/images/{its own id}` (ObjectPath::cmsImage()).
 * `GET /media/{file}` (404 on null), the `image` block check at save and at publish, and WP-10's copy route (about the
 * ORIGINAL, before it serves a copy) all ask here. A WP-10 copy (`cms-variants/{id}/w{width}`), an entry image under
 * `cms/{entryId}/`, the logo or any other key is never an original.
 */
final class LiveCmsImage
{
    public static function find(string $fileId): ?StoredFile
    {
        if (! Str::isUuid($fileId)) {
            return null;
        }
        $id = strtolower($fileId);

        return StoredFile::query()
            ->whereKey($id)
            ->where('bucket', Bucket::PublicMedia->value)
            // The date does not take part in this key; any moment builds the same one.
            ->where('object_key', ObjectPath::cmsImage()->key($id, CarbonImmutable::now()))
            ->whereNull('deleted_at')
            ->first();
    }
}
