<?php

declare(strict_types=1);

namespace App\Core\Audit;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Daily seals of the audit log (RT-19, NFR-09): one tamper design, row_hash per row plus one audit_seals row per
 * calendar day in core.audit.seal_timezone (Dhaka). A seal hashes that day's row_hash values in id order, chained
 * to the previous day's seal, so a changed, added or removed row (or seal) breaks the check.
 * Every day gets a seal, empty days too, so the chain has no holes.
 */
final class AuditSealer
{
    private const VERSION = 'audit-seal-v1';

    public function __construct(private readonly Clock $clock) {}

    /** Yesterday in the seal time zone, the day the nightly job seals. */
    public function yesterday(): string
    {
        return $this->clock->now()->setTimezone($this->zone())->subDay()->format('Y-m-d');
    }

    /**
     * Seals every unsealed day up to and including $day, oldest first (catches up after a missed night).
     * Refuses a day that has not ended yet. Safe to run twice.
     *
     * @return list<string> the days sealed now
     */
    public function sealThrough(string $day): array
    {
        $target = $this->dayStart($day);
        if ($target->addDay()->greaterThan($this->clock->now())) {
            throw new AuditException("audit day {$day} has not ended yet: it cannot be sealed");
        }

        return DB::transaction(function () use ($target): array {
            // One sealer at a time; the UNIQUE (day) is the second guard.
            DB::select("SELECT pg_advisory_xact_lock(hashtext('audit_seals'))");

            $last = DB::selectOne("SELECT day::text AS day, encode(seal_hash, 'hex') AS hash FROM audit_seals ORDER BY day DESC LIMIT 1");
            if ($last !== null) {
                $day = $this->dayStart((string) $last->day)->addDay();
                $previous = (string) $last->hash;
            } else {
                $oldest = DB::selectOne('SELECT min(occurred_at) AS at FROM audit_logs')?->at;
                $day = $oldest === null ? $target : CarbonImmutable::parse((string) $oldest)->setTimezone($this->zone())->startOfDay();
                $previous = null;
            }

            $sealed = [];
            for (; $day->lessThanOrEqualTo($target); $day = $day->addDay()) {
                [$count, $hash] = $this->hashDay($day, $previous, fn () => null);
                DB::insert(
                    "INSERT INTO audit_seals (day, row_count, seal_hash, previous_seal_hash) VALUES (?, ?, decode(?, 'hex'), decode(?, 'hex'))",
                    [$day->format('Y-m-d'), $count, $hash, $previous],
                );
                $sealed[] = $day->format('Y-m-d');
                $previous = $hash;
            }

            return $sealed;
        });
    }

    /**
     * Re-checks rows and seals. Each problem names the day it is on.
     *
     * @param  string|null  $since  first day to check (Y-m-d); null = every seal
     * @return array{days: int, rows: int, problems: list<string>}
     */
    public function verify(?string $since = null): array
    {
        $seals = DB::select(
            "SELECT day::text AS day, row_count, encode(seal_hash, 'hex') AS hash, encode(previous_seal_hash, 'hex') AS previous
             FROM audit_seals WHERE (?::date IS NULL OR day >= ?::date) ORDER BY day",
            [$since, $since],
        );

        $problems = [];
        $rows = 0;
        $previous = null;
        $previousDay = null;

        if ($seals !== []) {
            $first = $seals[0];
            if ($since === null) {
                $earlier = DB::selectOne('SELECT min(occurred_at) AS at FROM audit_logs WHERE occurred_at < ?', [$this->utc($this->dayStart((string) $first->day))]);
                if ($earlier?->at !== null) {
                    $problems[] = 'day '.$this->dayOf((string) $earlier->at).': audit rows older than the first seal ('.$first->day.')';
                }
            } else {
                $before = DB::selectOne("SELECT day::text AS day, encode(seal_hash, 'hex') AS hash FROM audit_seals WHERE day < ?::date ORDER BY day DESC LIMIT 1", [$since]);
                $previous = $before?->hash;
                $previousDay = $before?->day;
            }
        }

        foreach ($seals as $seal) {
            $day = (string) $seal->day;
            if ($previousDay !== null && $this->dayStart((string) $previousDay)->addDay()->format('Y-m-d') !== $day) {
                $problems[] = "day {$day}: the seal before it is missing (last seal before it is {$previousDay})";
            }
            if ($seal->previous !== $previous) {
                $problems[] = "day {$day}: chain broken (its previous seal hash does not match the seal of {$previousDay})";
            }

            $changed = 0;
            [$count, $hash] = $this->hashDay($this->dayStart($day), $seal->previous, function (stdClass $row) use (&$changed): void {
                if (AuditRowHash::of((array) $row) !== $row->row_hash) {
                    $changed++;
                }
            });

            if ($changed > 0) {
                $problems[] = "day {$day}: {$changed} audit row(s) changed (row hash does not match the row)";
            }
            if ($count !== (int) $seal->row_count || $hash !== $seal->hash) {
                $problems[] = "day {$day}: seal does not match (sealed {$seal->row_count} rows, found {$count}: a row was changed, added or removed)";
            }

            $rows += $count;
            $previous = $seal->hash;
            $previousDay = $day;
        }

        $unsealed = $this->oldestUnsealedEndedDay($previousDay);
        if ($unsealed !== null) {
            $problems[] = "day {$unsealed}: ended more than a day ago but has no seal";
        }

        return ['days' => count($seals), 'rows' => $rows, 'problems' => $problems];
    }

    /**
     * Streams one day's rows in id order into the seal hash; $eachRow sees every full row (for the row check).
     *
     * @param  callable(stdClass): void  $eachRow
     * @return array{0: int, 1: string} row count and seal hash (hex)
     */
    private function hashDay(CarbonImmutable $dayStart, ?string $previousHex, callable $eachRow): array
    {
        $context = hash_init('sha256');
        hash_update($context, self::VERSION."\n".$dayStart->format('Y-m-d')."\n".($previousHex ?? '-')."\n");

        $rows = DB::table('audit_logs')
            ->select([
                'id', 'actor_user_id', 'actor_role', 'acting_for_person_id', 'device_session_id', 'action',
                'subject_type', 'subject_id', 'reason', 'request_id',
            ])
            ->selectRaw("to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS occurred_at")
            ->selectRaw('before::text AS before, after::text AS after, host(ip) AS ip')
            ->selectRaw("encode(row_hash, 'hex') AS row_hash")
            ->where('occurred_at', '>=', $this->utc($dayStart))
            ->where('occurred_at', '<', $this->utc($dayStart->addDay()))
            ->orderBy('id')
            ->cursor();

        $count = 0;
        foreach ($rows as $row) {
            /** @var stdClass $row */
            $eachRow($row);
            hash_update($context, (string) hex2bin((string) $row->row_hash));
            $count++;
        }
        hash_update($context, "\ncount={$count}");

        return [$count, hash_final($context)];
    }

    /** An ended day (before yesterday) after the last seal that holds rows: the nightly seal did not run. */
    private function oldestUnsealedEndedDay(?string $lastSealedDay): ?string
    {
        $from = $lastSealedDay === null ? null : $this->utc($this->dayStart($lastSealedDay)->addDay());
        $until = $this->utc($this->clock->now()->setTimezone($this->zone())->startOfDay()->subDay());

        $oldest = DB::selectOne(
            'SELECT min(occurred_at) AS at FROM audit_logs WHERE (?::timestamptz IS NULL OR occurred_at >= ?::timestamptz) AND occurred_at < ?::timestamptz',
            [$from, $from, $until],
        )?->at;

        return $oldest === null ? null : $this->dayOf((string) $oldest);
    }

    private function dayStart(string $day): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $day, $this->zone()) ?: throw new AuditException("not a day: {$day}");
    }

    private function dayOf(string $timestamp): string
    {
        return CarbonImmutable::parse($timestamp)->setTimezone($this->zone())->format('Y-m-d');
    }

    private function utc(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d\TH:i:s.u\Z');
    }

    private function zone(): string
    {
        return (string) config('core.audit.seal_timezone');
    }
}
