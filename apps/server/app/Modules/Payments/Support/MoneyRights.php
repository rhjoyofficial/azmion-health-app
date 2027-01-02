<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Models\User;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Payments\Contracts\PerkTerms;
use Illuminate\Support\Facades\Gate;

/**
 * Which right somebody needs to ask for a thing that a second person agrees to (plan-WP-13 decision 44). The one place where a kind of
 * request meets its key: asked when somebody asks, and again when somebody agrees, days later.
 */
final class MoneyRights
{
    /** `money_approvals.kind` => the key of its asker, and of its second person when AGREES does not name another. A kind that is missing here opens to nobody. */
    public const array OF_KIND = [
        'due_waiver' => 'payments.dues.waive',
        'wallet_adjustment' => 'payments.balances.adjust',
        'wallet_payout' => 'payments.balances.adjust',
        'held_payment' => 'payments.held_payments.decide',
        'bank_panel' => 'payments.refunds.issue',
        'item_failed' => 'payments.payout_items.mark_paid',
        // What a refund rule left to a doctor who did not come goes to the patient or to the doctor: money given by hand, either way.
        'left_share' => self::HAND_REFUND,
        // Finance starts it; who agrees holds the key that also lets stopped payouts go on, so one finance person and an admin are enough.
        'last_payout' => 'payments.withdrawals.decide',
        // The account of a doctor who has left was wrong: the same two as for the money that goes to it.
        'left_account' => 'payments.withdrawals.decide',
        'payout_hold_lift' => 'payments.payout_holds.lift',
        // Our share of the orders of one partner: whoever looks after the partners, and a second one of them.
        'partner_share' => 'services.partners.manage',
        'setting_value' => 'settings.edit',
        // What we give away (plan-WP-14 decision 9). `perks.settings.manage` alone does not do: finance holds it too, to look (spec/03 M14).
        PerkTerms::COUPON => 'settings.edit',
        PerkTerms::STEP => 'settings.edit',
        PerkTerms::RULE => 'settings.edit',
    ];

    /**
     * Where the second person needs another key than the asker. Finance says that a payout did not arrive; an admin may agree, so that one finance
     * person is enough, but may not say it first or mark anything as paid.
     */
    public const array AGREES = ['item_failed' => 'payments.payout_items.agree_not_paid', 'last_payout' => 'payments.payout_holds.lift', 'left_account' => 'payments.payout_holds.lift'];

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

    /** The key of the second person; null: nobody may answer this kind. */
    public static function toAgree(string $kind): ?string
    {
        return self::AGREES[$kind] ?? self::OF_KIND[$kind] ?? null;
    }

    /** @return list<string> every key that lets somebody answer something */
    public static function agreeing(): array
    {
        return array_values(array_unique([...self::OF_KIND, ...self::AGREES]));
    }

    /** An account that works, and every one of these keys. */
    public static function holds(string $userId, string ...$keys): bool
    {
        $user = User::query()->whereKey($userId)->where('status', 'active')->first();

        return $user !== null && $keys !== [] && Gate::forUser($user)->check($keys);
    }
}
