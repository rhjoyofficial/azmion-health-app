<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Desk\DeskCount;
use App\Core\Desk\DeskLine;
use App\Core\Desk\DeskWork;
use App\Models\User;
use App\Modules\Support\Actions\Complaints\ListComplaints;
use App\Modules\Support\Actions\Contact\ContactDesk;
use App\Modules\Support\Models\SupportTask;
use App\Modules\Support\Models\SupportThread;

/** What waits for the office in the messages, the complaints and the reviews (plan-WP-24 decision 5). */
final readonly class SupportDesk implements DeskWork
{
    public function __construct(private DeskCount $count, private ComplaintReaders $complaints, private ContactReaders $contact) {}

    public function linesFor(User $staff): array
    {
        $answers = $staff->can(SupportPermissions::CHAT_ANSWER);
        $handles = $staff->can(SupportPermissions::COMPLAINT_HANDLE);

        return [
            ...($handles ? ['complaints' => fn (): ?DeskLine => $this->count->due($this->complaints->listed($staff)->whereIn('status', ListComplaints::IN_WORK), 'due_at', '/admin/complaints')] : []),
            ...($answers || $handles ? ['contact' => fn (): ?DeskLine => $this->count->due($this->contact->listed($staff)->whereIn('status', ContactDesk::IN_WORK), 'due_at', '/admin/support/contact')] : []),
            ...($answers ? ['support_chats' => fn (): ?DeskLine => $this->count->since(SupportThread::query()->where('status', 'open')->whereNotNull('last_message_at'), 'last_message_at', '/admin/support')] : []),
            ...($staff->can(SupportPermissions::TASKS_WORK) ? ['support_tasks' => fn (): ?DeskLine => $this->count->due(SupportTask::query()->whereIn('status', ['open', 'in_progress']), 'due_at', '/admin/support/tasks')] : []),
            // The page opens with the words of the patients.
            ...($staff->can(SupportPermissions::REVIEWS_MODERATE) ? ['reviews' => fn (): ?DeskLine => $this->count->since(ReviewDesk::of($staff)->where('author_side', 'patient')->where('status', 'pending'), 'created_at', '/admin/reviews')] : []),
        ];
    }
}
