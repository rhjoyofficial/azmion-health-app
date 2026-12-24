<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Review;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Who asks, and the answer of a save: back to the page with one line that says what happened. */
final class ReviewAnswer
{
    public static function reader(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AuthenticationException;
    }

    /** @param  string  $done  the end of a key below `doctors_admin.toast` */
    public static function done(string $path, string $done): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("doctors_admin.toast.{$done}")]);

        return new RedirectResponse(PublicUrl::to($path), 303);
    }
}
