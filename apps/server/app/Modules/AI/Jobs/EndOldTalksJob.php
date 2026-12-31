<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\People\Contracts\HeldPeople;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Support\Helper\Talks;
use App\Modules\AI\Support\Helper\TalkTasks;
use App\Modules\DoctorPortal\Support\HelperChats;
use App\Modules\Support\Support\OpenComplaints;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every night: talks with the helper that went quiet are closed, and those whose time is over go (plan-WP-21 decision 24). A talk with a
 * danger sign stays longer; one stays while the person it is about, or whoever wrote it, is
 * under a legal hold or has an open complaint. What was sent to a
 * doctor was copied and stays. The database lets a line go only through the door that names this one talk.
 */
final class EndOldTalksJob implements ShouldQueue
{
    use Queueable;

    /** At once, and the most in one night: the next night goes on. */
    private const int AT_ONCE = 500;

    private const string RULE = 'retention.ai_chat.days';

    private const string RULE_DANGER = 'retention.ai_chat_danger.years';

    public int $closed = 0;

    public int $gone = 0;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(SettingsService $settings, Talks $talks, TalkTasks $tasks, HelperChats $chats, HeldPeople $held, Clock $clock): void
    {
        $now = CarbonImmutable::instance($clock->now());
        $quiet = $now->subHours($settings->int('ai.helper.quiet_hours'));
        $this->closed = $this->each(AiChatSession::query()->whereNull('closed_at')->where('last_message_at', '<', $quiet), function (string $id) use ($talks, $tasks, $quiet): bool {
            $talk = $talks->hold($id);
            if ($talk->closed_at !== null || ! $talk->last_message_at->lessThan($quiet)) {
                return false;
            }
            $tasks->stop($talk);

            return $talk->update(['closed_at' => $talks->next($talk)]);
        });

        $days = $settings->int(self::RULE);
        $years = $settings->int(self::RULE_DANGER);
        $ends = ['normal' => $now->subDays($days), Talks::DANGER => $now->subYears($years)];
        $isOver = fn (AiChatSession $talk): bool => $talk->closed_at !== null && $talk->last_message_at->lessThan($ends[$talk->highest_triage] ?? $ends['normal']);
        $runId = strtolower((string) Str::uuid7($now));
        $this->gone = $this->each($this->due($ends, $held), function (string $id) use ($talks, $chats, $held, $isOver, $ends, $runId, $now, $days, $years): bool {
            $found = AiChatSession::query()->whereKey($id)->first(['person_id', 'user_id']);
            if ($found === null) {
                return false;
            }
            // The meeting point with a legal hold on the person or on the writer (PlaceLegalHold changes the same row), always in the order of the ids.
            foreach (DB::table('persons')->where('id', $found->person_id)->orWhere('user_id', $found->user_id)->orderBy('id')->pluck('id')->all() as $personId) {
                DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]);
            }
            // The meeting point with a complaint: whoever files one changes the talk (021010).
            $talk = $talks->hold($id);
            if (! $isOver($talk) || $this->due($ends, $held)->whereKey($id)->doesntExist()) {
                return false;
            }
            DB::statement("SELECT set_config('dorodi.ai_chat_retention', ?, true)", [$id]);
            $lines = DB::table('ai_chat_messages')->where('session_id', $id)->delete();
            $chats->forgetTalk($id);
            $talk->delete();
            $isDanger = $talk->highest_triage === Talks::DANGER;
            DB::table('deletion_logs')->insert([
                'data_type' => 'ai_chat_sessions', 'record_id' => $id, 'person_id' => $talk->person_id, 'method' => 'deleted', 'trigger' => 'retention',
                'rule_key' => $isDanger ? self::RULE_DANGER : self::RULE, 'rule_value' => (string) ($isDanger ? $years : $days), 'files_deleted' => 0, 'job_run_id' => $runId,
                'deleted_at' => $now->format('Y-m-d H:i:s.uP'),
            ]);

            return $lines >= 0;
        });

        Log::info('old talks with the helper ended', ['run' => $runId, 'closed' => $this->closed, 'deleted' => $this->gone]);
    }

    /**
     * @param  array{normal: CarbonImmutable, danger: CarbonImmutable}  $ends
     * @return Builder<AiChatSession>
     */
    private function due(array $ends, HeldPeople $held): Builder
    {
        return AiChatSession::query()->whereNotNull('closed_at')
            ->where(static fn (Builder $either) => $either
                ->where(static fn (Builder $one) => $one->where('highest_triage', '<>', Talks::DANGER)->where('last_message_at', '<', $ends['normal']))
                ->orWhere(static fn (Builder $one) => $one->where('highest_triage', Talks::DANGER)->where('last_message_at', '<', $ends[Talks::DANGER])))
            ->where(static fn (Builder $free) => $free->whereNull('legal_hold_until')->orWhereRaw('legal_hold_until < now()'))
            ->whereRaw('NOT '.$held->sql('ai_chat_sessions.person_id', 'ai_chat_sessions.user_id'))
            ->whereRaw('NOT '.OpenComplaints::sql('ai_chat_sessions.person_id', 'ai_chat_sessions.user_id'));
    }

    /**
     * Each in a transaction of its own; one that fails today does not hold up the others.
     *
     * @param  Builder<AiChatSession>  $found
     * @param  callable(string): bool  $work
     */
    private function each(Builder $found, callable $work): int
    {
        $done = 0;
        foreach ($found->orderBy('last_message_at')->orderBy('id')->limit(self::AT_ONCE)->pluck('id')->all() as $id) {
            try {
                $done += (int) DB::transaction(static fn (): bool => $work((string) $id), 2);
            } catch (Throwable $failed) {
                report($failed);
            }
        }

        return $done;
    }
}
