<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Models\User;
use App\Modules\Payments\Contracts\DiscountedBasket;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Support\Facades\DB;

/**
 * No coupon and no tokens where the doctor would pay themselves with our money: the payer or the patient is the doctor, or on the doctor's
 * side (plan-WP-14 decision 8). The database compares logins and numbers again (perks_refuse_own_doctor); families are asked only here.
 */
final readonly class OwnDoctor
{
    public function __construct(private TwoPeople $people) {}

    /** Nobody knows the doctor on duty while the patient pays; that patient is never offered to a doctor of the own side (plan-WP-12). */
    public function is(DiscountedBasket $basket): bool
    {
        $userId = $basket->doctorId === null ? null : DB::table('doctors')->where('id', $basket->doctorId)->value('user_id');
        $doctor = is_string($userId) ? User::query()->find($userId) : null;

        return $doctor !== null && $this->people->isOwn($doctor, $basket->payerId, $basket->personId);
    }
}
