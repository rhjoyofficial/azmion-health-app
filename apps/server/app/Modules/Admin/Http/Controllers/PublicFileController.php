<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\Checks\BrandLogoFile;
use App\Modules\Admin\Actions\LiveCmsImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The two public picture routes (plan-WP-09 decisions 28 and 44), outside the `web` group: no session, no cookie,
 * nobody signed in is ever asked for (the routes are public by design), throttle `media` counted per IP. Both answer
 * through FileStore::servePublic(): public-media only, live only, nosniff, CSP default-src 'none'; anything else is a
 * 404 that looks like a file that does not exist.
 */
final class PublicFileController
{
    /** A logo file id changes with every upload, so its link can be cached for a year (immutable). */
    public const int LOGO_MAX_AGE = 31_536_000;

    /** A CMS picture taken back leaves every cache within a day; never immutable. */
    public const int MEDIA_MAX_AGE = 86_400;

    public function __construct(private readonly FileStore $files) {}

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

    /** GET /media/{file}/{width}: a smaller copy. Stub of round 1 of plan-WP-10: no copy exists yet, so always a 404. */
    public function variant(string $file, string $width): never
    {
        abort(404);
    }
}
