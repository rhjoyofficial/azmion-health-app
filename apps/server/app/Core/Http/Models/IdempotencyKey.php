<?php

declare(strict_types=1);

namespace App\Core\Http\Models;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One remembered Idempotency-Key (spec/02 idempotency_keys). Written only by IdempotencyKeys (atomic SQL);
 * this model exists for reads in tests and for model:prune.
 *
 * @property string $id
 * @property string $user_id
 * @property string $key
 * @property string $route
 * @property int|null $response_status
 * @property string|array<array-key, mixed>|null $response_body the encrypted answer; an array only in rows from before the encryption
 * @property CarbonImmutable|null $locked_until
 * @property string|null $lock_token
 * @property CarbonImmutable $expires_at
 */
final class IdempotencyKey extends Model
{
    use HasUuids;
    use MassPrunable;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /**
     * Expired and not running: a key past api.idempotency_hours is forgotten (spec/05 1.6).
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        $now = app(Clock::class)->now()->format('Y-m-d H:i:s.uP');

        return self::query()
            ->where('expires_at', '<=', $now)
            ->where(fn (Builder $lock) => $lock->whereNull('locked_until')->orWhere('locked_until', '<=', $now));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'response_status' => 'integer',
            'response_body' => 'array',
            'locked_until' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }
}
