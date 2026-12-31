<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\ModuleRecord;
use App\Core\Database\Casts\Bytea;
use App\Models\User;
use Database\Factories\Foundation\ExportJobFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A data export: "my data", an admin report or a FHIR bundle (spec/02 export_jobs, FR-ACC-11, FR-ADM-08, FR-FND-08).
 * person_id (Accounts) and file_id (Core files) are uuid attributes, not relations (module rule).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(ExportJobFactory::class)]
final class ExportJob extends Model
{
    /** @use HasFactory<ExportJobFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'export_jobs';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'params' => 'array',
            'row_count' => 'integer',
            'fhir_validation' => 'array',
            'as_of' => 'immutable_datetime',
            'params_hash' => Bytea::class,
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
