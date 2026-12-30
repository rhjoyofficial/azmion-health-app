<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ComplaintEvent;

/**
 * Every step of a complaint and its line (plan-WP-15 decision 27): the one writer of both, inside the transaction of the caller with the
 * row locked. The line names what was changed; without it the database refuses the commit (015025).
 */
final class ComplaintHistory
{
    /** Who reads the case, who handles it, what we answered and when it is late: column => the word of the line. */
    private const array NAMED = [
        'category' => 'category', 'clinical' => 'clinical', 'due_at' => 'due_at', 'consult_id' => 'consult_id', 'booking_id' => 'booking_id',
        'about_doctor_id' => 'about_doctor_id', 'about_user_id' => 'about_user_id', 'assigned_to' => 'assigned_to', 'resolution_enc' => 'answer',
    ];

    public function __construct(private readonly Clock $clock, private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $change
     * @param  bool  $forPerson  the person who complained reads the line; false: only our people
     */
    public function step(Complaint $complaint, string $byUserId, array $change, ?string $note, bool $forPerson): ComplaintEvent
    {
        $before = self::values($complaint);
        $from = $complaint->status;
        $complaint->update($change);
        // The database may have written the doctor of the visit itself.
        $complaint->refresh();
        $after = self::values($complaint);
        $changed = array_values(array_filter(self::NAMED, fn (string $word, string $column): bool => $before[$column] !== $after[$column], ARRAY_FILTER_USE_BOTH));

        return $this->line($complaint, $byUserId, $from, $changed, $note, $forPerson);
    }

    /** The first line of a new one. */
    public function begin(Complaint $complaint, User $by): ComplaintEvent
    {
        return $this->line($complaint, $by->id, null, [], null, true);
    }

    /** @param  list<string>  $changed */
    private function line(Complaint $complaint, string $byUserId, ?string $from, array $changed, ?string $note, bool $forPerson): ComplaintEvent
    {
        $now = $this->clock->now();
        $line = ComplaintEvent::query()->create([
            'complaint_id' => $complaint->id, 'from_status' => $from, 'to_status' => $complaint->status, 'by_user_id' => $byUserId,
            'visible_to_patient' => $forPerson, 'changed' => $changed, 'note_enc' => $note, 'at' => $now,
        ]);
        $this->audit->audit('support.complaint_moved', $complaint, ['status' => $from], ['status' => $complaint->status, 'changed' => implode(',', $changed)]);

        return $line;
    }

    /** @return array<string, string|bool|null> */
    private static function values(Complaint $complaint): array
    {
        $values = [];
        foreach (array_keys(self::NAMED) as $column) {
            $value = $complaint->getAttribute($column);
            $values[$column] = $value instanceof \DateTimeInterface ? $value->format('U.u') : $value;
        }

        return $values;
    }
}
