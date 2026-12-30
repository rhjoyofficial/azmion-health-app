<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\PayoutHoldFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * No money goes to this doctor until two people lift it (plan-WP-13, 013020): the number of the login was changed and its second step reset,
 * or somebody of finance stopped it by hand. One open row per doctor and reason.
 *
 * @property string $id
 * @property string $doctor_id
 * @property string $reason
 * @property CarbonImmutable $opened_at
 * @property string|null $opened_by
 * @property CarbonImmutable|null $lifted_at
 * @property string|null $lifted_by
 * @property string|null $lift_note
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(PayoutHoldFactory::class)]
final class PayoutHold extends Model
{
    /** @use HasFactory<PayoutHoldFactory> */
    use HasFactory, ModuleRecord;

    public const string RECOVERY = 'recovery_paired';

    public const string BY_HAND = 'by_hand';

    protected $table = 'payout_holds';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'opened_at' => 'immutable_datetime',
            'lifted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
