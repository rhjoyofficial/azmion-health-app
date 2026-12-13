<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use Database\Factories\Foundation\FraudSignalFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A fraud rule hit for review (spec/02 fraud_signals, FR-FND-12).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(FraudSignalFactory::class)]
final class FraudSignal extends Model
{
    /** @use HasFactory<FraudSignalFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'fraud_signals';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'device_fingerprint_hash' => Bytea::class,
            'score' => 'integer',
            'details' => 'array',
            'reviewed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
