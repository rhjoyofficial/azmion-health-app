<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Notify\MessageAbout;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\TemplateNotFound;
use App\Models\User;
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

    public const string FOR_FINANCE_HELD = 'money.finance_held';

    public const string FOR_FINANCE_DIFFERENCE = 'money.finance_difference';

    public const string FOR_FINANCE_REQUEST = 'money.finance_request';

    public const string FOR_FINANCE_REFUND_STUCK = 'money.finance_refund_stuck';

    public function __construct(private readonly Notifier $notifier) {}

    /**
     * To the login that paid this basket.
     *
     * @param  string  $event  the id of what happened: the payment, the refund, the request, the paper. The same one is told once.
     */
    public function payer(string $checkoutId, string $key, string $event): void
    {
        $this->send(Checkout::query()->whereKey($checkoutId)->pluck('payer_user_id')->all(), $key, new NotificationLink('checkout', $checkoutId), $event, new MessageAbout('checkout', $checkoutId));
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
}
