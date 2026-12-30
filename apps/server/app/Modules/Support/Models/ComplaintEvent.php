<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Casts\PgArray;
use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Support\ComplaintEventFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One status move or note on a complaint (spec/02 complaint_events). APPEND-ONLY: the database refuses UPDATE,
 * DELETE and TRUNCATE. from_status is empty on the first event; the note is encrypted. `changed` names the fields that this line
 * accounts for, `seq` is the order in which the lines were written (015025).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $complaint_id
 * @property string|null $from_status
 * @property string $to_status
 * @property string|null $note_enc
 * @property string $by_user_id
 * @property bool $visible_to_patient
 * @property CarbonImmutable $at
 * @property CarbonImmutable $created_at
 * @property list<string> $changed
 * @property int $seq
 */
#[UseFactory(ComplaintEventFactory::class)]
final class ComplaintEvent extends Model
{
    /** @use HasFactory<ComplaintEventFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'complaint_events';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'note_enc' => 'encrypted',
            'visible_to_patient' => 'boolean',
            'changed' => PgArray::class,
            'seq' => 'integer',
            'at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Complaint, $this> */
    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class, 'complaint_id');
    }

    /** @return BelongsTo<User, $this> */
    public function byUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by_user_id');
    }
}
