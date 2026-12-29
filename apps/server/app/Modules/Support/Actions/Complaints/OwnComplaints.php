<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ComplaintEvent;
use App\Modules\Support\Support\OwnComplaint;
use Illuminate\Http\Request;

/**
 * The complaints of a login (PA-101, plan-WP-15 decisions 21, 26 and 27): three states, our answers, and what they can do now. Never who of
 * our people wrote, never a line that is for our people alone.
 */
final class OwnComplaints
{
    public function __construct(private readonly OwnComplaint $own, private readonly ReopenComplaint $reopen, private readonly Clock $clock) {}

    /** @return Paginated<array<string, mixed>> the newest first */
    public function list(User $reader, Request $request, string $base): Paginated
    {
        return ListQuery::from($request)->defaultSort('-created_at')->cursor(OwnComplaint::of($reader))
            ->through(fn (Complaint $one): array => self::listed($one, $base));
    }

    /** @return array<string, mixed> */
    public function show(User $reader, string $id): array
    {
        $complaint = $this->own->find($reader, $id);
        $readsAnswers = $this->own->readsAnswers($reader, $complaint);
        $wrote = OwnComplaint::wrote($reader, $complaint);
        $until = $this->reopen->until($complaint);
        $isInWork = in_array($complaint->status, ListComplaints::IN_WORK, true);
        $lines = [];
        foreach (ComplaintLines::of($complaint)->where('visible_to_patient', true)->with('byUser')->get() as $line) {
            $isTheirs = ComplaintLines::isFromPerson($complaint, $line);
            // Their own words always, ours only while they have the right, those of somebody else never.
            if ($line->by_user_id === $reader->id || ($readsAnswers && ! $isTheirs)) {
                $lines[] = $this->line($line, ! $isTheirs);
            }
        }

        return [
            ...self::row($complaint),
            'words' => $wrote ? $complaint->description_enc : null,
            'lines' => $lines,
            'readsAnswers' => $readsAnswers,
            'canWrite' => $readsAnswers && $isInWork,
            'canAccept' => $readsAnswers && $complaint->status === 'resolved',
            'reopenUntil' => $readsAnswers && $until !== null && $this->clock->now()->lt($until) ? $until->toIso8601ZuluString() : null,
            // As long as it is open. It never says that somebody was told.
            'isDanger' => $isInWork && $complaint->urgent_at !== null && ($wrote
                || $complaint->events()->where('by_user_id', $reader->id)->where('at', $complaint->urgent_at->format('Y-m-d H:i:s.uP'))->exists()),
        ];
    }

    /** @return array<string, mixed> */
    private static function listed(Complaint $one, string $base): array
    {
        return [...self::row($one), 'url' => "{$base}/{$one->id}"];
    }

    /** @return array{id: string, number: string, topic: string, state: string, createdAt: string, dueAt: string|null} */
    private static function row(Complaint $one): array
    {
        return [
            'id' => $one->id, 'number' => $one->number, 'topic' => $one->category,
            'state' => match ($one->status) {
                'open' => 'received', 'resolved', 'closed' => 'closed', default => 'in_review'
            },
            'createdAt' => $one->created_at->toIso8601ZuluString(),
            'dueAt' => in_array($one->status, ListComplaints::IN_WORK, true) ? $one->due_at->toIso8601ZuluString() : null,
        ];
    }

    /** @return array{id: string, isOurs: bool, body: string|null, at: string, step: string|null} */
    private function line(ComplaintEvent $line, bool $isOurs): array
    {
        return [
            'id' => $line->id, 'isOurs' => $isOurs, 'body' => $line->note_enc, 'at' => $line->at->toIso8601ZuluString(),
            'step' => match (true) {
                $line->from_status === null => 'received',
                $line->to_status === 'resolved' => 'answered',
                $line->to_status === 'closed' => $isOurs ? 'ended' : 'accepted',
                in_array($line->from_status, ['resolved', 'closed'], true) => 'reopened',
                default => null,
            },
        ];
    }
}
