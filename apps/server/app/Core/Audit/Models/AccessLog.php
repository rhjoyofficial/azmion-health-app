<?php

declare(strict_types=1);

namespace App\Core\Audit\Models;

use App\Core\Audit\AccessBasis;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One access_logs row, for reading ("who saw my data"). The table key is (id, occurred_at); id alone is unique.
 *
 * @property string $id
 * @property CarbonImmutable $occurred_at
 * @property string $user_id
 * @property string $role
 * @property string $person_id
 * @property string $subject_type
 * @property string $subject_id
 * @property AccessBasis $basis
 * @property string|null $emergency_access_id
 * @property string|null $ip
 */
final class AccessLog extends Model
{
    use ReadOnlyLog;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'basis' => AccessBasis::class,
        ];
    }
}
