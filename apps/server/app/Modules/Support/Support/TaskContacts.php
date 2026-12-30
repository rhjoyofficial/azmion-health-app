<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Models\User;
use App\Modules\Accounts\Support\WhoToCall;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Models\SupportTask;
use Illuminate\Support\Facades\DB;

/**
 * Whom to call about a task, asked anew each time: somebody who has left the family meanwhile is not called. The numbers are whole;
 * the caller masks them, or writes down who has seen one.
 *
 * A login that its owner has frozen gives no number: the owner said "this move was not me", so the number that stands there is of the
 * one who took it over. The owner comes to us, and the office leads them to the ways of WP-07 and WP-08.
 */
final class TaskContacts
{
    private const string NOBODY = '00000000-0000-0000-0000-000000000000';

    public function __construct(private readonly WhoToCall $whoToCall) {}

    /**
     * The login the task names; else whoever can be called about the person; else what was typed on the contact page.
     *
     * @param  list<SupportTask>  $tasks
     * @return array<string, array{name: string|null, phone: string|null}> by task
     */
    public function of(array $tasks): array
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
                $login !== null => ['name' => $names[$login->id] ?? null, 'phone' => $task->kind !== TaskKind::LockedOut->value && in_array($login->status, ['active', 'locked'], true) ? $login->phone_enc : null],
                $message !== null => ['name' => $message->name_enc, 'phone' => $message->phone_enc],
                default => ['name' => $sides[$task->id]['name'] ?? $persons[$task->person_id] ?? null, 'phone' => $sides[$task->id]['phone'] ?? null],
            };
        }

        return $contacts;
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
