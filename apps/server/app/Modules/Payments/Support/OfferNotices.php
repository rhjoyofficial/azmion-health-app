<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Money\Money;
use App\Core\Money\MoneyFormat;
use App\Core\Notify\NotificationLink;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Support\DoctorNotices;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Payments\Models\DoctorFeeOffer;
use Illuminate\Support\Facades\DB;

/**
 * Who hears of a step in the talk about a fee (plan-WP-11 decisions 30 and 51): the other side, after the commit. The doctor
 * reads the amount and the day; staff read only that there is news, never whose. No notice holds a note or a reason.
 */
final class OfferNotices
{
    public static function send(DoctorFeeOffer $offer, OfferSide $from, string $step): void
    {
        $link = new NotificationLink('doctor_fee_offer', $offer->id);
        if ($from === OfferSide::Admin) {
            DoctorNotices::sendAfterCommit(self::doctorLogin($offer->doctor_id), "doctor.fee_offer_{$step}", self::values($offer), $link);

            return;
        }
        foreach (self::feeDesk() as $userId) {
            DoctorNotices::sendAfterCommit($userId, 'staff.fee_offer_waiting', [], $link);
        }
    }

    /** An agreed price was withdrawn before its day (decision 26). */
    public static function withdrawnBeforeStart(DoctorFeeOffer $offer): void
    {
        DoctorNotices::sendAfterCommit(self::doctorLogin($offer->doctor_id), 'doctor.fee_future_withdrawn', self::values($offer), new NotificationLink('doctor_fee_offer', $offer->id));
    }

    /** @return array<string, string> `fee` always; `day` when the offer has one */
    private static function values(DoctorFeeOffer $offer): array
    {
        return [
            'fee' => MoneyFormat::short(Money::of($offer->fee_taka)),
            ...($offer->applies_from === null ? [] : ['day' => DateFormat::date(DhakaTime::dayStart($offer->applies_from->format('Y-m-d')))]),
        ];
    }

    private static function doctorLogin(string $doctorId): string
    {
        return (string) DB::table('doctors')->where('id', $doctorId)->value('user_id');
    }

    /** @return list<string> every active staff login that may answer an offer */
    private static function feeDesk(): array
    {
        /** @var list<string> $ids */
        $ids = DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(fn ($query) => $query->from('user_roles as ur')
                ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->whereNull('ur.scope_type')
                ->where('p.key', PermissionKeys::PAYMENT_SETTINGS_CHANGE))
            ->orderBy('u.id')->pluck('u.id')->all();

        return $ids;
    }
}
