<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Tasks;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Support\LoginNames;
use App\Modules\Support\Support\OwnSide;
use App\Modules\Support\Support\SupportProblem;
use App\Modules\Support\Support\TaskContacts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The one work list of the office (AD-18, plan-WP-15 decision 23), what is due first on top. An open task shows the name and the
 * masked number; the whole one comes from number(), and no number leaves without its line. It says "please call", never what about: no
 * value, no illness.
 *
 * A danger message names nobody here: the case itself is opened, and there it is asked again who may read it.
 */
final class ListTasks
{
    public function __construct(
        private readonly TaskContacts $contacts,
        private readonly AccessLogger $access,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly OwnSide $sides,
    ) {}

    /** @return Paginated<array<string, mixed>> of SupportTaskRow */
    public function handle(User $staff, Request $request): Paginated
    {
        $state = $request->input('filter.state', 'open');
        $tasks = SupportTask::query();
        match ($state) {
            'open' => $tasks->whereIn('status', ['open', 'in_progress']),
            'unreachable' => $tasks->where('status', 'unreachable'),
            'done' => $tasks->where('status', 'done'),
            default => throw InvalidListQuery::filter('state', 'Not a state of a task.'),
        };
        $page = ListQuery::from($request)->filters([
            'state' => fn (Builder $query, string $state): Builder => $query,
            'kind' => fn (Builder $query, string $kind): Builder => $query->where('kind', TaskKind::tryFrom($kind)->value ?? throw InvalidListQuery::filter('kind', 'Not a kind of task.')),
            'mine' => fn (Builder $query, string $on): Builder => $query->where('assigned_to', $on === '1' ? $staff->id : throw InvalidListQuery::filter('mine', 'Only 1.')),
            'task' => fn (Builder $query, string $id): Builder => $query->whereKey($id),
        ])->defaultSort($state === 'open' ? 'due_at' : '-due_at')->cursor($tasks);

        // The rows and the lines of the access log together: a name stands in them.
        return new Paginated(DB::transaction(fn (): array => $this->rows($staff, $page->data)), $page->meta, $page->links);
    }

    /**
     * The whole number of an open task, asked again at this moment, and written down with the name of the one who asked.
     *
     * @throws SupportProblem colleague_does
     */
    public function number(User $staff, string $taskId): ?string
    {
        $isAlone = $this->sides->isCalledAlone($staff, $taskId);

        return DB::transaction(function () use ($taskId, $isAlone): ?string {
            $task = SupportTask::query()->findOrFail($taskId);
            $phone = in_array($task->status, ['open', 'in_progress'], true) ? $this->contacts->of([$task])[$task->id]['phone'] ?? null : null;
            if ($phone !== null) {
                $this->audit->audit('support.number_shown', $task);
                if ($isAlone) {
                    $this->sides->calledAlone($task);
                }
                if ($task->person_id !== null) {
                    $this->access->log($task->person_id, $task, AccessBasis::StaffPermission);
                }
            }

            return $phone;
        });
    }

    /**
     * @param  list<SupportTask>  $tasks
     * @return list<array<string, mixed>>
     */
    private function rows(User $staff, array $tasks): array
    {
        $contacts = $this->contacts->of($tasks);
        $people = LoginNames::of(array_merge([], ...array_map(fn (SupportTask $task): array => [$task->assigned_to, $task->done_by], $tasks)));
        $own = $this->sides->among($staff, array_map(OwnSide::loginOf(...), $tasks));
        $alone = $this->sides->withNobodyElse($staff, array_keys($own));
        $seesBookings = $staff->can(BookingPermissions::READ_OFFICE);
        $now = $this->clock->now();

        $rows = [];
        $reads = [];
        foreach ($tasks as $task) {
            $isOpen = in_array($task->status, ['open', 'in_progress'], true);
            $contact = $contacts[$task->id] ?? null;
            $isOwnSide = isset($own[OwnSide::loginOf($task) ?? '']);
            $isNobodyElse = $isOwnSide && isset($alone[OwnSide::loginOf($task) ?? '']);
            if ($isOpen && $contact !== null && $task->person_id !== null) {
                $reads[] = ['person' => $task->person_id, 'subject' => $task];
            }
            $rows[] = [
                'id' => $task->id,
                'kind' => $task->kind,
                'state' => $task->status,
                'dueAt' => $task->due_at->toIso8601ZuluString(),
                'isLate' => $isOpen && $task->due_at->lt($now),
                'name' => $contact['name'] ?? null,
                'phone' => $isOpen && (! $isOwnSide || $isNobodyElse) && ($contact['phone'] ?? null) !== null ? BdPhone::mask($contact['phone']) : null,
                'isForPerson' => $task->person_id !== null,
                'tries' => $task->tries,
                'note' => $isOwnSide ? null : $task->outcome_note_enc,
                'handledBy' => $people[$task->assigned_to] ?? null,
                'isMine' => $task->assigned_to === $staff->id,
                'endedBy' => $people[$task->done_by] ?? null,
                'endedAt' => $task->done_at?->toIso8601ZuluString(),
                'caseUrl' => $isOwnSide ? null : self::caseUrl($task),
                'isOwnSide' => $isOwnSide,
                'isNobodyElse' => $isNobodyElse,
                'bookingUrl' => $task->booking_id !== null && $seesBookings ? "/admin/bookings/{$task->booking_id}" : null,
            ];
        }
        $this->access->logMany($reads, AccessBasis::StaffPermission);

        return $rows;
    }

    private static function caseUrl(SupportTask $task): ?string
    {
        return match ($task->source_type) {
            'support_thread' => "/admin/support/threads/{$task->source_id}",
            'contact_message' => "/admin/support/contact/{$task->source_id}",
            'complaint' => "/admin/complaints/{$task->source_id}",
            default => null,
        };
    }
}
