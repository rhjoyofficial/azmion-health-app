<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Earnings;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Contracts\ConsultEnds;
use App\Modules\Payments\Models\DoctorEarning;
use Illuminate\Database\Eloquent\Collection;

/**
 * Gives a share its day of release (plan-WP-13 decision 37): `payouts.earnings_hold_days` after the consult was earned. Nothing moves in the
 * books here, and ReleaseEarning asks again on the day itself. A share of a doctor who did not come gets no day: once the refund of the rule is
 * through, it is marked for two people (LeftShare).
 */
final readonly class PlanReleases
{
    public const int AT_ONCE = 200;

    public function __construct(private ConsultEnds $ends, private BookingDebts $bookings, private SettingsService $settings, private Clock $clock) {}

    /** @return int how many shares got a day */
    public function handle(): int
    {
        $days = $this->settings->int('payouts.earnings_hold_days');
        $planned = 0;
        $after = null;
        do {
            // Behind the last one: a consult whose outcome nobody settled stays in this list, and must not stand in front of the others.
            $rows = DoctorEarning::query()->where('kind', 'consult')->whereNull('released_at')->whereNull('release_at')->whereColumn('share_taka', '>', 'clawed_back_taka')
                ->when($after !== null, static fn ($query) => $query->where('id', '>', $after))->orderBy('id')->limit(self::AT_ONCE)->get(['id', 'booking_id', 'needs_decision_at']);
            $bookingIds = array_values($rows->pluck('booking_id')->map(strval(...))->all());
            $earned = $this->ends->of($bookingIds);
            $this->mark($rows, $this->ends->doctorAbsent($bookingIds));
            foreach ($rows as $row) {
                $at = $earned[(string) $row->booking_id] ?? null;
                if ($at !== null) {
                    $planned += DoctorEarning::query()->whereKey($row->id)->whereNull('released_at')->whereNull('release_at')->update(['release_at' => $at->addDays($days)]);
                }
            }
            $after = $rows->last()?->id;
        } while ($rows->count() === self::AT_ONCE);

        return $planned;
    }

    /**
     * @param  Collection<int, DoctorEarning>  $rows
     * @param  list<string>  $absent  bookings
     */
    private function mark(Collection $rows, array $absent): void
    {
        foreach ($rows->whereIn('booking_id', $absent)->whereNull('needs_decision_at') as $row) {
            if (! $this->bookings->isAnyWaiting([(string) $row->booking_id])) {
                DoctorEarning::query()->whereKey($row->id)->whereNull('needs_decision_at')->update(['needs_decision_at' => $this->clock->now()]);
            }
        }
    }
}
