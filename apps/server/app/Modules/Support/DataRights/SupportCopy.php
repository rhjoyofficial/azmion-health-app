<?php

declare(strict_types=1);

namespace App\Modules\Support\DataRights;

use App\Core\DataRights\ExportBundle;
use App\Models\User;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\Support\Actions\Reviews\OwnReview;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ComplaintEvent;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\OwnComplaint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What support has of one person in the copy of their data (plan-WP-15 decision 43), the same rule as on their pages (OwnComplaint): the
 * words of a conversation or a complaint go into the copy of whoever wrote them, and our answer to somebody who may still read about the
 * person. Of what another member of the family wrote about them there is the number, the topic, the day and the state.
 *
 * Never in it: what we wrote for each other, the answer of a doctor (it is about the doctor), and that a doctor was asked.
 */
final class SupportCopy
{
    public function __construct(private readonly OwnComplaint $own) {}

    public function write(string $key, string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $login = User::query()->whereIn('id', DB::table('persons')->select('user_id')->where('id', $personId))->first();
        $this->conversations($part, $personId, $login);
        $this->complaints($part, $personId, $login);
        $this->reviews($part, $personId, $login);

        $bundle->put($key, $part->toArray());
    }

    private function conversations(SectionPart $part, string $personId, ?User $login): void
    {
        $threads = SupportThread::query()->where(fn (Builder $any) => $any->where('person_id', $personId)->when($login !== null, fn (Builder $also) => $also->orWhere('user_id', $login?->id)))
            ->with(['messages' => fn ($lines) => $lines->orderBy('sent_at')->orderBy('id')])->orderBy('created_at')->orderBy('id')->get();
        foreach ($threads as $thread) {
            $part->line('support_thread', SectionPart::word("support_kind.{$thread->kind}"), SectionPart::moment($thread->created_at));
            if ($thread->user_id !== $login?->id) {
                continue;
            }
            foreach ($thread->messages as $line) {
                $part->line($line->sender_side === 'user' ? 'support_own_words' : 'support_our_words', SectionPart::moment($line->sent_at), $line->body_enc);
            }
        }
    }

    /** What was given about their consults. The words go to whoever wrote them, as on the page (OwnReview). */
    private function reviews(SectionPart $part, string $personId, ?User $login): void
    {
        $reviews = Review::query()->where('author_side', 'patient')
            ->where(fn (Builder $any) => $any->whereIn('consult_id', DB::table('consults')->select('id')->where('person_id', $personId))->when($login !== null, fn (Builder $also) => $also->orWhere('author_user_id', $login?->id)))
            ->orderBy('created_at')->orderBy('id')->get();
        foreach ($reviews as $one) {
            $part->line('review', SectionPart::moment($one->created_at), "{$one->rating} / 5", SectionPart::word('review_state.'.OwnReview::state($one)));
            if ($one->comment_enc !== null && $one->author_user_id === $login?->id) {
                $part->line('support_own_words', $one->comment_enc);
            }
        }
    }

    private function complaints(SectionPart $part, string $personId, ?User $login): void
    {
        $complaints = Complaint::query()->whereNull('contact_message_id')
            ->where(fn (Builder $any) => $any->where('person_id', $personId)->when($login !== null, fn (Builder $also) => $also->orWhere('raised_by', $login?->id)))
            ->with(['events' => fn ($lines) => $lines->where('visible_to_patient', true)->whereNotNull('note_enc')->with('byUser')->orderBy('seq')])
            ->orderBy('created_at')->orderBy('id')->get();
        foreach ($complaints as $one) {
            $part->line('complaint', $one->number, SectionPart::word("complaint_topic.{$one->category}"), SectionPart::moment($one->created_at), SectionPart::word("complaint_state.{$one->status}"));
            if ($login !== null && OwnComplaint::wrote($login, $one)) {
                $part->line('support_own_words', $one->description_enc);
            }
            // A person without a login of their own has nobody but whoever asks for the copy, and that is checked before it is made.
            $readsAnswers = $login === null ? $one->person_id === $personId : $this->own->readsAnswers($login, $one);
            foreach ($one->events as $line) {
                $this->line($part, $one, $line, $login, $readsAnswers);
            }
        }
    }

    private function line(SectionPart $part, Complaint $one, ComplaintEvent $line, ?User $login, bool $readsAnswers): void
    {
        $isTheirs = $line->by_user_id === $one->raised_by || $line->byUser?->account_kind === 'patient';
        if ($isTheirs && $login !== null && $line->by_user_id === $login->id) {
            $part->line('support_own_words', SectionPart::moment($line->at), $line->note_enc);
        } elseif (! $isTheirs && $readsAnswers) {
            $part->line('support_our_words', SectionPart::moment($line->at), $line->note_enc);
        }
    }
}
