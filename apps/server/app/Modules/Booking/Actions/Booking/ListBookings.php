<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Booking;

use App\Core\Audit\AccessLogger;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Doctors\Support\FreeSlots;
use Illuminate\Database\Eloquent\Builder;

/**
 * "My consults" of one person (FR-BKG-02), as this viewer may see them: the coming ones soonest first, what is over newest first, by
 * the start of the consult. A consult is coming until its time is over, and while its call runs. Whoever reads the list of somebody
 * else leaves a line in the access log for each consult on the page.
 *
 * A booking without a start waits in the line for an instant doctor (WP-12b) and is not in this list.
 */
final class ListBookings
{
    public const string UPCOMING = 'upcoming';

    public const string PAST = 'past';

    public function __construct(private readonly BookingAccess $access, private readonly AccessLogger $accessLog, private readonly Clock $clock) {}

    /**
     * @param  self::UPCOMING|self::PAST  $tab
     * @return Paginated<Booking>
     */
    public function handle(User $viewer, string $personId, string $tab, ListQuery $list): Paginated
    {
        $basis = $this->access->reader($viewer, $personId);
        $page = $tab === self::PAST
            ? $list->defaultSort('-scheduled_start')->cursor($this->access->visible($viewer, $personId)->whereNotNull('bookings.scheduled_start')->whereNot($this->isComing(...)))
            : $list->defaultSort('scheduled_start')->cursor($this->ahead($viewer, $personId));
        if ($basis !== PersonBasis::Own) {
            $this->accessLog->logMany(array_map(fn (Booking $one): array => ['person' => $personId, 'subject' => $one], $page->data), PersonAccess::accessBasis($basis));
        }

        return $page;
    }

    /**
     * The coming ones as this viewer may see them, in no order yet; 404 for who may not read them. Whoever calls it writes the access log.
     *
     * @return Builder<Booking>
     */
    public function coming(User $viewer, string $personId): Builder
    {
        $this->access->reader($viewer, $personId);

        return $this->ahead($viewer, $personId);
    }

    /** @return Builder<Booking> */
    private function ahead(User $viewer, string $personId): Builder
    {
        return $this->access->visible($viewer, $personId)->whereNotNull('bookings.scheduled_start')->where($this->isComing(...));
    }

    /** @param  Builder<Booking>  $bookings */
    private function isComing(Builder $bookings): void
    {
        $now = FreeSlots::text($this->clock->now());
        $bookings->where('bookings.status', BookingStatus::InCall->value)
            ->orWhere(fn (Builder $ahead) => $ahead->whereIn('bookings.status', BookingStatus::AHEAD)
                ->whereExists(fn ($time) => $time->selectRaw('1')->from('slots')->whereColumn('slots.id', 'bookings.slot_id')->whereRaw('slots.ends_at > ?::timestamptz', [$now])));
    }
}
