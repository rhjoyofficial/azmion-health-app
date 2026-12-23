<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\Checks\BrandLogoFile;
use App\Modules\Admin\Actions\CmsImageCopies;
use App\Modules\Admin\Actions\LiveCmsImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The public picture routes (plan-WP-09 decisions 28 and 44, plan-WP-10 decision 31), outside the `web` group: no
 * session, no cookie, nobody signed in is ever asked for (the routes are public by design), throttle `media` counted per
 * IP. All answer through FileStore::servePublic(): public-media only, live only, nosniff, CSP default-src 'none';
 * anything else is a 404 that looks like a file that does not exist.
 */
final class PublicFileController
{
    /** A logo file id changes with every upload, so its link can be cached for a year (immutable). */
    public const int LOGO_MAX_AGE = 31_536_000;

    /** A CMS picture taken back leaves every cache within a day; never immutable. */
    public const int MEDIA_MAX_AGE = 86_400;

    public function __construct(private readonly FileStore $files, private readonly CmsImageCopies $copies) {}

    /**
     * GET /brand/logo/{file}: a live brand PNG that a brand save named, now or before (an app that still holds an
     * older brand keeps its logo); an upload never saved as the brand is not public.
     */
    public function logo(Request $request, string $file): StreamedResponse
    {
        $id = strtolower($file);
        if (! BrandLogoFile::isLive($id)) {
            abort(404);
        }
        $row = StoredFile::query()->findOrFail($id);

        return $this->files->servePublic($request, $row, fn (StoredFile $stored): bool => DB::table('setting_changes')
            ->where('key', BrandLogoFile::KEY)
            ->where('action', 'set')
            ->whereRaw('new_value = to_jsonb(?::text)', [$stored->id])
            ->exists(), self::LOGO_MAX_AGE, immutable: true);
    }

    /** GET /media/{file}: a live CMS original only (LiveCmsImage, decision 44). */
    public function media(Request $request, string $file): StreamedResponse
    {
        $row = LiveCmsImage::find($file) ?? abort(404);

        return $this->files->servePublic($request, $row, fn (StoredFile $stored): bool => true, self::MEDIA_MAX_AGE);
    }

    /**
     * GET /media/{file}/{width}: a small copy, by the rule of its original (LiveCmsImage): a picture that was taken back is
     * gone here too, even when a copy of it survived. The original's address is a random id, so a picture that no page shows
     * cannot be found; a second rule for the copies alone would protect nothing. The widths are a setting: a width without a
     * stored copy is a 404, and so is one written with a leading zero (one copy has one address).
     */
    public function variant(Request $request, string $file, string $width): StreamedResponse
    {
        if (str_starts_with($width, '0')) {
            abort(404);
        }
        $original = LiveCmsImage::find($file) ?? abort(404);
        $copy = $this->copies->find($original, (int) $width) ?? abort(404);

        return $this->files->servePublic($request, $copy, fn (StoredFile $stored): bool => true, self::MEDIA_MAX_AGE);
    }
}
