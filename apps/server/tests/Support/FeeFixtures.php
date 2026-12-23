<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Payments\Models\FeeSchedule;
use Illuminate\Support\Facades\DB;

/**
 * Doctors and prices for the fee tests of WP-11 group C (plan-WP-11 decisions 26, 27 and 30). A class, not Pest helper
 * functions, so every test file can use them without two files declaring the same global function (CLAUDE.md trap).
 */
final class FeeFixtures
{
    /** A doctor in this status whose primary speciality is $speciality (a new one when none is given). */
    public static function doctor(string $status = 'approved', ?Speciality $speciality = null, ?User $login = null): Doctor
    {
        $doctor = Doctor::factory()->create([
            'status' => $status,
            ...($login === null ? [] : ['user_id' => $login->id]),
        ]);
        self::practises($doctor, $speciality ?? Speciality::factory()->create(), primary: true);

        return $doctor;
    }

    public static function practises(Doctor $doctor, Speciality $speciality, bool $primary = false): void
    {
        DB::table('doctor_specialities')->insert(['doctor_id' => $doctor->id, 'speciality_id' => $speciality->id, 'is_primary' => $primary]);
    }

    public static function primary(Doctor $doctor): string
    {
        return CalendarFixtures::primary($doctor->id);
    }

    /**
     * A price written without the Action under test.
     *
     * @param  array<string, mixed>  $values
     */
    public static function price(string $specialityId, int $taka, ?string $doctorId = null, string $from = '2026-01-01 00:00:00+00', array $values = []): FeeSchedule
    {
        return FeeSchedule::query()->findOrFail(CalendarFixtures::fee($specialityId, 'video', [
            'fee_taka' => $taka, 'doctor_id' => $doctorId, 'valid_from' => $from, ...$values,
        ]));
    }

    /**
     * The chain of rows of one key, oldest first: [taka, from, to], the times as UTC text with microseconds.
     *
     * @return list<array{0: int, 1: string, 2: string|null}>
     */
    public static function chain(string $specialityId, ?string $doctorId = null, string $kind = 'scheduled', string $mode = 'video'): array
    {
        $utc = fn (string $column): string => "to_char({$column} AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US')";

        return DB::table('fee_schedules')->where('speciality_id', $specialityId)->where('booking_kind', $kind)->where('mode', $mode)
            ->whereRaw('doctor_id IS NOT DISTINCT FROM ?::uuid', [$doctorId])->orderBy('valid_from')
            ->selectRaw("fee_taka, {$utc('valid_from')} AS starts, {$utc('valid_to')} AS ends")->get()
            ->map(fn (object $row): array => [(int) $row->fee_taka, $row->starts, $row->ends])->all();
    }

    /**
     * No gap and no overlap: every row but the last ends exactly where the next one starts, and the last one is open.
     *
     * @param  list<array{0: int, 1: string, 2: string|null}>  $chain
     */
    public static function isUnbroken(array $chain): bool
    {
        foreach ($chain as $i => [, , $ends]) {
            if ($ends !== ($chain[$i + 1][1] ?? null)) {
                return false;
            }
        }

        return $chain !== [];
    }
}
