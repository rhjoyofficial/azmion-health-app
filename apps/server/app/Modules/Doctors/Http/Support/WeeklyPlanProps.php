<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Policies\SchedulePolicy;
use App\Modules\Doctors\Support\CalendarChange;
use App\Modules\Doctors\Support\CannotCome;
use App\Modules\Doctors\Support\KeptTimes;
use App\Modules\Doctors\Support\WeeklyPlan;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The weekly plan as the pages show it: `WeeklyPlan` and `DoctorScheduleTab` of types/doctors-pages.d.ts, for DC-17 and for
 * the tab of AD-12 (whose controller calls staffTab()). A note is shown only to the side that wrote it (R9, M2): it may say
 * why the doctor is ill, or why staff blocked the time.
 *
 * @phpstan-import-type KeptTime from KeptTimes
 */
final readonly class WeeklyPlanProps
{
    public function __construct(private Clock $clock, private SettingsService $settings, private WeeklyPlan $plan, private KeptTimes $keptTimes, private CannotCome $cannotCome) {}

    /** @return array{plan: array<string, mixed>, actions: array{save: string, addException: string}} `DoctorScheduleTab` */
    public function staffTab(Doctor $doctor, User $reader): array
    {
        $base = "/admin/doctors/{$doctor->id}/schedule";

        return [
            'plan' => $this->plan($doctor, $reader, $base),
            'actions' => ['save' => PublicUrl::to($base), 'addException' => PublicUrl::to("{$base}/exceptions")],
        ];
    }

    /**
     * @param  string  $base  the path of the page's own writes
     * @return array<string, mixed> `WeeklyPlan`
     */
    public function plan(Doctor $doctor, User $reader, string $base): array
    {
        // Read before the rows: a change in between makes the page's version too old, never too new.
        $version = (int) DB::table('doctor_calendars')->where('doctor_id', $doctor->id)->value('version');
        $specialities = $doctor->specialities()->orderByDesc('doctor_specialities.is_primary')->orderBy('sort')->orderBy('name_en')->get();

        return [
            'version' => $version,
            'blocks' => array_map(fn (array $block): array => [
                'weekday' => $block['weekday'], 'start' => $block['start'], 'end' => $block['end'], 'slotMinutes' => $block['slot_minutes'],
                'modes' => $block['modes'], 'specialityId' => $block['speciality_id'], 'validFrom' => $block['valid_from'], 'validTo' => $block['valid_to'],
            ], $this->plan->from($doctor->id, $this->plan->firstDay())),
            'exceptions' => $this->exceptions($doctor, $reader, $base),
            'keptConsults' => $this->keptByCause($this->keptTimes->of($doctor->id)),
            'specialities' => $specialities->map(fn (Speciality $row): array => [
                'id' => (string) $row->id, 'name' => ['bn' => (string) $row->name_bn, 'en' => (string) $row->name_en], 'isActive' => (bool) $row->is_active,
            ])->values()->all(),
            'defaultSlotMinutes' => $this->settings->int('consult.default_minutes', SettingScope::lookup(doctor: $doctor->id, speciality: $specialities->first()?->id)),
            'effectiveFrom' => ['first' => $this->plan->firstDay(), 'last' => $this->plan->lastDay()],
            'maxBlocks' => WeeklyPlan::MAX_BLOCKS,
        ];
    }

    /**
     * @param  list<array{starts_at: CarbonInterface, ends_at: CarbonInterface, status: string, ...}>  $times
     * @return list<array{startsAt: string, endsAt: string, status: string}> `KeptConsult`: a time and never a patient
     */
    public static function kept(array $times): array
    {
        return array_map(fn (array $time): array => ['startsAt' => self::iso($time['starts_at']), 'endsAt' => self::iso($time['ends_at']), 'status' => $time['status']], $times);
    }

    /**
     * The same for the pages, with the cause (plan-WP-12 decision 31): after a changed plan the consult takes place, after days off
     * or a suspension the patient has been told that it does not.
     *
     * @param  list<KeptTime>  $times
     * @return list<array{startsAt: string, endsAt: string, status: string, cannotCome: bool}>
     */
    public function keptByCause(array $times): array
    {
        $out = array_flip($this->cannotCome->among(array_column($times, 'id')));

        return array_map(fn (array $time): array => [...self::kept([$time])[0], 'cannotCome' => isset($out[$time['id']])], $times);
    }

    public static function iso(CarbonInterface $moment): string
    {
        return $moment->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** The note, for the side that wrote it. $byStaff: whether a staff login wrote the row. */
    public static function noteFor(ScheduleException $exception, User $reader, bool $byStaff): ?string
    {
        $isOwnSide = CalendarChange::isStaff($reader) ? $byStaff : $exception->created_by === $reader->id;

        return $isOwnSide ? $exception->note : null;
    }

    /** @return list<array<string, mixed>> `PlanException` rows that are not over, soonest first; AddScheduleException keeps them few */
    private function exceptions(Doctor $doctor, User $reader, string $base): array
    {
        $now = $this->clock->now();
        $isStaff = CalendarChange::isStaff($reader);
        $rows = $doctor->scheduleExceptions()->with('creator:id,account_kind')->where('ends_at', '>', $now)->orderBy('starts_at')->orderBy('id')->get();

        return array_values($rows->map(fn (ScheduleException $row): array => [
            'id' => (string) $row->id,
            'kind' => (string) $row->kind,
            'startsAt' => self::iso($row->starts_at),
            'endsAt' => self::iso($row->ends_at),
            'note' => self::noteFor($row, $reader, $row->creator?->account_kind === 'staff'),
            'slotMinutes' => $row->slot_minutes,
            'modes' => $row->modes,
            'specialityId' => $row->speciality_id,
            'removeUrl' => SchedulePolicy::mayRemove($isStaff, $row->kind, $row->ends_at, $now) ? PublicUrl::to("{$base}/exceptions/{$row->id}") : null,
        ])->all());
    }
}
