<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Notices;

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SeenPeople;
use App\Modules\Booking\Support\NoticedBookings;
use App\Modules\Calls\Support\NoticedCalls;
use App\Modules\DoctorPortal\Support\OwnSideChats;
use App\Modules\Prescriptions\Support\NoticedConsults;
use App\Modules\Prescriptions\Support\NoticedPrescriptions;
use App\Modules\Prescriptions\Support\NoticedReports;
use App\Modules\Services\Support\NoticedOrders;
use App\Modules\Services\Support\OrderNotices;
use App\Modules\Support\Messages\LoginThatPaid;
use App\Modules\Support\Support\OwnComplaint;
use App\Modules\Vault\Support\NoticedAlerts;
use App\Modules\Vault\Support\NoticedShares;
use App\Modules\Vault\Support\VaultNotices;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Which notices may this login still read whole (plan-WP-15 decision 16)? Every other one shows its title and its time, without text
 * and link. Asked at every reading, by what the notice is ABOUT, with the rights of today:
 *
 * - `booking.*`, and `consult.*` that leads to a booking: NoticedBookings; `consult.*` that leads to the consult: its doctor (NoticedConsults);
 * - `payment.*` and `money.*`: the login whose money it is (LoginThatPaid); `money.finance_*`: staff who may open its page today;
 * - `call.*` that leads to a consult: whoever may see the consults of the person; `recording.*`: whoever may see the recordings; and not
 *   a consult that was hidden from them (NoticedCalls);
 * - the notices about shared papers, and about a report that a lab took back: NoticedShares; about a dangerous value: NoticedAlerts;
 * - `accounts.*` about a person: whoever may still see that person, and for the news of the family itself also who lives in it (SeenPeople);
 * - `order.*`: whoever may open that order on the page it leads to, the patient's side or the partner (NoticedOrders);
 * - `complaint.*`: whoever may read our answer to it (OwnComplaint);
 * - `support.*`: the login that wrote to us;
 * - `review.*`: whoever sees the person of the consult;
 * - `security.*`, `staff.*`, and `accounts.*`, `call.*`, `doctor.*`, `files.*`, `perks.*` and `system.*` that name no person: the login itself.
 *
 * Everything else is closed: a key that nobody has thought of, a thing of an unknown type, a person who was erased. A package with
 * new notices adds its line here (NoticeStillSeenTest says so).
 */
final class ReadableNotices
{
    private const string SHARE_RECEIVED = 'vault.share.received';

    private const string SHARE_STARTED = 'vault.share.started';

    private const string FOR_FINANCE = 'money.finance_';

    /** The right behind the page that a notice for finance leads to. */
    private const array FINANCE_RIGHTS = [
        'payment' => 'payments.ledger.read', 'money_difference' => 'payments.reconciliation.run', 'refund_request' => 'payments.refunds.issue',
        'withdrawal_request' => 'payments.withdrawals.decide', 'wallet_payout' => 'payments.balances.adjust',
    ];

    public function __construct(
        private readonly SeenPeople $people,
        private readonly NoticedBookings $bookings,
        private readonly LoginThatPaid $payer,
        private readonly NoticedShares $shares,
        private readonly NoticedConsults $consults,
        private readonly NoticedCalls $calls,
        private readonly NoticedPrescriptions $prescriptions,
        private readonly NoticedReports $reports,
        private readonly OwnSideChats $chats,
        private readonly NoticedOrders $orders,
        private readonly NoticedAlerts $alerts,
        private readonly OwnComplaint $complaints,
    ) {}

    /**
     * @param  list<Notification>  $notices
     * @return array<string, bool> id of the notice; missing: the title only; true: what it is about can be opened too
     */
    public function of(User $reader, array $notices): array
    {
        $this->people->readAhead($reader, array_values(array_unique(array_filter(array_map(fn (Notification $notice): ?string => $notice->person_id, $notices)))));
        $booked = [];
        $family = [];
        $shared = [];
        $asked = [];
        $recorded = [];
        $rooms = [];
        $dangers = [];
        foreach ($notices as $notice) {
            if (str_starts_with($notice->template_key, self::FOR_FINANCE)) {
                $asked[$notice->data['type'] ?? ''] = true;
            } elseif (self::area($notice) === 'recording') {
                $recorded[$notice->data['id'] ?? ''] = $notice->person_id;
            } elseif (self::isAboutRoom($notice)) {
                $rooms[$notice->data['id'] ?? ''] = $notice->person_id;
            } elseif (self::isAboutDanger($notice)) {
                $dangers[$notice->data['id'] ?? ''] = $notice->person_id;
            } elseif (self::isAboutBooking($notice)) {
                $booked[$notice->data['id'] ?? ''] = $notice->person_id;
            } elseif ($notice->person_id !== null && $notice->template_key === self::SHARE_RECEIVED) {
                $shared[$notice->person_id] = $notice->person_id;
            } elseif ($notice->person_id !== null && in_array($notice->template_key, SeenPeople::FAMILY_NEWS, true) && ! $this->people->has($reader, $notice->person_id)) {
                $family[$notice->person_id] = $notice->person_id;
            }
        }
        $booked = $this->bookings->of($reader, $booked);
        $written = $this->consults->of($reader, self::consults($notices));
        $papers = $this->prescriptions->of($reader, self::idsOf($notices, 'prescription'));
        $reports = $this->reports->of($reader, self::idsOf($notices, 'report'));
        $chats = $this->chats->readable($reader, self::idsOf($notices, 'doctor_chat', 'chat'));
        $orders = [
            OrderNotices::ORDER => $this->orders->ofSide($reader, self::idsOf($notices, OrderNotices::ORDER, 'order')),
            OrderNotices::PARTNER_ORDER => $this->orders->ofPartner($reader, self::idsOf($notices, OrderNotices::PARTNER_ORDER, 'order')),
        ];
        $recorded = $this->calls->of($reader, $recorded, Scope::Recordings);
        $rooms = $this->calls->of($reader, $rooms, Scope::Consults);
        $dangers = $this->alerts->of($reader, $dangers);
        $complaints = $this->complaints->answeredTo($reader, self::idsOf($notices, 'complaint', 'complaint'));
        $family = $this->people->inFamily($reader, array_values($family));
        $paid = $this->payer->paidBy($reader->id, self::paidThings($notices));
        $shared = $this->shares->received($reader, array_values($shared));
        $finance = array_filter(array_intersect_key(self::FINANCE_RIGHTS, $asked), fn (string $right): bool => $reader->account_kind === 'staff' && Gate::forUser($reader)->allows($right));

        $readable = [];
        foreach ($notices as $notice) {
            $opens = match (self::isAboutDanger($notice) ? 'danger' : self::area($notice)) {
                'booking' => $booked[$notice->data['id'] ?? ''] ?? null,
                'consult' => self::isAboutBooking($notice) ? $booked[$notice->data['id'] ?? ''] ?? null
                    : (in_array($notice->data['id'] ?? null, $written, true) ? true : null),
                'prescription' => in_array($notice->data['id'] ?? null, match ($notice->data['type'] ?? null) {
                    'report' => $reports, 'consult_prescription' => $written, default => $papers,
                }, true) ? true : null,
                'chat' => in_array($notice->data['id'] ?? null, $chats, true) ? true : null,
                'recording' => in_array($notice->data['id'] ?? null, $recorded, true) ? true : null,
                'payment', 'money' => (str_starts_with($notice->template_key, self::FOR_FINANCE)
                    ? isset($finance[$notice->data['type'] ?? ''])
                    : in_array($notice->data['id'] ?? null, $paid[$notice->data['type'] ?? ''] ?? [], true)) ? true : null,
                'accounts' => $notice->person_id === null || $this->people->has($reader, $notice->person_id)
                    || (in_array($notice->person_id, $family, true) && in_array($notice->template_key, SeenPeople::FAMILY_NEWS, true)) ? true : null,
                'call' => (self::isAboutRoom($notice) ? in_array($notice->data['id'] ?? null, $rooms, true) : $notice->person_id === null) ? true : null,
                'complaint' => in_array($notice->data['id'] ?? null, $complaints, true) ? true : null,
                'danger' => in_array($notice->data['id'] ?? null, $dangers, true) ? true : null,
                'vault' => $notice->person_id !== null && match ($notice->template_key) {
                    self::SHARE_RECEIVED => in_array($notice->person_id, $shared, true),
                    self::SHARE_STARTED, VaultNotices::WITHDRAWN => $this->shares->started($reader, $notice->person_id),
                    VaultNotices::WITHDRAWN_DOCTOR => $this->shares->mayRead($reader),
                    default => false,
                } ? true : null,
                'order' => in_array($notice->data['id'] ?? null, $orders[$notice->data['type'] ?? ''] ?? [], true) ? true : null,
                // It says that a doctor wants another doctor to look: only who may answer it.
                'referral' => $notice->person_id !== null && $this->people->manages($reader, $notice->person_id) ? true : null,
                // The page that says who looked is for the own login and the managers of the family (EmergencyNotices::ended).
                'record' => $notice->person_id !== null && $this->people->manages($reader, $notice->person_id) ? true : null,
                // A health worker helps: only who decides for the patient, and can end it.
                'assist' => $notice->person_id !== null && $this->people->manages($reader, $notice->person_id) ? true : null,
                // "How was your consult?", while they may still see whose consult it was.
                'review' => $notice->person_id !== null && $this->people->has($reader, $notice->person_id) ? true : null,
                // A conversation belongs to the login that wrote it.
                'security', 'staff', 'support' => true,
                'doctor', 'files', 'perks', 'system' => $notice->person_id === null ? true : null,
                default => null,
            };
            if ($opens !== null) {
                $readable[$notice->id] = $opens;
            }
        }

        return $readable;
    }

    /** The first word of the key; nothing for a notice that leads to a thing we do not know, or to a booking without its id. */
    private static function area(Notification $notice): ?string
    {
        $type = $notice->data['type'] ?? null;
        $area = strstr($notice->template_key, '.', true);
        if (($type !== null && ! NoticeAddresses::knows($type)) || $area === false || ($area === 'booking' && $type !== 'booking') || ($type === 'booking' && ! in_array($area, ['booking', 'consult'], true))
            || ($area === 'referral') !== ($type === 'referral')
            || ($type !== null && ! Str::isUuid($notice->data['id'] ?? null))) {
            return null;
        }

        return $area;
    }

    /** The doctor rings, or is gone for a moment: it leads into the room. */
    private static function isAboutRoom(Notification $notice): bool
    {
        return self::area($notice) === 'call' && ($notice->data['type'] ?? null) === 'consult';
    }

    /** A dangerous value: to a doctor on duty, or to the patient's side. */
    private static function isAboutDanger(Notification $notice): bool
    {
        return self::area($notice) === 'vault' && ($notice->data['type'] ?? null) === 'critical_alert';
    }

    /** Also the news about a consult that leads the patient's side to its booking. */
    private static function isAboutBooking(Notification $notice): bool
    {
        return ($notice->data['type'] ?? null) === 'booking' && in_array(self::area($notice), ['booking', 'consult'], true);
    }

    /**
     * @param  list<Notification>  $notices
     * @return list<string>
     */
    private static function consults(array $notices): array
    {
        $about = array_filter($notices, fn (Notification $notice): bool => in_array(self::area($notice), ['consult', 'prescription'], true) && ($notice->data['type'] ?? null) === 'consult_prescription');

        return array_values(array_unique(array_filter(array_map(fn (Notification $notice): string => $notice->data['id'] ?? '', $about))));
    }

    /**
     * @param  list<Notification>  $notices
     * @param  string  $type  of the thing
     * @param  string  $area  the first word of the key
     * @return list<string>
     */
    private static function idsOf(array $notices, string $type, string $area = 'prescription'): array
    {
        $about = array_filter($notices, fn (Notification $notice): bool => self::area($notice) === $area && ($notice->data['type'] ?? null) === $type);

        return array_values(array_unique(array_map(fn (Notification $notice): string => (string) ($notice->data['id'] ?? ''), $about)));
    }

    /**
     * The things that the notices about money speak of.
     *
     * @param  list<Notification>  $notices
     * @return array<string, list<string>> type => ids
     */
    private static function paidThings(array $notices): array
    {
        $things = [];
        foreach ($notices as $notice) {
            if (in_array(self::area($notice), ['payment', 'money'], true) && isset($notice->data['type'], $notice->data['id'])) {
                $things[$notice->data['type']][] = $notice->data['id'];
            }
        }

        return $things;
    }
}
