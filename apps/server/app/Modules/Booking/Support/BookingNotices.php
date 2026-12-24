<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\TemplateNotFound;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Support\DoctorDisplayName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The notices about bookings (plan-WP-12 decision 49), in the app only until WP-15. No template holds a health word, the
 * speciality, a price or a reason: a doctor's name, a date and a time, and a link that asks for the access again.
 *
 * They are sent after the commit, never by a rolled back change, and who gets them is worked out at that moment (PersonSide):
 * `booked_by_user_id` may be a caregiver whose access has ended.
 */
final class BookingNotices
{
    public const string CONFIRMED = 'booking.confirmed';

    public const string PAID_TOO_LATE = 'booking.paid_too_late';

    public const string MOVED = 'booking.moved';

    public const string CANCELLED = 'booking.cancelled';

    public const string DOCTOR_CANNOT_COME = 'booking.doctor_cannot_come';

    public const string FOR_DOCTOR_NEW = 'booking.doctor_new';

    public const string FOR_DOCTOR_MOVED = 'booking.doctor_moved';

    public const string FOR_DOCTOR_CANCELLED = 'booking.doctor_cancelled';

    /** To the office: a patient has to be called. */
    public const string FOR_OFFICE_DOCTOR_OUT = 'booking.office_doctor_out';

    public function __construct(
        private readonly Notifier $notifier,
        private readonly PersonSide $side,
        private readonly BookingAccess $access,
        private readonly DoctorDisplayName $doctors,
    ) {}

    /**
     * To everybody on the patient's side who may see this booking, asked when it leaves: the notice names the doctor, so nobody gets
     * it from whom the consult is hidden. $at: the time the notice speaks of, when it is not the time of the booking now.
     */
    public function patient(Booking $booking, string $key, ?CarbonImmutable $at = null): void
    {
        $values = $this->values($booking, $at);
        $this->later(fn (): array => User::query()->whereIn('id', $this->side->userIds($booking->person_id, Scope::Bookings))->get()
            ->reject(fn (User $one): bool => $this->access->isHiddenFrom($one, $booking))->modelKeys(), $booking, $key, $values, $booking->person_id);
    }

    /** To the doctor of the booking. */
    public function doctor(Booking $booking, string $key, ?CarbonImmutable $at = null): void
    {
        $values = $this->values($booking, $at);
        $this->later(fn (): array => array_filter([self::loginOf($booking->doctor_id)]), $booking, $key, $values);
    }

    /** To the staff who may read the list of bookings and cancel one. */
    public function office(Booking $booking, string $key): void
    {
        $values = $this->values($booking, null);
        $this->later(fn (): array => DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('user_roles as ur')
                ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->where('p.key', BookingPermissions::CHANGE))
            ->orderBy('u.id')->pluck('u.id')->all(), $booking, $key, $values);
    }

    /**
     * @param  callable(): array<array-key, string>  $to
     * @param  array<string, string>  $values
     */
    private function later(callable $to, Booking $booking, string $key, array $values, ?string $personId = null): void
    {
        $link = new NotificationLink('booking', $booking->id);
        DB::afterCommit(function () use ($to, $key, $values, $link, $personId): void {
            foreach (User::query()->whereIn('id', $to())->orderBy('id')->get() as $user) {
                try {
                    $this->notifier->notify($user, $key, $values, $link, $personId);
                } catch (TemplateNotFound) {
                    // Not seeded yet: the change itself stands.
                }
            }
        });
    }

    /** @return array{doctor: string, date: string, time: string} */
    private function values(Booking $booking, ?CarbonImmutable $at): array
    {
        $login = self::loginOf($booking->doctor_id);
        $start = $at ?? $booking->scheduled_start;
        $local = $start === null ? null : DhakaTime::toDhaka($start);

        return [
            'doctor' => $login === null ? '' : ($this->doctors->namesFor([$login])[$login] ?? ''),
            'date' => $local === null ? '' : DateFormat::date($local),
            'time' => $local === null ? '' : DateFormat::time($local),
        ];
    }

    private static function loginOf(?string $doctorId): ?string
    {
        return $doctorId === null ? null : DB::table('doctors')->where('id', $doctorId)->value('user_id');
    }
}
