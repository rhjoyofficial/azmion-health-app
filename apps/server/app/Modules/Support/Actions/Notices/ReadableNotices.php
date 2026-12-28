<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Notices;

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Support\SeenPeople;
use App\Modules\Booking\Support\NoticedBookings;
use App\Modules\Support\Messages\LoginThatPaid;
use App\Modules\Vault\Support\NoticedShares;
use Illuminate\Support\Str;

/**
 * Which notices may this login still read whole (plan-WP-15 decision 16)? Every other one shows its title and its time, without text
 * and link. Asked at every reading, by what the notice is ABOUT, with the rights of today:
 *
 * - `booking.*`: NoticedBookings;
 * - `payment.*`: the login that paid (LoginThatPaid);
 * - the two notices about shared papers: NoticedShares;
 * - `accounts.*` about a person: whoever may still see that person, and for the news of the family itself also who lives in it (SeenPeople);
 * - `security.*`, `staff.*`, and `accounts.*`, `doctor.*` and `system.*` that name no person: the login itself.
 *
 * Everything else is closed: a key that nobody has thought of, a thing of an unknown type, a person who was erased. A package with
 * new notices adds its line here (NoticeStillSeenTest says so).
 */
final class ReadableNotices
{
    private const string SHARE_RECEIVED = 'vault.share.received';

    private const string SHARE_STARTED = 'vault.share.started';

    public function __construct(
        private readonly SeenPeople $people,
        private readonly NoticedBookings $bookings,
        private readonly LoginThatPaid $payer,
        private readonly NoticedShares $shares,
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
        foreach ($notices as $notice) {
            if (self::area($notice) === 'booking') {
                $booked[$notice->data['id'] ?? ''] = $notice->person_id;
            } elseif ($notice->person_id !== null && $notice->template_key === self::SHARE_RECEIVED) {
                $shared[$notice->person_id] = $notice->person_id;
            } elseif ($notice->person_id !== null && in_array($notice->template_key, SeenPeople::FAMILY_NEWS, true) && ! $this->people->has($reader, $notice->person_id)) {
                $family[$notice->person_id] = $notice->person_id;
            }
        }
        $booked = $this->bookings->of($reader, $booked);
        $family = $this->people->inFamily($reader, array_values($family));
        $paid = $this->payer->paidBy($reader->id, self::paidThings($notices));
        $shared = $this->shares->received($reader, array_values($shared));

        $readable = [];
        foreach ($notices as $notice) {
            $opens = match (self::area($notice)) {
                'booking' => $booked[$notice->data['id'] ?? ''] ?? null,
                'payment' => in_array($notice->data['id'] ?? null, $paid[$notice->data['type'] ?? ''] ?? [], true) ? true : null,
                'accounts' => $notice->person_id === null || $this->people->has($reader, $notice->person_id)
                    || (in_array($notice->person_id, $family, true) && in_array($notice->template_key, SeenPeople::FAMILY_NEWS, true)) ? true : null,
                'vault' => $notice->person_id !== null && match ($notice->template_key) {
                    self::SHARE_RECEIVED => in_array($notice->person_id, $shared, true),
                    self::SHARE_STARTED => $this->shares->started($reader, $notice->person_id),
                    default => false,
                } ? true : null,
                'security', 'staff' => true,
                'doctor', 'system' => $notice->person_id === null ? true : null,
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
        if (($type !== null && ! NoticeAddresses::knows($type)) || $area === false || ($area === 'booking') !== ($type === 'booking')
            || ($type !== null && ! Str::isUuid($notice->data['id'] ?? null))) {
            return null;
        }

        return $area;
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
            if (self::area($notice) === 'payment' && isset($notice->data['type'], $notice->data['id'])) {
                $things[$notice->data['type']][] = $notice->data['id'];
            }
        }

        return $things;
    }
}
