<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Education\Actions\Films\GiveUpFilm;
use App\Modules\Education\Actions\Films\TryFilmAgain;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** A film that is stuck or failed: try again, give up (plan-WP-23 decision 7). */
final class FilmRunController
{
    public function tryAgain(#[CurrentUser] User $user, string $video, TryFilmAgain $again): RedirectResponse
    {
        $again->handle($user, $video);

        return self::toPage($video, 'videos_common.tried_again_done');
    }

    public function giveUp(#[CurrentUser] User $user, string $video, GiveUpFilm $giveUp): RedirectResponse
    {
        $giveUp->handle($user, $video);

        return self::toPage($video, 'videos_common.given_up_done');
    }

    private static function toPage(string $video, string $words): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($words)]);

        return redirect()->back(303, [], PublicUrl::to("/admin/videos/{$video}"));
    }
}
