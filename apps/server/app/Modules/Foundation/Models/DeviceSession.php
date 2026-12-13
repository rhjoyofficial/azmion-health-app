<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Foundation\DeviceSessionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One signed-in app install or browser (spec/02 device_sessions, FR-ACC-13).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(DeviceSessionFactory::class)]
final class DeviceSession extends Model
{
    /** @use HasFactory<DeviceSessionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'device_sessions';

    protected $guarded = [];

    protected $hidden = ['push_token_enc', 'voip_token_enc', 'trust_token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'device_fingerprint_hash' => Bytea::class,
            'trust_token_hash' => Bytea::class,
            'push_token_enc' => 'encrypted',
            'voip_token_enc' => 'encrypted',
            'trusted_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'second_step_at' => 'immutable_datetime',
            'step_up_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
