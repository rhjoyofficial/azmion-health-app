<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Controllers\Admin;

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Services\Actions\Partner\AnswerOrder;
use App\Modules\Services\Actions\Partner\OfferPrice;
use App\Modules\Services\Actions\Partner\WorkOnOrder;
use App\Modules\Services\Http\Requests\DeclineRequest;
use App\Modules\Services\Http\Requests\OfferRequest;
use App\Modules\Services\Http\Requests\VisitorRequest;
use App\Modules\Services\Http\Support\PartnerPages;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The orders of the own partner (AD-62, AD-63). Whose order it is, PartnerSide asks in each of these. */
final class PartnerOrderController
{
    public function index(Request $request, #[CurrentUser] User $user, PartnerPages $pages): Response
    {
        return AuthPages::render('admin/partner/index', $pages->list($user, $request));
    }

    public function show(string $order, #[CurrentUser] User $user, PartnerPages $pages): Response
    {
        return AuthPages::render('admin/partner/show', $pages->show($user, $order));
    }

    public function accept(string $order, #[CurrentUser] User $user, AnswerOrder $answer): RedirectResponse
    {
        $answer->accept($user, $order);

        return self::back($order, 'accepted');
    }

    public function decline(DeclineRequest $request, string $order, #[CurrentUser] User $user, AnswerOrder $answer): RedirectResponse
    {
        $answer->decline($user, $order, $request->reason());

        return self::back($order, 'declined');
    }

    public function visitor(VisitorRequest $request, string $order, #[CurrentUser] User $user, WorkOnOrder $work): RedirectResponse
    {
        $work->send($user, $order, $request->visitor(), $request->phone());

        return self::back($order, 'saved');
    }

    public function sample(string $order, #[CurrentUser] User $user, WorkOnOrder $work): RedirectResponse
    {
        $work->sampleTaken($user, $order);

        return self::back($order, 'saved');
    }

    /** The answer of a pharmacy to every medicine of the order, once. */
    public function offer(OfferRequest $request, string $order, #[CurrentUser] User $user, OfferPrice $offer): RedirectResponse
    {
        $offer->handle($user, $order, $request->answers());

        return self::back($order, 'offered');
    }

    public function packed(string $order, #[CurrentUser] User $user, WorkOnOrder $work): RedirectResponse
    {
        $work->packed($user, $order);

        return self::back($order, 'saved');
    }

    public function onTheWay(string $order, #[CurrentUser] User $user, WorkOnOrder $work): RedirectResponse
    {
        $work->onTheWay($user, $order);

        return self::back($order, 'saved');
    }

    public function complete(string $order, #[CurrentUser] User $user, WorkOnOrder $work): RedirectResponse
    {
        $work->complete($user, $order);

        return self::back($order, 'completed');
    }

    private static function back(string $order, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("partner_desk.toast.{$toast}")]);

        return redirect(PartnerPages::LIST."/{$order}", 303);
    }
}
