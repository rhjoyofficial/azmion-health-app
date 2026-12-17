<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\DoctorPortal\DoctorFavouriteFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A medicine a doctor keeps at hand with default dose, timing and dose marks (spec/02 doctor_favourites, FR-DPT-04,
 * CR-14). doctor_id and medicine_id point at other modules: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DoctorFavouriteFactory::class)]
final class DoctorFavourite extends Model
{
    /** @use HasFactory<DoctorFavouriteFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_favourites';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'default_timing_minutes' => 'integer',
            'default_duration_days' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
