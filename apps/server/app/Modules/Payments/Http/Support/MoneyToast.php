<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Back to the page after a decision of finance, with a sentence that says what happened. */
final class MoneyToast
{
    /** @param string $what a word of `money_office.toast` */
    public static function back(string $what, string $otherwise = MoneyAddress::HOME): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("money_office.toast.{$what}")]);

        return redirect()->back(303, [], PublicUrl::to($otherwise));
    }

    public static function staff(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
