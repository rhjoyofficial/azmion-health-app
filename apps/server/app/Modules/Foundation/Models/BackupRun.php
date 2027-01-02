<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Foundation\BackupRunFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One copy of the database, copy of the files, or restore drill (spec/02 backup_runs, FR-FND-06).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $kind
 * @property string $status
 * @property CarbonImmutable $started_at
 * @property string|null $label the name of the copy in its store
 * @property CarbonImmutable|null $data_until
 * @property array<string, mixed>|null $row_counts
 * @property array<string, mixed>|null $proof
 */
#[UseFactory(BackupRunFactory::class)]
final class BackupRun extends Model
{
    /** @use HasFactory<BackupRunFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'backup_runs';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'size_bytes' => 'integer',
            'row_counts' => 'array',
            'data_until' => 'immutable_datetime',
            'proof' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
