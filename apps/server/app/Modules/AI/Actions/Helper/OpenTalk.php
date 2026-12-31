<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Helper;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Support\Helper\Talks;
use App\Modules\AI\Support\Helper\TalkTasks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** The one open talk of this login about this person: the one that is there, or a new one (plan-WP-21 decision 24). */
final readonly class OpenTalk
{
    public function __construct(private Talks $talks, private TalkTasks $tasks, private SettingsService $settings, private Clock $clock) {}

    public function handle(User $user, string $personId): AiChatSession
    {
        $this->talks->mayUse($user, $personId);

        return DB::transaction(fn (): AiChatSession => $this->held($user, strtolower($personId)), 3);
    }

    /** The same inside a transaction of the caller, who has asked about the access. The talk is held afterwards. */
    public function held(User $user, string $personId): AiChatSession
    {
        $open = $this->open($user, $personId);
        if ($open !== null && $open->last_message_at->addHours($this->settings->int('ai.helper.quiet_hours'))->lessThan($this->clock->now())) {
            $this->tasks->stop($open);
            $open->update(['closed_at' => $this->talks->next($open)]);
            $open = null;
        }
        if ($open !== null) {
            return $open;
        }
        $now = $this->clock->now();
        // Two windows that open the first talk at once: the index ai_chat_sessions_one_open_unique lets one of them in.
        AiChatSession::query()->toBase()->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'user_id' => $user->id, 'person_id' => $personId, 'started_at' => $now, 'last_message_at' => $now, 'highest_triage' => 'normal',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return $this->open($user, $personId) ?? throw new LogicException('an open talk was there a moment ago');
    }

    private function open(User $user, string $personId): ?AiChatSession
    {
        $id = AiChatSession::query()->where('user_id', $user->id)->where('person_id', $personId)->whereNull('closed_at')->value('id');
        if ($id === null) {
            return null;
        }
        $talk = $this->talks->hold((string) $id);

        return $talk->closed_at === null ? $talk : null;
    }
}
