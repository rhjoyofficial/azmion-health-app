<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Notify\Models\ScheduledNotification;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Prescriptions\Models\MedicationReminder;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\Words\PatientWords;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * The reminders of a signed prescription (plan-WP-17 decision 37): one for each medicine that rings, with the days that paper and page come
 * to as well. Every method runs inside the transaction of its caller, who holds the prescription; the database compares each reminder with
 * its line once more at the end.
 */
final readonly class CourseReminders
{
    /** What a planned reminder in `scheduled_notifications` points at. */
    public const string REF = 'medication_reminder';

    /** The first value of the setting. */
    private const array THREE_TIMES = ['08:00', '14:00', '21:00'];

    public function __construct(private CourseDays $days, private DosePlan $plan, private SettingsService $settings, private Clock $clock) {}

    public function make(string $personId, PrescriptionVersion $version, PatientWords $words): void
    {
        $now = $this->clock->now();
        $times = $this->dayTimes();
        $days = $this->days->of($words);
        foreach (self::items($version) as $index => $item) {
            $dose = $words->lines[$index]->dose;
            $pattern = $this->plan->reminder($dose);
            [$begins, $last] = [$days[$index]->begins, $days[$index]->last];
            if ($pattern === null || $begins === null || $last === null || $last < $begins) {
                continue;
            }
            MedicationReminder::query()->create([
                'person_id' => $personId, 'prescription_item_id' => $item->id, 'times_local' => $this->plan->timesOfDay($dose, $times), ...$pattern,
                'starts_on' => $begins, 'ends_on' => $last, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** How often a day this medicine rings, as it was signed. */
    public function timesADay(DoseLine $dose): int
    {
        return count($this->plan->timesOfDay($dose, $this->dayTimes()));
    }

    /** "I have the medicine": the whole course moves, a line that continues another with it. */
    public function moveFirstDay(PrescriptionVersion $version, PatientWords $words, string $firstDay): void
    {
        $days = $this->days->of($words, $firstDay);
        $reminders = $this->ofVersion($version->id)->keyBy('prescription_item_id');
        foreach (self::items($version) as $index => $item) {
            [$begins, $last] = [$days[$index]->begins, $days[$index]->last];
            // A medicine "until the next visit" that would begin behind the visit: nothing is left to ring for.
            $reminder = $reminders->get($item->id);
            // Whoever switched it off keeps it off; one that had nothing left to ring for rings again when the day moves back.
            $reminder?->update($begins === null || $last === null || $last < $begins
                ? ['is_active' => false] : ['starts_on' => $begins, 'ends_on' => $last, 'is_active' => $reminder->paused_by === null]);
        }
        $this->forgetPlanned($version->id);
    }

    /** Cancelled, or replaced by another version: nothing rings for it from this moment on. */
    public function stop(string $versionId): void
    {
        MedicationReminder::query()->whereIn('prescription_item_id', self::itemIds($versionId))->where('is_active', true)
            ->update(['is_active' => false, 'updated_at' => $this->clock->now()]);
        $this->forgetPlanned($versionId);
    }

    /** What was planned for the next minutes is planned again from the rows as they are now. */
    public function forgetPlanned(string $versionId): void
    {
        ScheduledNotification::query()->where('ref_type', self::REF)->where('status', 'pending')
            ->whereIn('ref_id', MedicationReminder::query()->select('id')->whereIn('prescription_item_id', self::itemIds($versionId)))->delete();
    }

    /** @return Collection<int, MedicationReminder> */
    public function ofVersion(string $versionId): Collection
    {
        return MedicationReminder::query()->whereIn('prescription_item_id', self::itemIds($versionId))->get();
    }

    /** @return list<PrescriptionItem> in the order of the signed words */
    public static function items(PrescriptionVersion $version): array
    {
        return array_values($version->items()->orderBy('sort')->get()->all());
    }

    /** @return array{0: string, 1: string, 2: string} morning, noon, night */
    private function dayTimes(): array
    {
        $times = array_values(array_unique(array_map(strval(...), $this->settings->list('reminders.medicine_default_times'))));
        sort($times);
        if (count($times) < 3) {
            // Saved before three were asked for: two bells at one time would be a dose twice.
            $times = self::THREE_TIMES;
        }

        // Three to six: the first is the morning, the last the night, the middle one noon.
        return [$times[0], $times[intdiv(count($times), 2)], $times[count($times) - 1]];
    }

    private static function itemIds(string $versionId): Closure
    {
        return static fn (Builder $items) => $items->select('id')->from('prescription_items')->where('version_id', $versionId);
    }
}
