<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Prescriptions\Checks\CaseReader;
use App\Modules\Prescriptions\Checks\Content;
use App\Modules\Prescriptions\Checks\PairCheck;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionPrivateConflict;
use App\Modules\Prescriptions\Models\PrescriptionVersion;

/**
 * The only place that puts the new lines beside what the patient hides from this doctor (plan-WP-17 decision 17). It runs inside the
 * signing, after everything the doctor sees is settled, and writes rows that only the patient's side reads. The doctor gets no word of it:
 * no answer, no log and no number may differ.
 */
final class HiddenConflicts
{
    public function __construct(private readonly RunningMedicines $running, private readonly CaseReader $reader, private readonly Clock $clock) {}

    /** @return bool one of them is serious: the patient must read it before the first dose */
    public function write(User $doctor, Prescription $prescription, PrescriptionVersion $version): bool
    {
        $now = $this->clock->now();
        $hidden = $this->running->hiddenFrom($doctor->id, $prescription->person_id, $prescription->id, DhakaTime::date($now));
        if ($hidden === []) {
            return false;
        }
        $lines = $version->items->map(static fn (PrescriptionItem $item): array => ['id' => $item->id, 'contents' => array_values($item->ingredients
            ->map(static fn (Ingredient $one): Content => new Content($one->id, $one->name, $one->never_remote))->all())])->all();
        $pairs = $this->reader->pairs(array_values(array_unique(array_merge([], ...array_map(static fn (array $line): array => array_column($line['contents'], 'name'), $lines)))));
        $serious = false;
        foreach ($lines as $line) {
            foreach ($hidden as $other) {
                $clash = PairCheck::clash($pairs, $line['contents'], $other->contents);
                if ($clash !== null) {
                    PrescriptionPrivateConflict::query()->create(['item_id' => $line['id'], 'hidden_item_id' => $other->itemId, 'serious' => $clash, 'created_at' => $now, 'updated_at' => $now]);
                    $serious = $serious || $clash;
                }
            }
        }

        return $serious;
    }
}
