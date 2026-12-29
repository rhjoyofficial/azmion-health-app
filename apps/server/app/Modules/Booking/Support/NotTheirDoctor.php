<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Accounts\Support\BesideThem;
use App\Modules\Booking\Contracts\OwnMoney;
use App\Modules\Booking\Models\Booking;
use Illuminate\Support\Facades\DB;

/**
 * The doctors who may never get this patient by "a doctor now": the patient, whoever booked or paid, and everybody on their side
 * (plan-WP-14, Interfaces). A doctor who could take the own family would be paid by the hour for it and could turn a discount into cash.
 */
final class NotTheirDoctor
{
    public function __construct(private readonly BesideThem $beside, private readonly OwnMoney $money) {}

    /**
     * @param  list<string>  $doctorIds
     * @return list<string> those of them who are on the side of this booking
     */
    public function of(Booking $booking, array $doctorIds): array
    {
        return $this->for($booking->person_id, [$booking->booked_by_user_id, ...$this->money->payersOf($booking->id)], $doctorIds);
    }

    /**
     * The same before anything is bought.
     *
     * @param  list<string>  $payers  user ids
     * @param  list<string>  $doctorIds
     * @return list<string>
     */
    public function for(string $personId, array $payers, array $doctorIds): array
    {
        /** @var array<string, string> $logins doctor id by user id */
        $logins = $doctorIds === [] ? [] : DB::table('doctors')->whereIn('id', $doctorIds)->pluck('id', 'user_id')->all();
        $close = $this->beside->among(array_map(strval(...), array_keys($logins)), array_values(array_unique($payers)), $personId);

        return array_values(array_map(static fn (string $login): string => $logins[$login], $close));
    }
}
