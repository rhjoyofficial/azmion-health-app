<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per call server: its last good look and when it was started (plan-WP-16 decision 10).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $node
 * @property CarbonImmutable|null $last_good_at
 * @property CarbonImmutable|null $livekit_started_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class CallLookState extends Model
{
    use ModuleRecord;

    protected $table = 'call_look_state';

    protected $primaryKey = 'node';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'last_good_at' => 'immutable_datetime',
            'livekit_started_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
