<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Models\User;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\Booking\Actions\Danger\KeepChatDanger;
use App\Modules\Support\Support\DangerWords;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The words of a danger (plan-WP-21 decisions 2 and 3): asked before everything else, and without any AI. */
final readonly class DangerInTalk
{
    /** "My chest" ... "hurts a lot": so many lines before are read together with the new one. */
    private const int LINES_BEFORE = 2;

    public function __construct(private DangerWords $words, private KeepChatDanger $keep) {}

    /** False: nobody could be warned. */
    public function isReady(): bool
    {
        return $this->words->isListed();
    }

    public function in(AiChatSession $talk, string $text): bool
    {
        // A talk that knows a danger has it in the lines before; only a new one is written down again.
        return $this->words->in($text) || ($talk->highest_triage !== Talks::DANGER && $this->words->in(implode(' ', [...$this->before($talk), $text])));
    }

    /**
     * Kept with the other danger checks of the person, so that a booking asks again. When it cannot be kept, the answer goes out all the
     * same: null. Inside the transaction of the caller, who holds the talk.
     */
    public function keep(User $user, AiChatSession $talk, ?string $text): ?string
    {
        try {
            return DB::transaction(fn (): string => $this->keep->handle($user, $talk->person_id, $text === null ? [] : $this->words->signsIn(implode(' ', [...$this->before($talk), $text]))));
        } catch (DeadlockException $again) {
            // The whole transaction begins once more.
            throw $again;
        } catch (Throwable $failure) {
            report($failure);

            return null;
        }
    }

    /** @return list<string> */
    private function before(AiChatSession $talk): array
    {
        return array_values(AiChatMessage::query()->where('session_id', $talk->id)->where('role', 'user')->orderByDesc('sent_at')->orderByDesc('id')->limit(self::LINES_BEFORE)
            ->get(['id', 'session_id', 'body_enc'])->reverse()->map(static fn (AiChatMessage $line): string => $line->body_enc)->all());
    }
}
