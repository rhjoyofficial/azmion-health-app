<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Payments\NightRunFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * How far one part of a nightly run has come (plan-WP-13 decision 42), so that a stopped night goes on where it stood.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(NightRunFactory::class)]
final class NightRun extends Model
{
    /** @use HasFactory<NightRunFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'night_runs';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'night' => 'immutable_date',
            'asked' => 'integer',
            'started_at' => 'immutable_datetime',
            'moved_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
