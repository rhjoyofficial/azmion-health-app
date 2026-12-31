<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Education\Actions\ReadPublicVideos;
use App\Modules\Education\Actions\StoreVideoCover;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The files of a public health video (plan-WP-10 decisions 24a and 24b), outside the `web` group: no session, no cookie,
 * nobody signed in is ever asked for. All ask ReadPublicVideos on every request, so a video that is taken off, made private
 * or switched off stops here at once.
 */
final class PublicVideoFileController
{
    /** As a picture of the website (/media/{file}): a cover taken back leaves every cache within a day. */
    public const int COVER_MAX_AGE = 86_400;

    public const int CAPTIONS_MAX_AGE = 3_600;

    public function __construct(private readonly FileStore $files, private readonly ReadPublicVideos $videos) {}

    /** GET /media/videos/{file}: one piece of a stream, for whoever holds an address the video page signed. */
    public function play(Request $request, string $file): Response
    {
        return $this->files->play($request, $file, fn (StoredFile $stored): bool => $this->videos->playable($stored->id));
    }

    /** GET /media/video-covers/{video}/{width}: a small copy of the cover. One copy has one address: no leading zero. */
    public function cover(Request $request, string $video, string $width): Response
    {
        $copy = str_starts_with($width, '0') ? null : StoreVideoCover::copy($video, (int) $width);

        return $this->files->servePublic(
            $request,
            $copy ?? abort(404),
            fn (StoredFile $stored): bool => $this->videos->isShown($video),
            self::COVER_MAX_AGE,
        );
    }

    /** GET /media/video-captions/{video}: the subtitles, asked again after an hour, because they can be written anew. */
    public function captions(Request $request, string $video): Response
    {
        return $this->files->servePublic(
            $request,
            $this->videos->captionsOf($video) ?? abort(404),
            fn (StoredFile $stored): bool => $this->videos->isShown($video),
            self::CAPTIONS_MAX_AGE,
        );
    }
}
