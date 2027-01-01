<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Admin\IncidentEventFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One status move or note on an incident (spec/02 incident_events). APPEND-ONLY: the database refuses UPDATE,
 * DELETE and TRUNCATE. from_status is NULL on the first event.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $incident_id
 * @property string|null $from_status
 * @property string $to_status
 * @property string|null $from_severity how bad it was taken to be, when it turned out worse in this step
 * @property string|null $to_severity
 * @property string|null $note_enc
 * @property string $by_user_id
 * @property CarbonImmutable $at
 * @property CarbonImmutable $created_at
 */
#[UseFactory(IncidentEventFactory::class)]
final class IncidentEvent extends Model
{
    /** @use HasFactory<IncidentEventFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'incident_events';

    protected $guarded = [];

    protected $hidden = ['note_enc'];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'note_enc' => 'encrypted',
            'at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Incident, $this> */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class, 'incident_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by_user_id');
    }
}
