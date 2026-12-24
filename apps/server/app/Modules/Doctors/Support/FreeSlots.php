<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Contracts\SlotOffer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The free times of one doctor as booking may sell them (plan-WP-12 decision 12): open, of a doctor who is listed now
 * (ListedDoctors), inside `booking.max_days_ahead`, and starting later than the end of a hold taken now, because a time that
 * begins before the patient could finish paying is no offer. It names no price: a time whose FeeLookup answer is null is not
 * sold either. Nothing here is cached and nothing is locked: SlotDesk::hold() asks the same again when the patient picks.
 */
final class FreeSlots
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly ListedDoctors $listed,
    ) {}

    /**
     * @param  'video'|'audio'|null  $mode  only times of this type; null for all
     * @return list<SlotOffer> by start
     */
    public function of(string $doctorId, CarbonImmutable $from, CarbonImmutable $to, ?string $mode = null): array
    {
        $now = $this->clock->now();
        [$listed, $values] = $this->listed->rule();
        $rows = DB::select('SELECT '.self::COLUMNS." FROM slots s JOIN doctors d ON d.id = s.doctor_id
             WHERE s.doctor_id = ?::uuid AND s.status = 'open' AND s.starts_at > ?::timestamptz AND s.starts_at >= ?::timestamptz AND s.starts_at < ?::timestamptz"
            .($mode === null ? '' : ' AND s.modes @> ARRAY[?]::text[]')." AND {$listed} ORDER BY s.starts_at",
            [$doctorId, self::text($this->earliestStart($now)), self::text($from), self::text(min($to, $this->lastDayEnds($now))), ...($mode === null ? [] : [$mode]), ...$values]);

        return array_map(self::offer(...), array_values($rows));
    }

    /**
     * What is still free with the doctor of this time on its Dhaka day: the answer to somebody whose time was just taken.
     *
     * @param  'video'|'audio'  $mode
     * @return list<SlotOffer>
     */
    public function onDayOf(string $slotId, string $mode): array
    {
        $row = DB::selectOne("SELECT doctor_id, to_char(starts_at AT TIME ZONE 'Asia/Dhaka', 'YYYY-MM-DD') AS day FROM slots WHERE id = ?::uuid", [$slotId]);

        return $row === null ? [] : $this->of($row->doctor_id, DhakaTime::dayStart($row->day), DhakaTime::dayEnd($row->day), $mode);
    }

    /** A time sold now must start after this moment: the end of a hold taken now. */
    public function earliestStart(CarbonImmutable $now): CarbonImmutable
    {
        return $now->addMinutes($this->settings->int('booking.hold_minutes'));
    }

    /** The end of the last Dhaka day that can be booked. */
    public function lastDayEnds(CarbonImmutable $now): CarbonImmutable
    {
        return DhakaTime::dayEnd(DhakaTime::toDhaka($now)->addDays($this->settings->int('booking.max_days_ahead'))->format('Y-m-d'));
    }

    /** What offer() needs of the row `s`. */
    public const string COLUMNS = "s.id, s.doctor_id, s.speciality_id, to_json(s.modes) AS modes,
        to_char(s.starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS starts_at, to_char(s.ends_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS ends_at";

    /** @param  \stdClass  $row  one row with COLUMNS */
    public static function offer(object $row): SlotOffer
    {
        /** @var list<string> $modes */
        $modes = json_decode($row->modes, true, flags: JSON_THROW_ON_ERROR);

        return new SlotOffer($row->id, $row->doctor_id, CarbonImmutable::parse($row->starts_at, 'UTC'), CarbonImmutable::parse($row->ends_at, 'UTC'), $modes, $row->speciality_id);
    }

    public static function text(CarbonImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s.uP');
    }
}
