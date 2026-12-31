<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Services\Models\PartnerUser;
use App\Modules\Services\Models\ServiceOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Who hears of an order at a partner (plan-WP-22 decisions 14 and 24), written with the change it tells of. No text names a test, a medicine,
 * a person or a sum: the page behind the link does, and asks for the right again. Which one also goes as SMS stands in NoticeRules.
 */
final class OrderNotices
{
    public const string ACCEPTED = 'order.accepted';

    /** It will not take place, and the patient did not leave it. */
    public const string ENDED = 'order.ended';

    public const string REPORT = 'order.report_added';

    /** A pharmacy has named its price and waits for the payment. */
    public const string PRICED = 'order.priced';

    /** To the partner. */
    public const string CAME_IN = 'order.came_in';

    public const string WAITING = 'order.waiting';

    public const string STOPPED = 'order.stopped';

    /** The price of the pharmacy is paid: it can pack. */
    public const string PAID = 'order.paid';

    /** The type of the thing for the patient's side, and for the partner. The notices write the words themselves, so that a test can read them. */
    public const string ORDER = 'service_order';

    public const string PARTNER_ORDER = 'partner_order';

    public function __construct(private readonly Notifier $notifier, private readonly PersonSide $side, private readonly Clock $clock) {}

    /**
     * To everybody on the patient's side who may see the order. One of them also gets the SMS.
     *
     * @param  string|null  $event  what makes this one another than the last; null: it can happen once to an order
     */
    public function patient(ServiceOrder $order, string $key, ?string $event = null): void
    {
        $side = $this->side->userIds($order->person_id, Scope::Bookings);
        if ($order->kind === OrderAccess::MEDICINE) {
            $side = array_values(array_intersect($side, $this->side->userIds($order->person_id, Scope::Prescriptions)));
        }
        $texted = BookingNotices::whoIsTexted(DB::table('persons')->where('id', $order->person_id)->value('user_id'), $order->ordered_by, $side);
        // A visit of this morning is worth waking somebody for; a time that has gone by is no reason to hold the SMS back.
        $visit = $order->wanted_from?->greaterThan($this->clock->now()) === true ? $order->wanted_from : null;
        foreach (User::query()->whereIn('id', $side)->orderBy('id')->get() as $user) {
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($user, $key, link: new NotificationLink('service_order', $order->id), personId: $order->person_id,
                once: implode(':', [$key, $event ?? $order->id, $user->id]), validUntil: $visit, about: new MessageAbout('service_order', $order->id), withSms: $user->id === $texted));
        }
    }

    /** To every login that works for the partner. It names no person, so the notice belongs to none. */
    public function partner(ServiceOrder $order, string $key, ?CarbonImmutable $validUntil = null): void
    {
        $logins = PartnerUser::query()->select('user_id')->where('partner_id', $order->partner_id)->whereNull('revoked_at');
        foreach (User::query()->whereIn('id', $logins)->where('status', 'active')->orderBy('id')->get() as $user) {
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($user, $key, link: new NotificationLink('partner_order', $order->id),
                once: "{$key}:{$order->id}:{$user->id}", validUntil: $validUntil, about: new MessageAbout('partner_order', $order->id)));
        }
    }
}
