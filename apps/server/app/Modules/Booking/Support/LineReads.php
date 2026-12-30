<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Database\Casts\PgArray;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use Illuminate\Support\Facades\DB;

/**
 * "Who saw my data" for the pages of the line (spec/03 section 8.7). They ask again every ten seconds, so the same reader of the same
 * patient is written once in a quarter of an hour: a line for every look would bury the other readers on the page of the patient. The
 * server decides that from the log itself; nothing the browser sends can keep a line out.
 */
final class LineReads
{
    private const int ONE_LOOK_MINUTES = 15;

    public function __construct(private readonly AccessLogger $access, private readonly Clock $clock) {}

    /** @param  array<string, string>  $shown  person id by booking id */
    public function log(User $reader, array $shown, AccessBasis $basis): void
    {
        if ($shown === []) {
            return;
        }
        $known = DB::table('access_logs')->whereRaw('person_id = ANY (?::uuid[])', [PgArray::literal(array_values(array_unique($shown)))])
            ->whereRaw('occurred_at > ?::timestamptz', [PatientLine::text($this->clock->now()->subMinutes(self::ONE_LOOK_MINUTES))])
            ->where('user_id', $reader->id)->where('basis', $basis->value)->where('subject_type', (new Booking)->getTable())->pluck('subject_id')->all();

        $reads = [];
        foreach (array_diff_key($shown, array_flip($known)) as $bookingId => $personId) {
            $reads[] = ['person' => $personId, 'subject' => (new Booking)->forceFill(['id' => $bookingId])];
        }
        $this->access->logMany($reads, $basis);
    }
}
