<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Notify\MessageAbout;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\TemplateNotFound;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Models\Checkout;
use Illuminate\Support\Facades\DB;

/**
 * The notices about money (plan-WP-13 decision 49). No text holds a sum, a doctor, a speciality or a health word: the phone may lie in
 * another hand. The link says which basket or payment; the page behind it asks for the access again. Whether the payer also gets an SMS
 * stands in Core\Notify\NoticeRules (`payment`, off until the office switches it on).
 *
 * About a payment only the payer is told, not the family. So no notice names the person it was paid for: it belongs to the payer, and
 * goes when the payer is deleted, not the person. Each event is told once. Called after the commit, never inside a transaction of money.
 */
final class MoneyNotices
{
    public const string PAID = 'money.paid';

    /** The bank calls the payment risky, or gives no clear answer. The text says: do not pay again. */
    public const string CHECKING = 'money.checking';

    /** Another sum or currency came than ours. It buys nothing and goes back, so the text says that paying again is right. */
    public const string WRONG_SUM = 'money.wrong_sum';

    public const string REFUND_ON_ITS_WAY = 'money.refund_on_its_way';

    public const string REFUND_ARRIVED = 'money.refund_arrived';

    public const string REFUND_IN_WALLET = 'money.refund_in_wallet';

    /** The bank did not take it; we try again or give it another way. */
    public const string REFUND_DELAYED = 'money.refund_delayed';

    /** The office answered a request for a refund with no. */
    public const string REQUEST_ANSWERED = 'money.request_answered';

    public const string RECEIPT_READY = 'money.receipt_ready';

    /** Wallet money was sent back to the card or bKash number it came from. Money for an account is told as `security.wallet_payout_asked`. */
    public const string PAYOUT_SENT = 'money.wallet_payout_sent';

    public const string PAYOUT_PAID = 'money.wallet_payout_paid';

    public const string PAYOUT_REFUSED = 'money.wallet_payout_refused';

    /** It did not arrive, or came back: the money is in the wallet again. */
    public const string PAYOUT_BACK = 'money.wallet_payout_back';

    /** A colleague put something in, or took a mistake out. */
    public const string WALLET_CHANGED = 'money.wallet_changed';

    public const string DUE_ADDED = 'money.due_added';

    /** Paid by somebody else of the family. Whoever pays an own due has the notice of that payment. */
    public const string DUE_PAID = 'money.due_paid';

    public const string DUE_WAIVED = 'money.due_waived';

    public const string FOR_FINANCE_HELD = 'money.finance_held';

    public const string FOR_FINANCE_DIFFERENCE = 'money.finance_difference';

    public const string FOR_FINANCE_REQUEST = 'money.finance_request';

    public const string FOR_FINANCE_REFUND_STUCK = 'money.finance_refund_stuck';

    /** Today is a day of the payout plan, and agreed withdrawals stand in no batch. */
    public const string FOR_FINANCE_BATCH_DUE = 'money.finance_batch_due';

    /** To a doctor: once a day, however many shares became ready. */
    public const string EARNINGS_READY = 'doctor.earnings_ready';

    public const string WITHDRAWAL_APPROVED = 'doctor.withdrawal_approved';

    public const string WITHDRAWAL_REFUSED = 'doctor.withdrawal_refused';

    public const string WITHDRAWAL_PAID = 'doctor.withdrawal_paid';

    /** The bank did not pay it, or sent it back: the money is ready again. */
    public const string WITHDRAWAL_FAILED = 'doctor.withdrawal_failed';

    /** To a doctor who has left: that login opens no page any more, so these also go by SMS (NoticeRules). */
    public const string LAST_PAYOUT_AGREED = 'doctor.last_payout_agreed';

    public const string LAST_PAYOUT_PAID = 'doctor.last_payout_paid';

    public const string LAST_PAYOUT_FAILED = 'doctor.last_payout_failed';

    public function __construct(private readonly Notifier $notifier, private readonly DoctorPayees $doctors) {}

    /**
     * To the login that paid this basket.
     *
     * @param  string  $event  the id of what happened: the payment, the refund, the request, the paper. The same one is told once.
     */
    public function payer(string $checkoutId, string $key, string $event): void
    {
        $this->send(Checkout::query()->whereKey($checkoutId)->pluck('payer_user_id')->all(), $key, new NotificationLink('checkout', $checkoutId), $event, new MessageAbout('checkout', $checkoutId));
    }

    /** To the login of a doctor. No sum and no consult: their page of earnings shows it behind the login. */
    public function doctor(string $doctorId, string $key, string $event): void
    {
        $doctor = $this->doctors->of([$doctorId])[$doctorId] ?? null;
        if ($doctor !== null) {
            $key = $doctor->hasLeft ? self::afterLeaving($key) : $key;
            // "Your earnings are ready" helps nobody who cannot ask for them.
            $key === null || $this->send([$doctor->userId], $key, new NotificationLink('doctor_earnings', $doctorId), $event);
        }
    }

    /**
     * To the owner of a wallet or of a due, in the app alone.
     *
     * @param  string  $event  the id of the payout, the change or the due; the page behind the link is the wallet
     * @param  'wallet_payout'|'wallet_adjustment'|'patient_due'  $type
     */
    public function wallet(string $userId, string $key, string $event, string $type = 'wallet_payout'): void
    {
        $this->send([$userId], $key, new NotificationLink($type, $event), $event);
    }

    /**
     * To every staff account that works and holds this permission.
     *
     * @param  string|null  $event  null: it can happen once to the thing of the link
     */
    public function finance(string $permission, string $key, NotificationLink $link, ?string $event = null): void
    {
        $this->send(DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(static fn ($q) => $q->selectRaw('1')->from('user_roles as ur')
                ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->where('p.key', $permission))
            ->pluck('u.id')->all(), $key, $link, $event ?? $link->id);
    }

    /** @param array<array-key, string> $userIds */
    private function send(array $userIds, string $key, NotificationLink $link, string $event, ?MessageAbout $about = null): void
    {
        foreach (User::query()->whereIn('id', $userIds)->orderBy('id')->get() as $user) {
            // The money has moved already: a notice that fails is written down and spoils nothing.
            rescue(function () use ($user, $key, $link, $event, $about): void {
                try {
                    $this->notifier->notify($user, $key, [], $link, once: "{$key}:{$event}:{$user->id}", about: $about);
                } catch (TemplateNotFound) {
                    // Not seeded yet.
                }
            });
        }
    }

    /** The words for a doctor who has left; null: such a doctor does not hear of it. */
    private static function afterLeaving(string $key): ?string
    {
        return match ($key) {
            self::WITHDRAWAL_APPROVED => self::LAST_PAYOUT_AGREED,
            self::WITHDRAWAL_PAID => self::LAST_PAYOUT_PAID,
            self::WITHDRAWAL_REFUSED, self::WITHDRAWAL_FAILED => self::LAST_PAYOUT_FAILED,
            default => null,
        };
    }
}
