<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use App\Modules\Payments\Contracts\AskedTerms;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\MoneyApprovalFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something about money that needs a second person (plan-WP-13 decision 44). Asker, approver and the one who gets the money are
 * three people; the database compares them by login and by the hash of the phone. `decided_at` is stamped by the database.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $kind
 * @property string $subject_id
 * @property int $amount_taka
 * @property string|null $beneficiary_user_id
 * @property string $reason
 * @property array<string, mixed>|null $payload
 * @property string $payload_hash
 * @property string|null $account_enc the new account of a doctor who has left, while the question waits
 * @property string $requested_by
 * @property string $status
 * @property CarbonImmutable $expires_at
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(MoneyApprovalFactory::class)]
final class MoneyApproval extends Model
{
    /** @use HasFactory<MoneyApprovalFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'money_approvals';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['account_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_taka' => 'integer',
            'payload' => 'array',
            'account_enc' => 'encrypted',
            'expires_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function asTerms(): AskedTerms
    {
        return new AskedTerms($this->id, $this->kind, $this->subject_id, $this->payload ?? []);
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
