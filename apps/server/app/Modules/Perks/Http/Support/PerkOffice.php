<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Support;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Payments\Contracts\PerkTerms;
use App\Modules\Payments\Models\MoneyApproval;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;

/** What the two pages of the office share: their addresses, who asks, the sentence after a press, and what waits for a second person. */
final class PerkOffice
{
    public const string COUPONS = '/admin/perks/coupons';

    public const string STEPS = '/admin/perks/steps';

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

    /**
     * @param  PerkTerms::COUPON|PerkTerms::STEP  $kind
     * @param  Collection<int, string>  $ids
     * @return Collection<string, bool> which of these wait for a second person
     */
    public static function waiting(string $kind, Collection $ids, \DateTimeInterface $now): Collection
    {
        return MoneyApproval::query()->where('kind', $kind)->where('status', 'pending')->where('expires_at', '>', $now)->whereIn('subject_id', $ids)
            ->pluck('subject_id')->mapWithKeys(static fn (string $id): array => [$id => true]);
    }
}
