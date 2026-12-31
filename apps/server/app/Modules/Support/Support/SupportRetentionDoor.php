<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Models\SupportThread;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The one class that ends a chat, a complaint, a review or a message of the contact page after its years, with its lines (plan-WP-15 decision 40).
 * It opens `dorodi.support_retention` for one case at a time. WP-25 calls it, with the years of `retention.support.years`,
 * `retention.complaints.years` and `retention.reviews.years`; the short life of the other messages of the contact page is EndContactMessagesJob.
 *
 * LegalHolds is asked first, for the person of the case, of the login that filed it and of whoever has the number of the sender. The
 * database asks again, and also whether the case ended more than a year ago: `support_case_may_go()` (015020).
 */
final class SupportRetentionDoor
{
    private const string FLAG = 'dorodi.support_retention';

    public function __construct(private readonly LegalHolds $holds) {}

    /** @return bool false: it is gone already, or a legal hold stands on it */
    public function endThread(string $id): bool
    {
        return $this->end(function () use ($id): bool {
            $thread = SupportThread::query()->whereKey($id)->lockForUpdate()->first();

            return $thread !== null && ! $this->isHeld($thread->person_id, $thread->user_id) && $thread->delete() === true;
        });
    }

    /** With the message of the contact page it was made of. */
    public function endComplaint(string $id): bool
    {
        return $this->end(function () use ($id): bool {
            $complaint = Complaint::query()->whereKey($id)->lockForUpdate()->first();
            $message = $complaint?->contact_message_id === null ? null : ContactMessage::query()->whereKey($complaint->contact_message_id)->lockForUpdate()->first();
            if ($complaint === null || $this->isHeld($complaint->person_id, $complaint->raised_by, $message)) {
                return false;
            }

            return $complaint->delete() === true && ($message === null || $message->delete() === true);
        });
    }

    /** Its years begin when it was given. The number of the doctor loses its stars with the next monthly step, as if it was taken back. */
    public function endReview(string $id): bool
    {
        return $this->end(function () use ($id): bool {
            $review = Review::query()->whereKey($id)->lockForUpdate()->first();
            $person = $review === null ? null : DB::table('consults')->where('id', $review->consult_id)->value('person_id');

            return $review !== null && ! $this->isHeld(is_string($person) ? $person : null, $review->author_user_id) && $review->delete() === true;
        });
    }

    /** One of the topic "complaint" that was spam, or one that the office had handed over; without a complaint of its own. */
    public function endContactMessage(string $id): bool
    {
        return $this->end(function () use ($id): bool {
            $message = ContactMessage::query()->whereKey($id)->lockForUpdate()->first();

            return $message !== null && ! $this->isHeld(null, null, $message) && $message->delete() === true;
        });
    }

    /** @param  Closure(): bool  $work */
    private function end(Closure $work): bool
    {
        return DB::transaction(function () use ($work): bool {
            DB::select('SELECT set_config(?, ?, true)', [self::FLAG, 'on']);
            $isEnded = $work();
            DB::select('SELECT set_config(?, ?, true)', [self::FLAG, '']);

            return $isEnded;
        }, 2);
    }

    private function isHeld(?string $personId, ?string $loginId, ?ContactMessage $message = null): bool
    {
        $people = DB::table('persons')->join('users', 'users.id', '=', 'persons.user_id')
            ->where(fn ($one) => $one->where('users.id', $loginId)
                ->when($message?->phone_hash !== null, fn ($or) => $or->orWhereRaw('users.phone_hash = (SELECT phone_hash FROM contact_messages WHERE id = ?)', [$message?->id])))
            ->pluck('persons.id')->push($personId)->filter();

        return $people->contains(fn (mixed $id): bool => $this->holds->blocks((string) $id));
    }
}
