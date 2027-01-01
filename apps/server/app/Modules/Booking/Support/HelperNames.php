<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Models\User;
use App\Modules\Booking\Models\Booking;

/** Who helped with a booking, for the patient and the doctor (plan-WP-24 decision 24): on a booking made with help alone. */
final readonly class HelperNames
{
    public function __construct(private AccountDisplayName $names) {}

    /**
     * @param  list<Booking>  $bookings
     * @return array<string, string> by booking id; one read, and none when nobody helped
     */
    public function of(array $bookings): array
    {
        $helped = array_filter(array_column($bookings, 'assisted_by_user_id', 'id'));
        if ($helped === []) {
            return [];
        }
        $names = User::query()->whereKey(array_values(array_unique($helped)))->get()->mapWithKeys(fn (User $one): array => [$one->id => $this->names->for($one)])->all();

        return array_filter(array_map(static fn (string $id): ?string => $names[$id] ?? null, $helped));
    }
}
