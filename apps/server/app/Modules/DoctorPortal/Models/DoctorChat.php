<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\DoctorPortal\DoctorChatFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A doctor-reviewed chat thread (spec/02 doctor_chats, FR-DPT-07, FR-AIP-06, FR-RX-12): from the AI helper, a
 * report follow-up in the free window, or a critical alert. A chat with a fee is born `awaiting_payment` and moves
 * to `waiting` only once its checkout is paid (RT-47). person_id, consult_id, the doctors and the checkout point at
 * other modules, ai_chat_session_id at the AI module: uuid attributes.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $person_id
 * @property string $origin
 * @property string|null $consult_id
 * @property int $fee_taka
 * @property string $status
 * @property string|null $assigned_doctor_id
 * @property string|null $checkout_id the basket that paid it, written in the step to `waiting`
 * @property CarbonImmutable|null $pay_by only with a fee
 * @property CarbonImmutable|null $assigned_at
 * @property string|null $claimed_shift_id
 * @property string|null $release_reason
 * @property CarbonImmutable|null $answered_at
 * @property CarbonImmutable $sla_due_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(DoctorChatFactory::class)]
final class DoctorChat extends Model
{
    /** @use HasFactory<DoctorChatFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'doctor_chats';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'fee_taka' => 'integer',
            'pay_by' => 'immutable_datetime',
            'release_reason' => 'encrypted',
            'assigned_at' => 'immutable_datetime',
            'answered_at' => 'immutable_datetime',
            'sla_due_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<DoctorChatMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(DoctorChatMessage::class, 'chat_id');
    }
}
