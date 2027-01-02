<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Foundation\FraudSignalFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A fraud rule hit for review (spec/02 fraud_signals, FR-FND-12).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $signal many_accounts_one_device|repeated_refunds|coupon_abuse|otp_flood|other
 * @property string $subject_type user|users|person|device|number|network
 * @property string $subject_id
 * @property string|null $device_fingerprint_hash
 * @property int $score
 * @property array<string, mixed> $details
 * @property string $status open|dismissed|confirmed
 * @property int $amount
 * @property int $times
 * @property string|null $reviewed_by
 * @property string|null $decided_note
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $last_at
 * @property CarbonImmutable|null $reviewed_at
 * @property CarbonImmutable|null $quiet_until
 */
#[UseFactory(FraudSignalFactory::class)]
final class FraudSignal extends Model
{
    /** @use HasFactory<FraudSignalFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'fraud_signals';

    protected $guarded = [];

    protected $hidden = ['device_fingerprint_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'device_fingerprint_hash' => Bytea::class,
            'score' => 'integer',
            'details' => 'array',
            'reviewed_at' => 'immutable_datetime',
            'amount' => 'integer',
            'times' => 'integer',
            'last_at' => 'immutable_datetime',
            'quiet_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
