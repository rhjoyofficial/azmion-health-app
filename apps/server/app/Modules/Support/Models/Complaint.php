<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Support\ComplaintFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A complaint (spec/02 complaints, FR-NTF-04, BMDC 7.5) with its SLA due time; every status move is a
 * complaint_events row. description and resolution are encrypted. person_id and booking_id point at other modules
 * (Accounts, Booking), consult_id at Calls, about_doctor_id at Doctors: uuid attributes, not relations (module rule).
 * The database keeps what was filed, the way of the states and who may handle it (015025): a new one is read again with
 * refresh(), because the guard writes the doctor of the visit into it.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(ComplaintFactory::class)]
final class Complaint extends Model
{
    /** @use HasFactory<ComplaintFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'complaints';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'description_enc' => 'encrypted',
            'resolution_enc' => 'encrypted',
            'clinical' => 'boolean',
            'reopened_count' => 'integer',
            'due_at' => 'immutable_datetime',
            'urgent_at' => 'immutable_datetime',
            'urgent_seen_at' => 'immutable_datetime',
            'first_reply_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'soon_told_at' => 'immutable_datetime',
            'late_told_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function raisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return HasMany<ComplaintEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ComplaintEvent::class, 'complaint_id');
    }

    /** @return HasMany<ComplaintStatement, $this> The questions to doctors. */
    public function statements(): HasMany
    {
        return $this->hasMany(ComplaintStatement::class, 'complaint_id');
    }

    /** @return BelongsTo<ContactMessage, $this> The message of the contact page it was made of. */
    public function contactMessage(): BelongsTo
    {
        return $this->belongsTo(ContactMessage::class, 'contact_message_id');
    }
}
