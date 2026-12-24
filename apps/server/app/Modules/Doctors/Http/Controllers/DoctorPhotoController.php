<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Doctors\Support\DoctorPhotoFiles;
use App\Modules\Doctors\Support\ListedDoctors;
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

    public function __construct(
        private readonly FileStore $files,
        private readonly DoctorPhotoFiles $photos,
        private readonly ListedDoctors $listed,
    ) {}

    public function show(Request $request, string $file): StreamedResponse
    {
        $photo = StoredFile::query()->findOrFail(strtolower($file));

        return $this->files->servePublic($request, $photo, fn (): bool => $this->isListed($photo), self::MAX_AGE);
    }

    /** Named by the photo, not by the copy. A photo without a copy is answered itself. */
    public function small(Request $request, string $file): StreamedResponse
    {
        $photo = StoredFile::query()->findOrFail(strtolower($file));
        $isListed = $this->isListed($photo);

        return $this->files->servePublic($request, ($isListed ? $this->photos->smallOf($photo) : null) ?? $photo, fn (): bool => $isListed, self::MAX_AGE);
    }

    private function isListed(StoredFile $photo): bool
    {
        return ! $photo->isDeleted() && DB::table('doctors as d')->where('d.photo_file_id', $photo->id)->whereRaw(...$this->listed->rule())->exists();
    }
}
