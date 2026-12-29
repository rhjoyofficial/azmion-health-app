<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Casts\PgArray;
use App\Core\Ids\SystemActor;
use App\Core\Time\DhakaTime;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Support\SlotDesk;
use Carbon\CarbonImmutable;
use Closure;
use Database\Factories\Doctors\DoctorCredentialFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A doctor's calendar for the tests of plan-WP-11 decisions 31 to 42, written with raw rows on the default connection (so
 * the race tests can commit it). Times are typed as a person reads them: Dhaka wall clock, "2027-01-17 09:00".
 *
 * hold(), release(), book() and cancel() go through SlotDesk, the one writer of a slot on the patient's side (plan-WP-12).
 */
final class CalendarFixtures
{
    /** An approved, bookable doctor: general practice, registration to 31 December 2030, a price for video and audio. */
    public static function doctor(string $validUntil = '2030-12-31', bool $priced = true): string
    {
        $userId = (string) DB::table('users')->insertGetId(['account_kind' => 'doctor', 'email' => 'calendar-'.Str::lower(Str::random(12)).'@example.test']);
        $doctorId = (string) DB::table('doctors')->insertGetId([
            'user_id' => $userId, 'full_name' => 'Dr. Calendar', 'bmdc_number' => 'SAMPLE-'.Str::upper(Str::random(10)), 'sex' => 'female',
            'languages' => '{bn}', 'status' => 'approved', 'is_sample' => true,
        ]);
        DB::table('doctor_specialities')->insert(['doctor_id' => $doctorId, 'speciality_id' => $specialityId = self::speciality(), 'is_primary' => true]);
        self::registration($doctorId, $validUntil);
        DB::table('doctors')->where('id', $doctorId)->update(['is_bookable' => true]);
        if ($priced) {
            self::fee($specialityId, 'video');
            self::fee($specialityId, 'audio');
        }

        return $doctorId;
    }

    public static function speciality(): string
    {
        $tag = Str::lower(Str::random(10));
        $departmentId = DB::table('departments')->insertGetId(['name_en' => "Calendar {$tag}", 'name_bn' => "Calendar {$tag}", 'sort' => 1, 'is_active' => true]);

        return (string) DB::table('specialities')->insertGetId([
            'department_id' => $departmentId, 'slug' => "calendar-{$tag}", 'name_en' => "Calendar {$tag}", 'name_bn' => "Calendar {$tag}",
            'is_gp' => false, 'sort' => 1, 'is_active' => true,
        ]);
    }

    public static function primary(string $doctorId): string
    {
        return (string) DB::table('doctor_specialities')->where('doctor_id', $doctorId)->where('is_primary', true)->value('speciality_id');
    }

    public static function registration(string $doctorId, string $validUntil): string
    {
        return (string) DB::table('doctor_credentials')->insertGetId([
            'doctor_id' => $doctorId, 'type' => 'bmdc_registration', 'issued_on' => '2008-01-01', 'expires_on' => $validUntil,
            'file_id' => DoctorCredentialFactory::sampleFileId(), 'status' => 'verified', 'verified_by' => SystemActor::ID, 'verified_at' => DB::raw('now()'),
        ]);
    }

    /** @param  array<string, mixed>  $values */
    public static function fee(string $specialityId, string $mode, array $values = []): string
    {
        return (string) DB::table('fee_schedules')->insertGetId([
            'speciality_id' => $specialityId, 'booking_kind' => 'scheduled', 'mode' => $mode, 'fee_taka' => 500,
            'valid_from' => '2009-01-01 00:00+00', 'created_by' => SystemActor::ID, ...$values,
        ]);
    }

    /**
     * A block of the weekly plan. ISO weekday: 1 = Monday, 7 = Sunday.
     *
     * @param  array<string, mixed>  $values
     */
    public static function block(string $doctorId, int $weekday, string $start, string $end, int $minutes = 30, array $values = []): string
    {
        return (string) DB::table('schedule_templates')->insertGetId([
            'doctor_id' => $doctorId, 'weekday' => $weekday, 'start_time' => $start, 'end_time' => $end, 'slot_minutes' => $minutes,
            'modes' => '{video,audio}', 'valid_from' => '2009-01-01', ...$values,
        ]);
    }

    public static function everyDay(string $doctorId, string $start, string $end, int $minutes = 30): void
    {
        foreach (range(1, 7) as $weekday) {
            self::block($doctorId, $weekday, $start, $end, $minutes);
        }
    }

    /** @param  array<string, mixed>  $values */
    public static function exception(string $doctorId, string $kind, string $from, string $to, array $values = []): string
    {
        return (string) DB::table('schedule_exceptions')->insertGetId([
            'doctor_id' => $doctorId, 'kind' => $kind, 'starts_at' => self::at($from), 'ends_at' => self::at($to), 'created_by' => SystemActor::ID,
            ...($kind === 'extra_hours' ? ['slot_minutes' => 30, 'modes' => '{video,audio}'] : []), ...$values,
        ]);
    }

    /**
     * A shift with these duty doctors and a supervisor of its own.
     *
     * @param  list<string>  $doctorIds
     */
    public static function shift(array $doctorIds, string $from, string $to, bool $published = true): string
    {
        $shiftId = (string) DB::table('duty_shifts')->insertGetId([
            'kind' => 'instant_gp', 'starts_at' => self::at($from), 'ends_at' => self::at($to), 'rate_setting_key' => 'shifts.rate.instant_gp_hour_taka',
            'status' => 'planned', 'created_by' => SystemActor::ID,
        ]);
        foreach ($doctorIds as $doctorId) {
            self::seat($shiftId, $doctorId);
        }
        self::seat($shiftId, self::doctor(), 'supervisor');
        if ($published) {
            self::publish($shiftId);
        }

        return $shiftId;
    }

    public static function seat(string $shiftId, string $doctorId, string $role = 'duty_doctor'): void
    {
        DB::table('duty_shift_members')->insert(['duty_shift_id' => $shiftId, 'doctor_id' => $doctorId, 'role' => $role, 'availability' => 'off']);
    }

    public static function publish(string $shiftId): void
    {
        DB::table('duty_shifts')->where('id', $shiftId)->update(['published_at' => DB::raw('now()'), 'published_by' => SystemActor::ID]);
    }

    /** The hold of a patient, by the one writer (SlotDesk): 1 when it got the time, 0 when it is not on sale. */
    public static function hold(string $slotId): int
    {
        $slot = DB::selectOne("SELECT starts_at - interval '1 second' AS before, modes[1] AS mode FROM slots WHERE id = ?::uuid", [$slotId]);

        return DB::transaction(fn (): int => app(SlotDesk::class)->hold($slotId, $slot->mode, CarbonImmutable::parse('2035-01-01', 'UTC'), CarbonImmutable::parse($slot->before)) === null ? 0 : 1);
    }

    /** Lets a hold go: always "set open"; the database writes what release_to says. */
    public static function release(string $slotId): int
    {
        return DB::transaction(fn (): int => app(SlotDesk::class)->free($slotId) ? 1 : 0);
    }

    /** A confirmed booking on the slot; gives the booking id. */
    public static function book(string $slotId): string
    {
        $bookingId = (string) Booking::factory()->create(['slot_id' => $slotId, 'status' => 'confirmed'])->id;
        DB::transaction(fn () => app(SlotDesk::class)->take($slotId, $bookingId));

        return $bookingId;
    }

    /** Lets a booked slot go: the booking leaves the live statuses first, then the slot is set open. */
    public static function cancel(string $slotId, string $bookingId): void
    {
        DB::table('bookings')->where('id', $bookingId)->update(['status' => 'cancelled']);
        DB::transaction(fn () => app(SlotDesk::class)->free($slotId));
    }

    public static function slotAt(string $doctorId, string $start): string
    {
        return (string) DB::table('slots')->where('doctor_id', $doctorId)->where('status', '<>', 'void')->where('starts_at', self::at($start))->value('id');
    }

    /** @return array{0: string, 1: string} [status, release_to] */
    public static function state(string $slotId): array
    {
        $row = DB::table('slots')->where('id', $slotId)->first(['status', 'release_to']);

        return [$row->status, $row->release_to];
    }

    /** What a patient was promised: everything of the slot but its mark. */
    public static function promise(string $slotId): array
    {
        return (array) DB::table('slots')->where('id', $slotId)
            ->first(['starts_at', 'ends_at', 'modes', 'speciality_id', 'status', 'hold_expires_at', 'booking_id', 'doctor_id']);
    }

    /**
     * The slots with this status on one Dhaka day (or all), as start times.
     *
     * @return list<string> "HH:MM" for a day, "YYYY-MM-DD HH:MM" for all
     */
    public static function starts(string $doctorId, ?string $day = null, string $status = 'open'): array
    {
        return DB::table('slots')->where('doctor_id', $doctorId)->where('status', $status)
            ->when($day !== null, fn ($query) => $query->where('starts_at', '>=', DhakaTime::dayStart((string) $day))->where('starts_at', '<', DhakaTime::dayEnd((string) $day)))
            ->orderBy('starts_at')->pluck('starts_at')
            ->map(fn (string $at): string => DhakaTime::toDhaka(CarbonImmutable::parse($at))->format($day === null ? 'Y-m-d H:i' : 'H:i'))->all();
    }

    /** The rows the slot rule reads, in the shape SlotMath takes. */
    public static function plan(string $doctorId): array
    {
        $doctor = DB::table('doctors')->where('id', $doctorId)->first();
        $moment = fn (?string $at): ?CarbonImmutable => $at === null ? null : CarbonImmutable::parse($at)->utc();
        $modes = fn (?string $modes): ?array => $modes === null ? null : PgArray::parse($modes);

        return [
            'doctor_id' => $doctorId,
            'primary' => self::primary($doctorId) ?: null,
            'specialities' => DB::table('doctor_specialities')->where('doctor_id', $doctorId)->pluck('speciality_id')->all(),
            'valid_until' => $doctor->credentials_valid_until,
            'switched_off' => DB::table('specialities')->where('is_active', false)->pluck('id')->all(),
            'blocks' => DB::table('schedule_templates')->where('doctor_id', $doctorId)->get()
                ->map(fn (object $row): array => [...(array) $row, 'modes' => $modes($row->modes)])->all(),
            'exceptions' => DB::table('schedule_exceptions')->where('doctor_id', $doctorId)->get()
                ->map(fn (object $row): array => [...(array) $row, 'starts_at' => $moment($row->starts_at), 'ends_at' => $moment($row->ends_at), 'modes' => $modes($row->modes)])->all(),
            'shifts' => DB::table('duty_shifts')->whereIn('id', DB::table('duty_shift_members')->where('doctor_id', $doctorId)->select('duty_shift_id'))->get()
                ->map(fn (object $row): array => ['starts_at' => $moment($row->starts_at), 'ends_at' => $moment($row->ends_at), 'status' => $row->status, 'published' => $row->published_at !== null])->all(),
            'fees' => DB::table('fee_schedules')->get()
                ->map(fn (object $row): array => [...(array) $row, 'valid_from' => $moment($row->valid_from), 'valid_to' => $moment($row->valid_to)])->all(),
        ];
    }

    /** Runs $work on a connection of its own on which no transaction is open. */
    public static function withoutTransaction(Closure $work): void
    {
        $default = DB::getDefaultConnection();
        config(['database.connections.wp11c_plain' => config("database.connections.{$default}")]);
        DB::setDefaultConnection('wp11c_plain');
        try {
            $work();
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('wp11c_plain');
        }
    }

    /** A Dhaka wall-clock time as text PostgreSQL reads. */
    public static function at(string $wallClock): string
    {
        return DhakaTime::fromDhaka($wallClock)->format('Y-m-d H:i:sP');
    }
}
