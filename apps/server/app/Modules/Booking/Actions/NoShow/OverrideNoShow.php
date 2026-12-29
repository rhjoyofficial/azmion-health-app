<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\NoShow;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Contracts\OwnMoney;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The office or finance overrules a no-show, with a reason and a new share (plan-WP-12 decision 42): login, booking, in this order.
 *
 * Only what is owed changes. The booking stays a no-show, and the record keeps what the rule found and the values it used. Once the money
 * is settled it is a refund like any other. More than the rule gives is a gift: BookingMoney tells the money module so, and above the
 * sum of one person a second one has to agree there.
 */
final class OverrideNoShow
{
    public function __construct(
        private readonly StillSignedIn $signedIn,
        private readonly OwnMoney $ownMoney,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'doctor'|'patient'  $party  whose record is overruled
     *
     * @throws AuthorizationException without the key, or for a role that does not read the pages of the office
     * @throws AuthenticationException the login was locked or signed out
     * @throws NotFoundHttpException no such booking, or no no-show of this party
     * @throws BookingProblem no_show_settled, own_money (409)
     */
    public function handle(User $staff, string $bookingId, string $party, int $refundBp, string $reason): void
    {
        Gate::forUser($staff)->authorize(BookingPermissions::NO_SHOW_OVERRIDE);
        Gate::forUser($staff)->authorize('readOffice', Booking::class);
        if (! Str::isUuid($bookingId)) {
            throw new NotFoundHttpException;
        }
        DB::transaction(function () use ($staff, $bookingId, $party, $refundBp, $reason): void {
            $this->signedIn->assert($staff->id);
            // Written without a change: a row that is only locked does not stop the later one at REPEATABLE READ.
            DB::update('UPDATE bookings SET updated_at = updated_at WHERE id = ?', [$bookingId]);
            $booking = Booking::query()->find($bookingId) ?? throw new NotFoundHttpException;
            $record = NoShowRecord::query()->where('booking_id', $booking->id)->where('party', $party)->first() ?? throw new NotFoundHttpException;
            if ($booking->refund_settled_at !== null) {
                throw new BookingProblem('no_show_settled');
            }
            if ($this->ownMoney->isOwn($staff, $booking->id)) {
                throw new BookingProblem('own_money');
            }
            // A consult that cost nothing owes nothing, whatever the share: only the record is put right.
            $owes = $booking->refund_decided_at !== null;
            $before = ['refund_bp' => $booking->refund_bp, 'overridden_at' => $record->overridden_at, 'overridden_by' => $record->overridden_by];
            if ($owes) {
                $booking->forceFill(['refund_bp' => $refundBp])->save();
            }
            $who = ['overridden_at' => $this->clock->now(), 'overridden_by' => $staff->id];
            $record->forceFill([...$who, 'override_reason' => $reason])->save();
            $this->audit->audit('booking.no_show_overridden', $booking, $before, ['refund_bp' => $booking->refund_bp, ...$who], $reason);
        }, 3);
    }
}
