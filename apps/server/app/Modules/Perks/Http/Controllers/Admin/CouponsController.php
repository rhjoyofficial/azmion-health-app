<?php

declare(strict_types=1);

namespace App\Modules\Perks\Http\Controllers\Admin;

use App\Modules\Perks\Actions\ListCoupons;
use App\Modules\Perks\Actions\SaveCoupon;
use App\Modules\Perks\Http\Requests\PerkNoteRequest;
use App\Modules\Perks\Http\Requests\SaveCouponRequest;
use App\Modules\Perks\Http\Support\PerkOffice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The discount codes (plan-WP-14 decision 8). Each press is one request to SaveCoupon. */
final class CouponsController
{
    public function __construct(private readonly SaveCoupon $save) {}

    public function index(Request $request, ListCoupons $list): Response
    {
        return Inertia::render('admin/perks/coupons', $list->handle(PerkOffice::staff($request), $request));
    }

    public function store(SaveCouponRequest $request): RedirectResponse
    {
        $this->save->make(PerkOffice::staff($request), $request->terms());

        return PerkOffice::back('coupon_made', PerkOffice::COUPONS);
    }

    public function on(PerkNoteRequest $request, string $coupon): RedirectResponse
    {
        return $this->switched($this->save->switchOn(PerkOffice::staff($request), strtolower($coupon), $request->note()));
    }

    public function uses(PerkNoteRequest $request, string $coupon): RedirectResponse
    {
        return $this->switched($this->save->switchOn(PerkOffice::staff($request), strtolower($coupon), $request->note(), $request->uses()));
    }

    public function off(PerkNoteRequest $request, string $coupon): RedirectResponse
    {
        $this->save->switchOff(PerkOffice::staff($request), strtolower($coupon), $request->note());

        return PerkOffice::back('coupon_off', PerkOffice::COUPONS);
    }

    public function end(PerkNoteRequest $request, string $coupon): RedirectResponse
    {
        $this->save->end(PerkOffice::staff($request), strtolower($coupon), $request->end(), $request->note());

        return PerkOffice::back('coupon_end', PerkOffice::COUPONS);
    }

    private function switched(bool $isDone): RedirectResponse
    {
        return PerkOffice::back($isDone ? 'coupon_on' : 'waits', PerkOffice::COUPONS);
    }
}
