<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\SlotRule;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The reconcile as one would write it first, and wrong: only to show that the races of Wp11RaceTest can fail (plan-WP-11,
 * Proof, races 5, 7, 13 and 20). Same locks, same rule, same INSERT; only the statement that marks and withdraws differs.
 *
 * - mark_then_withdraw: marks the taken slots, then withdraws the free ones. Misses a hold that commits in between.
 * - withdraw_then_mark: the other order. Misses a RELEASE that commits in between.
 * - stale_cte: one statement, but what each row becomes is worked out in a CTE. After a wait the row is read anew and the CTE is not.
 * - skip_locked: passes over the rows somebody else is writing, "to be quick". Misses both, at every isolation level.
 */
final class ReconcileSlotsNaive
{
    public const array SHAPES = ['mark_then_withdraw', 'withdraw_then_mark', 'stale_cte', 'skip_locked'];

    private const string FITS = 'EXISTS (SELECT 1 FROM wanted_slots w WHERE w.starts_at = s.starts_at AND w.ends_at = s.ends_at
        AND w.speciality_id = s.speciality_id AND w.modes @> s.modes AND w.modes <@ s.modes)';

    private const string LIVE = "s.doctor_id = :doctor::uuid AND s.status <> 'void' AND s.starts_at >= :from::timestamptz";

    public function __construct(private readonly string $shape)
    {
        if (! in_array($shape, self::SHAPES, true)) {
            throw new InvalidArgumentException("ReconcileSlotsNaive knows no shape {$shape}");
        }
    }

    /** @return array<string, string> the taken slots that are no longer free when they are let go: id => release_to, as it sees them */
    public function handle(string $doctorId): array
    {
        CalendarLock::take($doctorId);
        $now = app(Clock::class)->now();
        $today = DhakaTime::date($now);
        SlotRule::wanted($doctorId, $today, DhakaTime::date($now->addDays(31)), $now);

        $target = DB::table('doctors')->where('id', $doctorId)->value('is_bookable') ? 'open' : 'blocked';
        $values = ['target' => $target, 'doctor' => $doctorId, 'from' => $now->format('Y-m-d H:i:s.uP')];
        $becomes = 'CASE WHEN '.self::FITS." THEN :target::text ELSE 'void' END";
        $mark = "UPDATE slots s SET release_to = {$becomes} WHERE ".self::LIVE." AND s.status IN ('held','booked')";
        $withdraw = "UPDATE slots s SET status = {$becomes}, release_to = {$becomes} WHERE ".self::LIVE." AND s.status IN ('open','blocked')";

        match ($this->shape) {
            'mark_then_withdraw' => [DB::update($mark, $values), DB::update($withdraw, $values)],
            'withdraw_then_mark' => [DB::update($withdraw, $values), DB::update($mark, $values)],
            'stale_cte' => DB::update("WITH becomes AS (SELECT s.id, CASE WHEN s.status IN ('open','blocked') THEN {$becomes} ELSE s.status END AS status, {$becomes} AS mark FROM slots s WHERE ".self::LIVE.')
                UPDATE slots s SET status = b.status, release_to = b.mark FROM becomes b WHERE b.id = s.id AND (s.status, s.release_to) <> (b.status, b.mark)', $values),
            'skip_locked' => DB::update("UPDATE slots s SET status = CASE WHEN s.status IN ('open','blocked') THEN {$becomes} ELSE s.status END, release_to = {$becomes}
                WHERE s.id IN (SELECT s.id FROM slots s WHERE ".self::LIVE.' FOR UPDATE SKIP LOCKED)', $values),
        };

        DB::insert(<<<'SQL'
            INSERT INTO slots (doctor_id, speciality_id, starts_at, ends_at, modes, status, release_to, generated_from_template_id)
            SELECT :doctor::uuid, w.speciality_id, w.starts_at, w.ends_at, w.modes, :target::text, :target::text, w.template_id FROM wanted_slots w
             WHERE NOT EXISTS (SELECT 1 FROM slots s WHERE s.doctor_id = :doctor::uuid AND s.status <> 'void' AND s.during && tstzrange(w.starts_at, w.ends_at, '[)'))
            ON CONFLICT DO NOTHING
            SQL, ['doctor' => $doctorId, 'target' => $target]);

        return DB::table('slots')->where('doctor_id', $doctorId)->whereIn('status', ['held', 'booked'])->where('release_to', '<>', 'open')
            ->orderBy('starts_at')->pluck('release_to', 'id')->all();
    }
}
