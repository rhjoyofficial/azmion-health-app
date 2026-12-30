<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Contact;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Support\ContactNews;
use App\Modules\Support\Support\ContactReaders;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/**
 * The steps of our people with a message of the contact page (plan-WP-15 decision 32). A complaint ends only as a real one
 * (MakeComplaintOf), or as spam by an admin, and then the other admins hear of it.
 */
final class MoveContactMessage
{
    public function __construct(
        private readonly ContactDesk $desk,
        private readonly ContactReaders $readers,
        private readonly ContactNews $news,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** "I do this one". From a colleague only an admin takes it. @throws SupportProblem */
    public function take(User $staff, string $id): void
    {
        DB::transaction(function () use ($staff, $id): void {
            $message = $this->desk->lock($staff, $id);
            if ($message->assigned_to === $staff->id) {
                return;
            }
            if ($message->assigned_to !== null && ! $this->readers->isAdmin($staff)) {
                throw new SupportProblem('contact_taken');
            }
            $this->change($message, ['assigned_to' => $staff->id, 'status' => 'in_progress']);
        }, 3);
    }

    /** "This is a complaint": to the admins and the medical lead, for good. Operations read it no more. @throws SupportProblem */
    public function handOver(User $staff, string $id): void
    {
        DB::transaction(function () use ($staff, $id): void {
            $message = $this->desk->lock($staff, $id);
            if (ContactReaders::isPrivate($message)) {
                return;
            }
            $this->change($message, ['handed_over_at' => $this->clock->now(), 'assigned_to' => null, 'status' => 'open']);
            $this->news->waits($message);
        }, 3);
    }

    /** Answered, with a word about what became of it. @throws SupportProblem */
    public function done(User $staff, string $id, string $note): void
    {
        DB::transaction(function () use ($staff, $id, $note): void {
            $message = $this->desk->toEnd($staff, $id);
            if ($message->topic === 'complaint') {
                throw new SupportProblem('contact_only_complaint');
            }
            $this->end($message, $staff, 'done', $note);
        }, 3);
    }

    /** Nobody means anything with it. @throws SupportProblem */
    public function spam(User $staff, string $id, string $note): void
    {
        DB::transaction(function () use ($staff, $id, $note): void {
            $message = $this->desk->toEnd($staff, $id);
            $isPrivate = ContactReaders::isPrivate($message);
            if ($isPrivate && ! $this->readers->isAdmin($staff)) {
                throw new SupportProblem('contact_spam_admin');
            }
            $this->end($message, $staff, 'spam', $note);
            if ($isPrivate) {
                $this->news->spam($message, $staff);
            }
        }, 3);
    }

    /** Inside the transaction of the caller. */
    public function end(ContactMessage $message, User $staff, string $status, string $note): void
    {
        $this->change($message, ['status' => $status, 'outcome_note_enc' => $note, 'done_at' => $this->clock->now(), 'done_by' => $staff->id]);
    }

    /** @param  array<string, mixed>  $change */
    private function change(ContactMessage $message, array $change): void
    {
        $before = $message->status;
        $message->update($change);
        $this->audit->audit('support.contact_moved', $message, ['status' => $before], ['status' => $message->status, 'changed' => implode(',', array_keys($change))]);
    }
}
