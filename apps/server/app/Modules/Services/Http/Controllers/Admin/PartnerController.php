<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Controllers\Admin;

use App\Core\Http\ETag;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Requests\Admin\PartnerLoginRequest;
use App\Modules\Payments\Actions\Approvals\PartnerShare;
use App\Modules\Services\Actions\Office\AddPartnerUser;
use App\Modules\Services\Actions\Office\RemovePartnerUser;
use App\Modules\Services\Actions\Office\SavePartner;
use App\Modules\Services\Actions\Office\SavePrice;
use App\Modules\Services\Actions\Office\SetPartnerStatus;
use App\Modules\Services\Http\Requests\NewPartnerRequest;
use App\Modules\Services\Http\Requests\PartnerReasonRequest;
use App\Modules\Services\Http\Requests\PartnerRequest;
use App\Modules\Services\Http\Requests\PartnerShareRequest;
use App\Modules\Services\Http\Requests\PriceRequest;
use App\Modules\Services\Http\Support\OfficePartnerPages;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The partners in the hands of the office (AD-47, AD-48): who they are, what they charge, who works there and what part we keep. */
final class PartnerController
{
    public function index(Request $request, OfficePartnerPages $pages): Response
    {
        return AuthPages::render('admin/partners/index', $pages->list($request));
    }

    public function show(Request $request, string $partner, #[CurrentUser] User $user, OfficePartnerPages $pages): Response
    {
        return AuthPages::render('admin/partners/show', $pages->show($user, $request, $partner));
    }

    public function store(NewPartnerRequest $request, SavePartner $save): RedirectResponse
    {
        return self::back($save->create($request->string('kind')->toString(), $request->form())->id, 'made');
    }

    public function update(PartnerRequest $request, string $partner, SavePartner $save): RedirectResponse
    {
        $save->change($partner, $request->form(), ETag::sent($request));

        return self::back($partner, 'saved');
    }

    public function pause(PartnerReasonRequest $request, string $partner, #[CurrentUser] User $user, SetPartnerStatus $status): RedirectResponse
    {
        $status->pause($user, $partner, $request->reason(), ETag::sent($request));

        return self::back($partner, 'paused');
    }

    public function resume(PartnerReasonRequest $request, string $partner, #[CurrentUser] User $user, SetPartnerStatus $status): RedirectResponse
    {
        $status->resume($user, $partner, $request->reason(), ETag::sent($request));

        return self::back($partner, 'resumed');
    }

    public function end(PartnerReasonRequest $request, string $partner, #[CurrentUser] User $user, SetPartnerStatus $status): RedirectResponse
    {
        $status->end($user, $partner, $request->reason(), ETag::sent($request));

        return self::back($partner, 'ended');
    }

    public function addPrice(PriceRequest $request, string $partner, SavePrice $prices): RedirectResponse
    {
        $prices->add($partner, mb_strtoupper($request->text('code')), $request->text('name_en'), $request->text('name_bn'), $request->integer('price_taka'));

        return self::back($partner, 'saved');
    }

    public function changePrice(PriceRequest $request, string $partner, string $line, SavePrice $prices): RedirectResponse
    {
        $prices->change($partner, $line, $request->text('name_en'), $request->text('name_bn'), $request->integer('price_taka'), $request->boolean('is_active'), ETag::sent($request));

        return self::back($partner, 'saved');
    }

    public function addLogin(PartnerLoginRequest $request, string $partner, #[CurrentUser] User $user, AddPartnerUser $add): RedirectResponse
    {
        $add->handle($user, $partner, $request->text('phone'), $request->text('displayName'), $request->text('reason'));

        return self::back($partner, 'login_added');
    }

    public function removeLogin(PartnerReasonRequest $request, string $partner, string $login, #[CurrentUser] User $user, RemovePartnerUser $remove): RedirectResponse
    {
        $remove->handle($user, $partner, $login, $request->reason());

        return self::back($partner, 'login_removed');
    }

    public function share(PartnerShareRequest $request, string $partner, #[CurrentUser] User $user, PartnerShare $share): RedirectResponse
    {
        $share->ask($user, $partner, $request->shareBp(), $request->note());

        return self::back($partner, 'share_asked');
    }

    private static function back(string $partner, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("partners.toast.{$toast}")]);

        return redirect(OfficePartnerPages::LIST."/{$partner}", 303);
    }
}
