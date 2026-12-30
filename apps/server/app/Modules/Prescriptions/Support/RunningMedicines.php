<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Prescriptions\Checks\Content;
use App\Modules\Prescriptions\Checks\RunningLine;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The medicines of other prescriptions of Dorodi that still run for a person (plan-WP-17 decision 17), in two halves that never meet:
 * what this doctor may read, and what the person hides from this doctor. Only HiddenConflicts, inside the signing, may ask for the second.
 * A hidden medicine that the person has shown to this doctor counts to the first half, alone and without the number of its prescription.
 */
final class RunningMedicines
{
    public function __construct(
        private readonly PrivacyFilter $privacy,
        private readonly DosePlan $plan,
        private readonly SettingsService $settings,
    ) {}

    /** @return list<RunningLine> */
    public function visibleTo(string $doctorUserId, string $personId, ?string $exceptPrescriptionId, string $today): array
    {
        return $this->lines($doctorUserId, $personId, $exceptPrescriptionId, $today, hidden: false);
    }

    /** @return list<RunningLine> */
    public function hiddenFrom(string $doctorUserId, string $personId, ?string $exceptPrescriptionId, string $today): array
    {
        return $this->lines($doctorUserId, $personId, $exceptPrescriptionId, $today, hidden: true);
    }

    /**
     * Contents of earlier signed prescriptions the doctor may read, with the newest day of each (`requires_prior_rx_days`).
     *
     * @param  list<string>  $contentIds
     * @return array<string, string> content id => "2027-01-15"
     */
    public function priorDays(string $doctorUserId, string $personId, ?string $exceptPrescriptionId, array $contentIds): array
    {
        if ($contentIds === []) {
            return [];
        }

        return DB::table('prescriptions as p')->join('prescription_versions as v', 'v.prescription_id', '=', 'p.id')
            ->join('prescription_item_ingredients as x', 'x.version_id', '=', 'v.id')
            ->where('p.person_id', $personId)->when($exceptPrescriptionId !== null, fn (Builder $q) => $q->where('p.id', '<>', $exceptPrescriptionId))
            ->whereIn('v.status', ['signed', 'superseded'])->where('p.status', '<>', 'cancelled')
            ->whereIn('x.ingredient_id', $contentIds)
            ->whereNotIn('p.id', $this->hidden($doctorUserId, $personId))
            ->groupBy('x.ingredient_id')
            ->selectRaw("x.ingredient_id, max((v.signed_at AT TIME ZONE 'Asia/Dhaka')::date)::text AS day")
            ->pluck('day', 'ingredient_id')->all();
    }

    /** @return list<RunningLine> */
    private function lines(string $doctorUserId, string $personId, ?string $except, string $today, bool $hidden): array
    {
        $kept = $this->hidden($doctorUserId, $personId);
        if ($hidden && $kept === []) {
            return [];
        }
        $shown = $kept === [] ? [] : self::shownTo($doctorUserId, $personId);
        $most = $this->settings->int('reminders.medicine_max_days');
        $prescriptions = Prescription::query()->where('person_id', $personId)->whereIn('status', ['signed', 'amended'])
            ->when($except !== null, fn (EloquentBuilder $q) => $q->where('id', '<>', $except))
            ->when($hidden, fn (EloquentBuilder $q) => $q->whereIn('id', $kept), fn (EloquentBuilder $q) => $q->where(fn (EloquentBuilder $one) => $one->whereNotIn('id', $kept)
                ->when($shown !== [], fn (EloquentBuilder $also) => $also->orWhereIn('current_version_id', DB::table('prescription_items')->select('version_id')->whereIn('id', array_keys($shown))))))
            ->with(['currentVersion.start', 'currentVersion.items' => fn (Relation $items) => $items->orderBy('sort'), 'currentVersion.items.ingredients'])
            ->orderBy('id')->get();
        $lines = [];
        foreach ($prescriptions as $prescription) {
            $version = $prescription->currentVersion;
            if ($version === null || $version->signed_at === null) {
                continue;
            }
            $signed = DhakaTime::date($version->signed_at);
            $visit = $version->follow_up_after_days === null ? null : self::plus($signed, $version->follow_up_after_days);
            $isKept = in_array($prescription->id, $kept, true);
            // Until the patient has said when it began, it is counted from the morning after the signature; a chain is one course.
            $begins = $version->start?->starts_on->toDateString() ?? self::plus($signed, 1);
            foreach ($version->items as $item) {
                if ($isKept && isset($shown[$item->id]) === $hidden) {
                    continue;
                }
                $last = $this->lastDay($item, $version->items->all(), $begins, $visit) ?? self::plus($signed, $most);
                if ($last >= $today) {
                    $lines[] = new RunningLine($item->id, $item->name_snapshot, $isKept ? '' : $prescription->number, array_values($item->ingredients
                        ->map(static fn (Ingredient $one): Content => new Content($one->id, $one->name, $one->never_remote))->all()), $isKept ? $shown[$item->id] ?? null : null);
                }
            }
        }

        return $lines;
    }

    /** @param  array<int, PrescriptionItem>  $all */
    private function lastDay(PrescriptionItem $item, array $all, string $begins, ?string $visit): ?string
    {
        $chain = [$item];
        while ($chain[0]->continues_item_id !== null) {
            $before = array_find($all, static fn (PrescriptionItem $one): bool => $one->id === $chain[0]->continues_item_id);
            if ($before === null || in_array($before, $chain, true)) {
                break;
            }
            array_unshift($chain, $before);
        }
        foreach (array_slice($chain, 0, -1) as $step) {
            $begins = $this->plan->followsOn(DoseLine::of($step), $begins) ?? $begins;
        }

        return $this->plan->lastDay(DoseLine::of($item), $begins, $visit);
    }

    /** @return list<string> */
    private function hidden(string $doctorUserId, string $personId): array
    {
        return $this->privacy->hiddenFromDoctor($doctorUserId, $personId, HiddenItemType::Prescription);
    }

    /** @return array<string, string> lines of hidden prescriptions that the person has shown to this doctor (plan-WP-17 decision 17) => by which note, the first one */
    private static function shownTo(string $doctorUserId, string $personId): array
    {
        return DB::table('prescription_private_conflicts as n')->join('prescription_items as i', 'i.id', '=', 'n.item_id')
            ->join('prescription_versions as v', 'v.id', '=', 'i.version_id')->join('prescriptions as p', 'p.id', '=', 'v.prescription_id')->join('doctors as d', 'd.id', '=', 'v.signed_by_doctor_id')
            ->whereNotNull('n.shown_to_doctor_at')->where('p.person_id', $personId)->where('d.user_id', $doctorUserId)->orderByDesc('n.id')->pluck('n.id', 'n.hidden_item_id')->all();
    }

    private static function plus(string $day, int $days): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addDays($days)->toDateString();
    }
}
