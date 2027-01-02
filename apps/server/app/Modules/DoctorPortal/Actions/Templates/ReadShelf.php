<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Templates;

use App\Models\User;
use App\Modules\DoctorPortal\Models\DoctorFavourite;
use App\Modules\DoctorPortal\Models\DoctorTemplate;
use App\Modules\DoctorPortal\Support\OwnShelf;
use App\Modules\Prescriptions\Reads\MedicinesNow;

/** Everything a doctor keeps for writing: what is used most first. A medicine that has left the list stands there by its name only, to be taken away. */
final readonly class ReadShelf
{
    public function __construct(private MedicinesNow $medicines) {}

    /** @return array{templates: list<array<string, mixed>>, favourites: list<array<string, mixed>>} WorkShelf */
    public function handle(User $user): array
    {
        $doctorId = OwnShelf::doctor($user);
        $templates = DoctorTemplate::query()->where('doctor_id', $doctorId)->orderByDesc('use_count')->orderBy('name')->orderBy('id')->limit(OwnShelf::TEMPLATES)->get(['id', 'kind', 'name', 'use_count']);
        $favourites = DoctorFavourite::query()->where('doctor_id', $doctorId)->orderBy('id')->limit(OwnShelf::FAVOURITES)->get();
        $ids = array_values($favourites->pluck('medicine_id')->all());
        $medicines = $this->medicines->of($ids);
        $names = $this->medicines->names($ids);
        $rows = array_values($favourites->map(static fn (DoctorFavourite $one): array => [
            'id' => $one->id,
            'name' => $names[$one->medicine_id] ?? '',
            // Null: it has left the list.
            'medicine' => $medicines[$one->medicine_id] ?? null,
            'marks' => $one->default_dose_marks, 'food' => $one->default_timing_kind, 'foodMinutes' => $one->default_timing_minutes,
            'days' => $one->default_duration_days, 'ownWords' => $one->default_instructions_bn,
        ])->all());
        usort($rows, static fn (array $a, array $b): int => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);

        return [
            'templates' => array_values($templates->map(static fn (DoctorTemplate $one): array => ['id' => $one->id, 'kind' => $one->kind, 'name' => $one->name, 'uses' => $one->use_count])->all()),
            'favourites' => $rows,
        ];
    }
}
