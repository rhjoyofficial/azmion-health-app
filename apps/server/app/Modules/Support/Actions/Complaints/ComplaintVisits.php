<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\Doctors\Support\DoctorRows;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The visits a complaint can name (plan-WP-15 decisions 26, 27 and 29): for whoever files, the own ones; for our people, one by its number.
 * A visit is its booking, and its consult when there is one.
 */
final class ComplaintVisits
{
    private const int NEWEST = 20;

    /** Nothing was agreed yet, so there is nothing to complain about. */
    private const array NO_VISIT = [BookingStatus::PendingPayment->value, BookingStatus::Expired->value];

    public function __construct(private readonly BookingAccess $access, private readonly PeopleLists $people, private readonly ConsultFacts $consults) {}

    /** @return list<array{id: string, at: string|null, doctor: string|null, person: string|null}> the newest first */
    public function choices(User $filer): array
    {
        $rows = self::visits()->orderByDesc('created_at')->orderByDesc('id')->limit(self::NEWEST);
        if ($filer->account_kind === 'doctor') {
            $rows->whereIn('doctor_id', DoctorRows::ownIds($filer));
        } else {
            $rows->whereIn('person_id', array_column($this->people->pickable($filer), 'personId'));
        }
        $rows = array_values(array_filter($rows->get()->all(), fn (Booking $one): bool => $this->mayName($filer, $one)));

        return $this->described($rows, $filer->account_kind !== 'doctor');
    }

    /** The visit that whoever files has chosen; null: it is none of theirs. */
    public function ofFiler(User $filer, string $bookingId): ?Booking
    {
        $booking = self::visits()->find($bookingId);

        return $booking !== null && $this->mayName($filer, $booking) ? $booking : null;
    }

    /**
     * For our people: the visit with this number, to look at before it is added for good.
     *
     * @param  string|null  $personId  the person whom the complaint names
     * @return array{id: string, at: string|null, doctor: string|null, person: string|null}|null
     */
    public function byNumber(string $number, ?string $personId): ?array
    {
        $booking = Booking::query()->where('number', strtoupper(trim($number)))->when($personId !== null, fn ($q) => $q->where('person_id', $personId))->first();

        return $booking === null ? null : $this->described([$booking], true)[0];
    }

    /** @return array{id: string, at: string|null, doctor: string|null, person: string|null}|null */
    public function one(?string $bookingId): ?array
    {
        $booking = $bookingId === null ? null : Booking::query()->find($bookingId);

        return $booking === null ? null : $this->described([$booking], false)[0];
    }

    public function consultOf(string $bookingId): ?string
    {
        return $this->consults->of($bookingId)['id'] ?? null;
    }

    /** With how many people the doctor spoke on the day of this visit: with one or two they can guess who asks (decision 29). */
    public function onThatDay(string $bookingId): ?int
    {
        $booking = Booking::query()->find($bookingId, ['id', 'doctor_id', 'scheduled_start', 'created_at']);
        if ($booking?->doctor_id === null) {
            return null;
        }
        $day = $booking->scheduled_start ?? $booking->created_at;

        return DB::table('bookings')->where('doctor_id', $booking->doctor_id)->whereNotIn('status', [...self::NO_VISIT, BookingStatus::Cancelled->value])
            ->whereRaw('coalesce(scheduled_start, created_at) >= ?', [DhakaTime::dayStart($day)])->whereRaw('coalesce(scheduled_start, created_at) < ?', [DhakaTime::dayEnd($day)])->count();
    }

    /** @return Builder<Booking> */
    private static function visits(): Builder
    {
        return Booking::query()->whereNotIn('status', self::NO_VISIT);
    }

    private function mayName(User $filer, Booking $booking): bool
    {
        if ($filer->account_kind === 'doctor') {
            return $booking->doctor_id !== null && DoctorRows::ownIds($filer)->where('id', $booking->doctor_id)->exists();
        }

        return $this->access->isSide($filer, $booking->person_id) && $this->access->sees($filer, $booking);
    }

    /**
     * @param  list<Booking>  $bookings
     * @return list<array{id: string, at: string|null, doctor: string|null, person: string|null}>
     */
    private function described(array $bookings, bool $withPerson): array
    {
        $doctors = DB::table('doctors')->whereIn('id', array_column($bookings, 'doctor_id'))->pluck('full_name', 'id');
        $people = $withPerson ? DB::table('persons')->whereIn('id', array_column($bookings, 'person_id'))->pluck('display_name', 'id') : [];

        return array_map(fn (Booking $one): array => [
            'id' => $one->id, 'at' => $one->scheduled_start?->toIso8601ZuluString(), 'doctor' => $doctors[$one->doctor_id] ?? null, 'person' => $people[$one->person_id] ?? null,
        ], $bookings);
    }
}
