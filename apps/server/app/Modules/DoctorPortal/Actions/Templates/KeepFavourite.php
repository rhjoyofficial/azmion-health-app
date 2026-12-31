<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Templates;

use App\Models\User;
use App\Modules\DoctorPortal\Models\DoctorFavourite;
use App\Modules\DoctorPortal\Support\OwnShelf;
use App\Modules\DoctorPortal\Support\WorkProblem;
use App\Modules\Prescriptions\Reads\MedicinesNow;
use Illuminate\Support\Facades\DB;

/** A medicine a doctor often writes, with the usual dose (plan-WP-19 decision 10). Kept again, the dose is the new one. */
final readonly class KeepFavourite
{
    public function __construct(private MedicinesNow $medicines) {}

    /**
     * @param  array{marks: string|null, food: string|null, foodMinutes: int|null, days: int|null, ownWords: string|null}  $dose
     *
     * @throws WorkProblem medicine_gone, shelf_full
     */
    public function handle(User $user, string $medicineId, array $dose): void
    {
        $doctorId = OwnShelf::doctor($user);
        if ($this->medicines->of([$medicineId]) === []) {
            throw new WorkProblem('medicine_gone', 422, 'medicineId');
        }
        DB::transaction(function () use ($doctorId, $medicineId, $dose): void {
            OwnShelf::lock($doctorId);
            $own = DoctorFavourite::query()->where('doctor_id', $doctorId);
            if (! (clone $own)->where('medicine_id', $medicineId)->exists() && $own->count() >= OwnShelf::FAVOURITES) {
                throw new WorkProblem('shelf_full', 422, 'medicineId');
            }
            DoctorFavourite::query()->updateOrCreate(['doctor_id' => $doctorId, 'medicine_id' => $medicineId], [
                'default_dose_marks' => $dose['marks'], 'default_timing_kind' => $dose['food'], 'default_timing_minutes' => $dose['foodMinutes'],
                'default_duration_days' => $dose['days'], 'default_instructions_bn' => $dose['ownWords'],
            ]);
        });
    }

    public function drop(User $user, string $favouriteId): void
    {
        DoctorFavourite::query()->where('doctor_id', OwnShelf::doctor($user))->whereKey($favouriteId)->delete();
    }
}
