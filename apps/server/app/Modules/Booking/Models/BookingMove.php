<?php

declare(strict_types=1);

namespace App\Modules\Booking\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Booking\BookingMoveFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One move of a booking to another time (plan-WP-12 decision 28). The booking keeps its number, consult and payment; this
 * row keeps the old time, for the limit of moves and for the share of a later cancel. APPEND-ONLY: the database refuses
 * UPDATE, DELETE and TRUNCATE. `cause` is `patient` or `doctor_out`; the second does not count against the limit.
 *
 * @property string $id
 * @property string $booking_id
 * @property CarbonImmutable $from_start
 * @property CarbonImmutable $to_start
 * @property string $moved_by
 * @property string $cause
 * @property CarbonImmutable $moved_at
 * @property CarbonImmutable|null $agreed_at the patient said that the doctor's new time fits; the one column that may still change, once
 * @property CarbonImmutable $created_at
 */
#[UseFactory(BookingMoveFactory::class)]
final class BookingMove extends Model
{
    /** @use HasFactory<BookingMoveFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'booking_moves';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'from_start' => 'immutable_datetime',
            'to_start' => 'immutable_datetime',
            'moved_at' => 'immutable_datetime',
            'agreed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id');
    }

    /** @return BelongsTo<User, $this> */
    public function movedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moved_by');
    }
}
