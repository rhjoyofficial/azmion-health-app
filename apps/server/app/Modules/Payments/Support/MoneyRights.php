<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Models\User;
use App\Modules\Booking\Support\BookingPermissions;
use Illuminate\Support\Facades\Gate;

/**
 * Which right somebody needs to ask for a thing that a second person agrees to (plan-WP-13 decision 44). The one place where a kind of
 * request meets its key: asked when somebody asks, and again when somebody agrees, days later.
 */
final class MoneyRights
{
    /** `money_approvals.kind` => the key of its asker and of its second person. A kind that is missing here opens to nobody. */
    public const array OF_KIND = [
        'due_waiver' => 'payments.dues.waive',
        'wallet_adjustment' => 'payments.balances.adjust',
        'wallet_payout' => 'payments.balances.adjust',
        'held_payment' => 'payments.held_payments.decide',
        'bank_panel' => 'payments.refunds.issue',
        'item_failed' => 'payments.payout_items.mark_paid',
        'payout_hold_lift' => 'payments.payout_holds.lift',
        'setting_value' => 'settings.edit',
    ];

    /** A refund by hand waits as a row in `refunds`. */
    public const string HAND_REFUND = 'payments.refunds.issue';

    /** The office cancelled a booking and gave more than the rule (SettleBookingDebts). A patient holds the second key, the office both. */
    public const array OFFICE_CANCEL = [BookingPermissions::READ_OFFICE, BookingPermissions::CHANGE];

    /** Somebody overruled a no-show and gave more than the rule (plan-WP-12 decision 42). Finance may, and holds no key to cancel. */
    public const array NO_SHOW = [BookingPermissions::READ_OFFICE, BookingPermissions::NO_SHOW_OVERRIDE];

    /**
     * `refunds.reason_code` of a debt of which a person may have given more than the rule => what that person has to hold. Such a refund
     * waits for its second person in SettleBookingDebts; what waits with another reason was asked for by hand.
     */
    public const array OF_GIFT = ['office_cancel' => self::OFFICE_CANCEL, 'doctor_no_show' => self::NO_SHOW, 'patient_no_show' => self::NO_SHOW];

    /** An account that works, and every one of these keys. */
    public static function holds(string $userId, string ...$keys): bool
    {
        $user = User::query()->whereKey($userId)->where('status', 'active')->first();

        return $user !== null && $keys !== [] && Gate::forUser($user)->check($keys);
    }
}
