<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Tasks;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\WhoToCall;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Support\LoginNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The one work list of the office (AD-18, plan-WP-15 decision 23), what is due first on top. An open task shows the name and the number
 * to call, and each number has its line in the access log. It says "please call", never what about: no value, no illness.
 *
 * A danger message names nobody here: the case itself is opened, and there it is asked again who may read it.
 */
final class ListTasks
{
    private const string NOBODY = '00000000-0000-0000-0000-000000000000';

    public function __construct(private readonly WhoToCall $whoToCall, private readonly AccessLogger $access, private readonly Clock $clock) {}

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

        // The rows and the lines of the access log together: no number leaves without its line.
        return new Paginated(DB::transaction(fn (): array => $this->rows($staff, $page->data)), $page->meta, $page->links);
    }

    /**
     * @param  list<SupportTask>  $tasks
     * @return list<array<string, mixed>>
     */
    private function rows(User $staff, array $tasks): array
    {
        $contacts = $this->contacts($tasks);
        $people = LoginNames::of(array_merge([], ...array_map(fn (SupportTask $task): array => [$task->assigned_to, $task->done_by], $tasks)));
        $seesBookings = $staff->can(BookingPermissions::READ_OFFICE);
        $now = $this->clock->now();

        $rows = [];
        $reads = [];
        foreach ($tasks as $task) {
            $isOpen = in_array($task->status, ['open', 'in_progress'], true);
            $contact = $contacts[$task->id] ?? null;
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
                'phone' => $isOpen ? $contact['phone'] ?? null : null,
                'isForPerson' => $task->person_id !== null,
                'tries' => $task->tries,
                'note' => $task->outcome_note_enc,
                'handledBy' => $people[$task->assigned_to] ?? null,
                'isMine' => $task->assigned_to === $staff->id,
                'endedBy' => $people[$task->done_by] ?? null,
                'endedAt' => $task->done_at?->toIso8601ZuluString(),
                'caseUrl' => self::caseUrl($task),
                'bookingUrl' => $task->booking_id !== null && $seesBookings ? "/admin/bookings/{$task->booking_id}" : null,
            ];
        }
        $this->access->logMany($reads, AccessBasis::StaffPermission);

        return $rows;
    }

    /**
     * The login the task names; else whoever can be called about the person; else what was typed on the contact page.
     *
     * @param  list<SupportTask>  $tasks
     * @return array<string, array{name: string|null, phone: string|null}> by task
     */
    private function contacts(array $tasks): array
    {
        $tasks = array_values(array_filter($tasks, fn (SupportTask $task): bool => $task->kind !== TaskKind::DangerMessage->value));
        $logins = User::query()->whereIn('id', array_filter(array_map(fn (SupportTask $task): ?string => $task->user_id, $tasks)))->get()->keyBy('id');
        $names = LoginNames::of($logins->keys()->all());
        $written = ContactMessage::query()->whereIn('id', self::sources($tasks, 'contact_message'))->get()->keyBy('id');
        $bookers = DB::table('bookings')->whereIn('id', array_filter(array_map(fn (SupportTask $task): ?string => $task->booking_id, $tasks)))->pluck('booked_by_user_id', 'id');
        $asked = [];
        foreach ($tasks as $task) {
            if ($task->person_id !== null && ! isset($logins[$task->user_id])) {
                $asked[$task->id] = ['person' => $task->person_id, 'booker' => $bookers[$task->booking_id] ?? self::NOBODY, 'consult' => $task->consult_id];
            }
        }
        $sides = $asked === [] ? [] : $this->whoToCall->of($asked);
        $persons = DB::table('persons')->whereIn('id', array_column($asked, 'person'))->pluck('display_name', 'id');

        $contacts = [];
        foreach ($tasks as $task) {
            $login = $logins[$task->user_id] ?? null;
            $message = $task->source_type === 'contact_message' ? $written[$task->source_id] ?? null : null;
            $contacts[$task->id] = match (true) {
                $login !== null => ['name' => $names[$login->id] ?? null, 'phone' => $login->status === 'active' || $login->status === 'locked' ? $login->phone_enc : null],
                $message !== null => ['name' => $message->name_enc, 'phone' => $message->phone_enc],
                default => ['name' => $sides[$task->id]['name'] ?? $persons[$task->person_id] ?? null, 'phone' => $sides[$task->id]['phone'] ?? null],
            };
        }

        return $contacts;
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

    /**
     * @param  list<SupportTask>  $tasks
     * @return list<string>
     */
    private static function sources(array $tasks, string $type): array
    {
        return array_values(array_filter(array_map(fn (SupportTask $task): ?string => $task->source_type === $type ? $task->source_id : null, $tasks)));
    }
}
