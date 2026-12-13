<?php

declare(strict_types=1);

namespace App\Modules\Booking\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Database\Factories\Booking\AssistSessionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A health worker's scope over one patient (spec/02 assist_sessions, FR-BKG-14, lead RT-08). The database allows
 * one open session per worker and person, and a 'lookup_code' session only with its code verified.
 * person_id points at Accounts, consult_id at consults (WP-04): uuid attributes, not relations.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory(AssistSessionFactory::class)]
final class AssistSession extends Model
{
    /** @use HasFactory<AssistSessionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'assist_sessions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'code_verified_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function healthWorker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'health_worker_user_id');
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id');
    }
}
