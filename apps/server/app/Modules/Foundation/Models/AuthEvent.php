<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Foundation\AuthEventFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One security event behind the durable PIN and second-step locks (plan-WP-07 decision 12, R26). The database
 * refuses UPDATE; only the retention job deletes. Plain model (plan-WP-03 decision 8): the Actions own the rules.
 */
#[UseFactory(AuthEventFactory::class)]
final class AuthEvent extends Model
{
    /** @use HasFactory<AuthEventFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'auth_events';

    protected $guarded = [];

    protected $hidden = ['phone_hash'];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'phone_hash' => Bytea::class,
            'occurred_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
