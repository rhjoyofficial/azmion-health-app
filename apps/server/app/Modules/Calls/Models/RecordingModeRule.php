<?php

declare(strict_types=1);

namespace App\Modules\Calls\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Calls\RecordingModeRuleFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An admin override of the recording mode for a speciality, a consult type, or both (spec/02 recording_mode_rules,
 * FR-CALL-09, CR-10). One active rule per speciality and consult type. speciality_id points at Doctors: a uuid
 * attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string|null $speciality_id
 * @property string|null $booking_kind
 * @property string $mode
 * @property string $reason
 * @property string $set_by
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(RecordingModeRuleFactory::class)]
final class RecordingModeRule extends Model
{
    /** @use HasFactory<RecordingModeRuleFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'recording_mode_rules';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function setBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_by');
    }
}
