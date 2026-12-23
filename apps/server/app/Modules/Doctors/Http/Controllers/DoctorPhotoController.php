<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers;

use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\ImageVariants;
use App\Core\Files\Models\StoredFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The photo of a listed doctor and its small copy (plan-WP-11 decision 18), outside the `web` group: no session, no cookie.
 * Public only while the file is the live photo of a doctor a guest may see; a photo that waits for a reviewer, the old photo
 * and the photo of a suspended doctor are a 404 that looks like a file that does not exist.
 */
final class DoctorPhotoController
{
    /** A photo that is taken back leaves every cache within a day; never immutable. */
    private const int MAX_AGE = 86_400;

    public function __construct(private readonly FileStore $files) {}

    public function show(Request $request, string $file): StreamedResponse
    {
        $photo = StoredFile::query()->findOrFail(strtolower($file));

        return $this->files->servePublic($request, $photo, fn (): bool => self::isListed($photo), self::MAX_AGE);
    }

    /** Named by the photo, not by the copy. A photo without a copy is answered itself. */
    public function small(Request $request, string $file): StreamedResponse
    {
        $photo = StoredFile::query()->findOrFail(strtolower($file));
        $isListed = self::isListed($photo);

        return $this->files->servePublic($request, ($isListed ? $this->copyOf($photo) : null) ?? $photo, fn (): bool => $isListed, self::MAX_AGE);
    }

    private static function isListed(StoredFile $photo): bool
    {
        return ! $photo->isDeleted() && DB::table('doctors')->where('photo_file_id', $photo->id)->where('is_bookable', true)->exists();
    }

    /** The copy carries the id of its photo as its name; nothing else joins the two (group A stores them, DoctorPhotoFiles). */
    private function copyOf(StoredFile $photo): ?StoredFile
    {
        if ($photo->uploaded_by === null) {
            return null;
        }

        return StoredFile::query()->where('uploaded_by', $photo->uploaded_by)->where('bucket', Bucket::PublicMedia->value)
            ->where('mime', ImageVariants::MIME)->whereNull('deleted_at')->orderByDesc('created_at')->get()
            ->first(fn (StoredFile $file): bool => $this->files->originalName($file) === $photo->id);
    }
}
