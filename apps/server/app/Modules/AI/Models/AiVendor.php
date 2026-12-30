<?php

declare(strict_types=1);

namespace App\Modules\AI\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\AI\AiVendorFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An AI vendor the adapters can call (spec/02 ai_vendors, FR-AID-08). endpoint_env_key is the NAME of the env
 * variable that holds the endpoint and key, never the secret (the database refuses anything but an env-style
 * name). Which vendor serves a capability is the setting ai.adapter.<capability>.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $key
 * @property string $kind
 * @property list<string> $capabilities
 * @property string $endpoint_env_key
 * @property string|null $model
 * @property bool $is_active
 * @property string|null $terms_ref the contract; a company outside is never active without it
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(AiVendorFactory::class)]
final class AiVendor extends Model
{
    /** @use HasFactory<AiVendorFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'ai_vendors';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'capabilities' => PgArray::class,
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<AiJob, $this> */
    public function jobs(): HasMany
    {
        return $this->hasMany(AiJob::class, 'vendor_id');
    }
}
