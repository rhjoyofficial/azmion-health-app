<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use Database\Factories\Payments\DoctorEarningFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * What one doctor earned with one booking or one duty shift (plan-WP-13 decisions 20 and 37). The share never changes; what a
 * refund takes back and the base of it only grow. 2100 is the sum of `share - taken back` of the rows not released.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
