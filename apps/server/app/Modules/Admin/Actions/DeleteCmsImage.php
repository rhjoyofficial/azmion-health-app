<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Admin\Support\CmsTransaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Takes a CMS picture back (plan-WP-09 decision 44 as rebuilt on 18 Dec 2026), with a reason: the original and every
 * copy WP-10 made of it under cms-variants/{id}/ are marked deleted and their objects removed (FileStore::delete), so
 * /media/{id} answers 404 and LiveCmsImage no longer finds it. Refused with 409 image_in_use while a published (status
 * published) or scheduled version names it; a picture only drafts name may go (a publish of such a draft is then
 * refused as image_deleted).
 *
 * Against a publish of a version naming the picture: every entry with any version that names it is locked FOR UPDATE
 * first (in id order), then the picture's row FOR UPDATE, the order a publish locks in (entry, then pictures), so the
 * two wait for each other and never deadlock. At READ COMMITTED the use check then reads the publish that went first;
 * at REPEATABLE READ the entry lock fails with a serialization error and the write starts again (CmsTransaction).
 * Departure E-5: at REPEATABLE READ only, a draft saved and published between this write's first read and its lock on
 * the picture row is not among the locked entries; the app runs READ COMMITTED, where the use check sees it.
 */
final class DeleteCmsImage
{
    public function __construct(private readonly FileStore $files, private readonly AuditLogger $audit) {}

    /**
     * @throws CmsRefused image_in_use
     * @throws ModelNotFoundException<StoredFile> when the id is not a live CMS original
     */
    public function handle(string $fileId, string $reason): void
    {
        CmsTransaction::run(function () use ($fileId, $reason): void {
            $file = LiveCmsImage::find($fileId) ?? throw (new ModelNotFoundException)->setModel(StoredFile::class, [$fileId]);
            $naming = json_encode([['type' => 'image', 'fileId' => $file->id]], JSON_THROW_ON_ERROR);

            $entries = DB::table('cms_entry_versions')->whereRaw('blocks @> ?::jsonb', [$naming])->distinct()->pluck('entry_id')->all();
            if ($entries !== []) {
                DB::table('cms_entries')->whereIn('id', $entries)->orderBy('id')->lockForUpdate()->pluck('id');
            }
            DB::table('files')->where('id', $file->id)->lockForUpdate()->first();
            $file = LiveCmsImage::find($file->id) ?? throw (new ModelNotFoundException)->setModel(StoredFile::class, [$fileId]);

            $inUse = DB::table('cms_entries as e')
                ->join('cms_entry_versions as v', function ($join): void {
                    $join->on('v.entry_id', '=', 'e.id')->where(function ($live): void {
                        $live->where(fn ($published) => $published->whereColumn('v.id', 'e.published_version_id')->where('e.status', 'published'))
                            ->orWhereColumn('v.id', 'e.scheduled_version_id');
                    });
                })
                ->whereRaw('v.blocks @> ?::jsonb', [$naming])
                ->exists();
            if ($inUse) {
                throw CmsRefused::imageInUse();
            }

            $copies = StoredFile::query()
                ->where('bucket', Bucket::PublicMedia->value)
                ->where('object_key', 'like', 'cms-variants/'.$file->id.'/%')
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get();
            foreach ($copies as $copy) {
                $this->files->delete($copy, $reason);
            }
            $this->files->delete($file, $reason);

            $this->audit->audit('cms.image_deleted', $file, ['deleted_at' => null], [
                'deleted_at' => $file->deleted_at, 'copies' => $copies->count(),
            ], $reason);
        });
    }
}
