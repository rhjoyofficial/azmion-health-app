<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** To the page of the own earnings after a step of the doctor, with a sentence that says what happened. */
final class EarningsToast
{
    /** @param string $what a word of `earnings.toast` */
    public static function back(string $what): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("earnings.toast.{$what}")]);

        return redirect()->to(PublicUrl::to('/console/earnings'), 303);
    }
}
