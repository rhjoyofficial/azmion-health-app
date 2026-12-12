<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Foundation\ServiceCheckFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One health check of one service (spec/02 service_checks, FR-FND-07).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(ServiceCheckFactory::class)]
final class ServiceCheck extends Model
{
    /** @use HasFactory<ServiceCheckFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'service_checks';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'checked_at' => 'immutable_datetime',
            'ok' => 'boolean',
            'latency_ms' => 'integer',
            'alert_sent_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
