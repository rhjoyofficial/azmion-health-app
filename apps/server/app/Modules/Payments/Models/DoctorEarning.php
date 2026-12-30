<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\DoctorEarningFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * What one doctor earned with one booking or one duty shift (plan-WP-13 decisions 20 and 37). The share never changes; what a
 * refund takes back and the base of it only grow. 2100 is the sum of `share - taken back` of the rows not released.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $doctor_id
 * @property string $kind
 * @property string|null $booking_id
 * @property string|null $duty_shift_id
 * @property int $share_taka
 * @property int $clawed_back_taka
 * @property int $base_taka
 * @property CarbonImmutable $earned_at
 * @property CarbonImmutable|null $release_at
 * @property CarbonImmutable|null $released_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $needs_decision_at the doctor did not come and the refund left something: two people say who gets it
 * @property string|null $posted_entry_id
 * @property string|null $released_entry_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(DoctorEarningFactory::class)]
final class DoctorEarning extends Model
{
    /** @use HasFactory<DoctorEarningFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_earnings';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'share_taka' => 'integer',
            'clawed_back_taka' => 'integer',
            'base_taka' => 'integer',
            'earned_at' => 'immutable_datetime',
            'release_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'needs_decision_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
