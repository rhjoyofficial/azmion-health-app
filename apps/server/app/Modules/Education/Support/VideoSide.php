<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Http\PublicUrl;
use Illuminate\Http\Request;

/**
 * Whose videos a page is about: those of the doctor who is signed in (the console), or those of the company (the admin panel). Both
 * have the same routes under another word, so the addresses and the abilities stand here once.
 */
enum VideoSide: string
{
    case Doctor = 'console';
    case Company = 'admin';

    /** Every route of the videos says it as the default `surface`. */
    public static function of(Request $request): self
    {
        return self::from((string) ($request->route()->defaults['surface'] ?? ''));
    }

    /** @return 'changeOwn'|'changeCompany' */
    public function changes(): string
    {
        return $this === self::Doctor ? 'changeOwn' : 'changeCompany';
    }

    /** The film, and the subtitles of it. @return 'watchOwn'|'watch' */
    public function watches(): string
    {
        return $this === self::Doctor ? 'watchOwn' : 'watch';
    }

    /** @return 'watchOwn'|'seeCover' */
    public function seesCover(): string
    {
        return $this === self::Doctor ? 'watchOwn' : 'seeCover';
    }

    public function playRoute(): string
    {
        return "{$this->value}.media.videos.play";
    }

    public function list(): string
    {
        return PublicUrl::to("/{$this->value}/videos");
    }

    /** The page of a video, or what a button on it posts to. */
    public function to(string $videoId, string $what = ''): string
    {
        return PublicUrl::to("/{$this->value}/videos/{$videoId}".($what === '' ? '' : "/{$what}"));
    }

    /** What a page loads by itself comes from the page's own address. */
    public function cover(string $videoId, int $width, string $fileId): string
    {
        return "/{$this->value}/media/video-covers/{$videoId}/{$width}".self::mark($fileId);
    }

    public function captions(string $videoId, string $fileId): string
    {
        return "/{$this->value}/media/video-captions/{$videoId}".self::mark($fileId);
    }

    /**
     * A new file has a new address: a browser shows a picture it has under the same one, without asking. The routes do not read the
     * mark, and it does not tell the id of the file.
     */
    private static function mark(string $fileId): string
    {
        return '?v='.substr(hash('sha256', $fileId), 0, 8);
    }
}
