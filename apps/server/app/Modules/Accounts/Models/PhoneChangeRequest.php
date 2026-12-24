<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Core\Database\Casts\Bytea;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Accounts\PhoneChangeRequestFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request to move a login to a new phone number (spec/02 phone_change_requests, FR-ACC-14). Both numbers are kept
 * only as blind indexes (BlindIndex::PHONE).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * The columns of the support move (plan-WP-08 decision 37, migration 003080):
 *
 * @property string|null $new_phone_enc the new number, cleared when the move closes
 * @property string|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $objected_at
 * @property bool $returns the way back after a wrong move: the holder of a number the account left asks for it
 * @property bool|null $name_matched
 * @property bool|null $birth_date_matched
 * @property CarbonImmutable|null $checked_at when the first of the two people checked it: what an approval names
 * @property CarbonImmutable|null $refused_at staff refused it; NULL when it closed in any other way
 * @property CarbonImmutable|null $owner_warned_at the first warning the sender took to the old number; the wait counts from it
 * @property bool|null $face_matched the checker saw the face on a video call to the new number
 * @property string|null $old_number_answer what the old number said: knows, does_not_know or no_answer
 * @property int|null $wait_hours hours between the warning to the owner and the first approval, fixed when it was opened
 * @property int $tries how often this number asked for this account while the request was open
 * @property int $other_claims how often ANOTHER number asked for this account meanwhile
 * @property int $other_accounts how often this number asked for ANOTHER account meanwhile
 */
#[UseFactory(PhoneChangeRequestFactory::class)]
final class PhoneChangeRequest extends Model
{
    /** @use HasFactory<PhoneChangeRequestFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'phone_change_requests';

    protected $guarded = [];

    protected $hidden = ['old_phone_hash', 'new_phone_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'old_phone_hash' => Bytea::class,
            'new_phone_hash' => Bytea::class,
            'completed_at' => 'immutable_datetime',
            // plan-WP-08 decision 37: the support number move.
            'new_phone_enc' => 'encrypted',
            'approved_at' => 'immutable_datetime',
            'objected_at' => 'immutable_datetime',
            'owner_warned_at' => 'immutable_datetime',
            'checked_at' => 'immutable_datetime',
            'refused_at' => 'immutable_datetime',
            'name_matched' => 'boolean',
            'birth_date_matched' => 'boolean',
            'face_matched' => 'boolean',
            'wait_hours' => 'integer',
            'tries' => 'integer',
            'other_claims' => 'integer',
            'other_accounts' => 'integer',
            // The way back: the holder of a number the account left asks for it.
            'returns' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
