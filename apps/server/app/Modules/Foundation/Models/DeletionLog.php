<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Foundation\DeletionLogFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One deletion, anonymisation or tombstone (spec/02 deletion_logs). APPEND-ONLY: the database refuses UPDATE and DELETE.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DeletionLogFactory::class)]
/** @property CarbonImmutable $deleted_at */
final class DeletionLog extends Model
{
    /** @use HasFactory<DeletionLogFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'deletion_logs';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'files_deleted' => 'integer',
            'deleted_at' => 'immutable_datetime',
            'shipped_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
