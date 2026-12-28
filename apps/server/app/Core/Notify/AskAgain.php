<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\Models\MessageLog;
use App\Core\People\Contracts\SwitchedOffPeople;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Who may still hear it, and is it still true (plan-WP-15 decisions 9 and 13)? Asked for every message at every try, because
 * between writing and sending a login may have been closed, a caregiver removed or a consult cancelled.
 *
 * Fail closed: a circle or a thing that nobody answers for is not sent, nor a text that names no thing (NoticeRules has the few that
 * need none). The reason `nobody_to_ask` and an error in the log
 * show it, and a test holds that every thing a sender writes about has an answer.
 */
final class AskAgain
{
    /** @var array<string, Closure(): MayStillHear> */
    private array $circles = [];

    /** @var array<string, Closure(): MayStillHear> */
    private array $viewers = [];

    /** @var array<string, Closure(): StillTrue> */
    private array $things = [];

    public function __construct(private readonly SwitchedOffPeople $people) {}

    /** @param  Closure(): MayStillHear  $answer */
    public function circle(Circle $circle, Closure $answer): void
    {
        $this->circles[$circle->value] = $answer;
    }

    /** @param  Closure(): StillTrue  $answer */
    public function about(string $type, Closure $answer): void
    {
        $this->things[$type] = $answer;
    }

    /**
     * Asked besides the circle, also where the circle asks nobody: for a thing that can be hidden from one login of a person's side,
     * or whose readers are found in a way of their own.
     *
     * @param  Closure(): MayStillHear  $answer
     */
    public function shownTo(string $type, Closure $answer): void
    {
        $this->viewers[$type] = $answer;
    }

    public function answersFor(Circle|string $asked): bool
    {
        return $asked instanceof Circle ? $asked->asksNobody() || isset($this->circles[$asked->value]) : isset($this->things[$asked]);
    }

    /** The word of the first "no", or null: it may go. */
    public function reasonNotToSend(MessageLog $row): ?string
    {
        return ($this->isSwitchedOff($row) ? 'switched_off' : null) ?? $this->circleSaysNo($row) ?? $this->isNotTrue($row);
    }

    /**
     * Nothing goes to a login that is closed, and nothing about a person who is switched off (CR-28, plan-WP-08 decision 51),
     * except the words NoticeRules names, and the account news of a child to the people who answer for it.
     */
    private function isSwitchedOff(MessageLog $row): bool
    {
        if (NoticeRules::goesInAnyCase($row->template_key)) {
            return false;
        }
        if ($row->user_id !== null && DB::table('users')->where('id', $row->user_id)->whereNotNull('closed_at')->exists()) {
            return true;
        }
        if ($row->person_id === null || ! $this->people->isOff($row->person_id)) {
            return false;
        }

        return ! str_starts_with($row->template_key, 'accounts.')
            || DB::table('persons')->where('id', $row->person_id)->whereNotNull('user_id')->exists();
    }

    /** Asked for every text, also for those that a switched-off login must hear. */
    private function circleSaysNo(MessageLog $row): ?string
    {
        $circle = Circle::from($row->circle);
        if (! $this->answersFor($circle)) {
            return $this->nobodyToAsk($row, $circle->value);
        }

        $about = $row->about();
        $viewer = $about === null ? null : $this->viewers[$about->type] ?? null;
        $asked = [$circle->asksNobody() ? null : $this->circles[$circle->value], $circle === Circle::Number ? null : $viewer];
        foreach (array_filter($asked) as $answer) {
            if ($row->user_id === null || ! $answer()->mayStillHear($row->user_id, $row->person_id, $about)) {
                return 'not_in_circle';
            }
        }

        return null;
    }

    private function isNotTrue(MessageLog $row): ?string
    {
        $about = $row->about();
        if ($about === null) {
            // An erasure takes the thing and the person out of a word that may still leave (EndMessagesOf). Else a sender forgot it.
            return NoticeRules::tellsWhatHappened($row->template_key) || ($row->person_id === null && NoticeRules::goesInAnyCase($row->template_key))
                ? null : $this->nobodyToAsk($row, 'about');
        }
        if (! isset($this->things[$about->type])) {
            return $this->nobodyToAsk($row, $about->type);
        }

        return $this->things[$about->type]()->isStillTrue($about->id, $row->template_key, $row->valid_until) ? null : 'not_true_any_more';
    }

    private function nobodyToAsk(MessageLog $row, string $asked): string
    {
        Log::error('message.nobody_to_ask', ['message' => $row->id, 'template' => $row->template_key, 'asked' => $asked]);

        return 'nobody_to_ask';
    }
}
