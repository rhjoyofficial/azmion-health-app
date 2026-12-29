<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Support\ComplaintStatementFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A question of ours to a doctor, in our own words, and the doctor's one answer (plan-WP-15 decision 29). The complaint itself is
 * never shown to the doctor. The database lets the answer in once and nothing else change. doctor_id points at Doctors: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $complaint_id
 * @property string $doctor_id
 * @property string $question_enc
 * @property bool $names_visit
 * @property string $asked_by
 * @property CarbonImmutable $asked_at
 * @property CarbonImmutable $answer_by
 * @property string|null $answer_enc
 * @property CarbonImmutable|null $answered_at
 * @property CarbonImmutable $created_at
 */
#[UseFactory(ComplaintStatementFactory::class)]
final class ComplaintStatement extends Model
{
    /** @use HasFactory<ComplaintStatementFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'complaint_statements';

    protected $guarded = [];

    // One question, one answer: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'question_enc' => 'encrypted',
            'answer_enc' => 'encrypted',
            'names_visit' => 'boolean',
            'asked_at' => 'immutable_datetime',
            'answer_by' => 'immutable_datetime',
            'answered_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Complaint, $this> */
    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class, 'complaint_id');
    }

    /** @return BelongsTo<User, $this> */
    public function askedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by');
    }
}
