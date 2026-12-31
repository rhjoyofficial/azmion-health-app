<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Helper;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Support\Helper\DangerInTalk;
use App\Modules\AI\Support\Helper\HelperLimit;
use App\Modules\AI\Support\Helper\HelperProblem;
use App\Modules\AI\Support\Helper\HelperReplies;
use App\Modules\AI\Support\Helper\NeverWords;
use App\Modules\AI\Support\Helper\PublishedTopics;
use App\Modules\AI\Support\Helper\Refusal;
use App\Modules\AI\Support\Helper\Talks;
use App\Modules\AI\Support\Helper\TalkTasks;
use App\Modules\AI\Work\TriageWork;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * One line of a person to the helper (plan-WP-21 decisions 1 to 10), in this order:
 *
 *   whose talk > the words of a danger > too often > empty or too long > a talk that knows a danger > a pressed topic >
 *   what the helper never answers > the AI sorts.
 *
 * THE WORDS OF A DANGER COME BEFORE EVERYTHING THAT CAN SAY NO. Whoever writes them gets the answer with 999, also over the limit, in a text
 * that is too long, with every switch off, without an AI, and when nothing can be stored. After them no text of the helper follows in this
 * talk. What waits for the AI has an answer in any case: HelperWork writes it when the task ends.
 */
final readonly class SendHelperMessage
{
    public const int LONGEST = 1000;

    /** So much of a longer text is still read for a danger, and so much of it is kept. A technical end. */
    private const int LONGEST_READ = 20000;

    private const int LONGEST_KEPT = 4000;

    public function __construct(
        private Talks $talks,
        private OpenTalk $open,
        private DangerInTalk $danger,
        private HelperLimit $limit,
        private TalkTasks $tasks,
        private PublishedTopics $topics,
        private HelperReplies $replies,
        private AskAi $ask,
        private SettingsService $settings,
    ) {}

    /**
     * @param  string  $clientKey  one press: sent again it is the same line
     * @param  string|null  $topic  the code of a topic whose button was pressed; then $text counts for nothing
     *
     * @throws HelperProblem
     */
    public function handle(User $user, string $talkId, string $clientKey, string $text, ?string $topic = null): SentLine
    {
        $talk = $this->talks->mine($user, $talkId);
        $text = $topic === null ? trim(mb_substr(mb_scrub($text, 'UTF-8'), 0, self::LONGEST_READ)) : '';
        if (! $this->danger->isReady()) {
            throw HelperProblem::closed();
        }
        // Read before anything is locked, so that nothing that hangs can hide it.
        $isDanger = $text !== '' && $this->danger->in($talk, $text);
        $wait = $this->isSentAlready($user, $talk, $clientKey) ? null : $this->limit->wait($user);
        if ($isDanger && $wait !== null && $talk->highest_triage === Talks::DANGER) {
            // The talk knows it already. The answer is the same; only the flood is not kept.
            return new SentLine($talk->id, isDanger: true, isKept: false);
        }
        try {
            return DB::transaction(fn (): SentLine => $this->store($user, $talk, $clientKey, $text, $topic, $isDanger, $wait), 3);
        } catch (HelperProblem|HttpExceptionInterface|DeadlockException $answer) {
            // DeadlockException: only inside a transaction of the caller, who has to begin again.
            throw $answer;
        } catch (Throwable $failure) {
            if (! $isDanger) {
                throw $failure;
            }
            report($failure);

            return new SentLine($talk->id, isDanger: true, isKept: false);
        }
    }

    private function store(User $user, AiChatSession $asked, string $clientKey, string $text, ?string $topic, bool $isDanger, ?int $wait): SentLine
    {
        $talk = $this->talks->hold($asked->id);
        if ($this->isSentAlready($user, $talk, $clientKey)) {
            return $this->again($user, $talk, $clientKey);
        }
        if ($talk->closed_at !== null) {
            // The words go on in the talk that is open now, so nobody has to write them twice, and a danger is never told "closed".
            $talk = $this->open->held($user, $talk->person_id);
        }
        // Once more with the talk held: another window may have written the line before this one.
        if ($isDanger || ($text !== '' && $this->danger->in($talk, $text))) {
            return $this->warn($user, $talk, $clientKey, $text);
        }
        if ($wait !== null) {
            throw new HelperProblem('helper_wait', 429, ['retryAfter' => $wait]);
        }
        $pressed = $topic === null ? null : ($this->topics->byCode($topic) ?? throw new HelperProblem('helper_topic_gone', 422));
        if ($pressed === null && $text === '') {
            throw new HelperProblem('helper_empty', 422);
        }
        if (mb_strlen($text) > self::LONGEST) {
            throw new HelperProblem('helper_too_long', 422, ['longest' => self::LONGEST]);
        }
        $line = $this->line($talk, $clientKey, $pressed === null ? $text : $pressed->{'title_'.HelperReplies::language($user->id)}, null);
        if ($talk->highest_triage === Talks::DANGER) {
            $this->replies->danger($talk, null);

            return new SentLine($talk->id, isDanger: true);
        }
        match (true) {
            $pressed !== null => $this->settings->fresh('helper.general_info') === true ? $this->replies->topic($talk, $pressed) : $this->replies->refused($talk, Refusal::SwitchOff),
            ($never = NeverWords::in($text)) !== null => $this->replies->refused($talk, $never),
            default => $this->sort($talk, $line),
        };

        return new SentLine($talk->id, isDanger: false);
    }

    private function warn(User $user, AiChatSession $talk, string $clientKey, string $text): SentLine
    {
        // What was asked before gets no ordinary answer below the warning.
        $this->tasks->stop($talk);
        $checkId = $this->danger->keep($user, $talk, $text);
        $this->line($talk, $clientKey, mb_substr($text, 0, self::LONGEST_KEPT), Talks::DANGER, $checkId);
        $this->replies->danger($talk, $checkId);

        return new SentLine($talk->id, isDanger: true);
    }

    /** How urgent is it? While nobody knows, nothing but "a doctor should look at this" may be said. */
    private function sort(AiChatSession $talk, AiChatMessage $line): void
    {
        $job = $this->ask->handle(AiKind::Triage, TriageWork::SWITCH, $line->id);
        if ($job === null || ! in_array($job->status, ['queued', 'running'], true)) {
            $this->replies->beyondNormal($talk, $job?->id);
        }
    }

    private function line(AiChatSession $talk, string $clientKey, string $text, ?string $level, ?string $checkId = null): AiChatMessage
    {
        return $this->talks->write($talk, ['role' => 'user', 'client_key' => $clientKey, 'body_enc' => $text, 'triage_class' => $level, 'danger_check_id' => $checkId]);
    }

    private function again(User $user, AiChatSession $talk, string $clientKey): SentLine
    {
        $line = $this->sent($user, $talk, $clientKey)->with('session')->firstOrFail();

        return new SentLine($line->session_id, isDanger: $line->session->highest_triage === Talks::DANGER);
    }

    private function isSentAlready(User $user, AiChatSession $talk, string $clientKey): bool
    {
        return $this->sent($user, $talk, $clientKey)->exists();
    }

    /** In any talk of the two: the first try may have gone into another one. @return Builder<AiChatMessage> */
    private function sent(User $user, AiChatSession $talk, string $clientKey): Builder
    {
        return AiChatMessage::query()->where('client_key', $clientKey)
            ->whereIn('session_id', AiChatSession::query()->where('user_id', $user->id)->where('person_id', $talk->person_id)->select('id'));
    }
}
