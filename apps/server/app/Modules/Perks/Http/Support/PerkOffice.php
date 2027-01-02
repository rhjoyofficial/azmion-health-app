<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Support;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** What the pages of the office share: their addresses, who asks and the sentence after a press. */
final class PerkOffice
{
    public const string COUPONS = '/admin/perks/coupons';

    public const string STEPS = '/admin/perks/steps';

    public const string RULES = '/admin/perks/earn-rules';

    /** What a discount may be for. Money put into a wallet, an old debt and the price of a pass never cost less (plan-WP-14 decision 1). */
    public const array PURPOSES = ['booking', 'doctor_chat', 'package', 'plan'];

    public static function staff(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }

    /** @param string $what a word of `perks_admin.toast` */
    public static function back(string $what, string $otherwise): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("perks_admin.toast.{$what}")]);

        return redirect()->back(303, [], PublicUrl::to($otherwise));
    }
}
