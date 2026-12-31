<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions;

use App\Core\Database\Casts\Bytea;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\AI\Client\AiService;
use App\Modules\AI\Client\ServiceAnswer;
use App\Modules\AI\Client\ServiceTrouble;
use App\Modules\AI\Client\ServiceUsage;
use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Contracts\AiWork;
use App\Modules\AI\Contracts\SomebodyWaits;
use App\Modules\AI\Contracts\SoundShut;
use App\Modules\AI\Contracts\UnreadableAnswer;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Enums\Trouble;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiVendor;
use App\Modules\AI\Support\AiWorks;
use App\Modules\AI\Support\Breaker;
use App\Modules\AI\Support\Ending;
use App\Modules\AI\Support\MayAnswer;
use App\Modules\AI\Support\MayListen;
use App\Modules\AI\Support\TaskPaper;
use App\Modules\AI\Support\UsageDays;
use App\Modules\Calls\Actions\HoldConsultById;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One step of a task (plan-WP-20 decisions 3, 8, 9 and 10). The yes of everybody is asked before anything is sent and once more, with
 * the consult held, while the answer is stored. No row is held while the service is asked.
 *
 * THE ANSWER IS STORED FIRST AND THE SERVICE FORGETS IT AFTERWARDS. When that DELETE fails, the task is still done: the service has a
 * timer of its own. A signature that is not accepted (the service was started anew, a clock) is a reason to try again, never an end.
 */
final class RunTask
{
    /** A service that is started again and again gets the same task no more often than this. */
    private const int MOST_SENDS = 3;

    /** Not the end for whoever asked: the same is asked once more. */
    private const string INPUT_CHANGED = 'input_changed';

    private const array OVER = ['succeeded', 'failed', 'unavailable', 'switched_off'];

    public function __construct(
        private readonly AiService $service,
        private readonly AiWorks $works,
        private readonly MayListen $listen,
        private readonly MayAnswer $answer,
        private readonly Breaker $breaker,
        private readonly UsageDays $days,
        private readonly HoldConsultById $hold,
        private readonly AskAi $ask,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @return bool true: it is still under way, come back later */
    public function step(string $jobId): bool
    {
        $job = AiJob::query()->find($jobId);
        if ($job === null || in_array($job->status, self::OVER, true)) {
            return false;
        }
        $kind = AiKind::from($job->kind);
        $work = $this->works->of($kind);
        $vendor = AiVendor::query()->findOrFail($job->vendor_id);
        $about = $work->about((string) $job->subject_id);
        if ($about === null) {
            return $this->end($job, Ending::failed('subject_gone'));
        }
        $no = $this->listen->no($job->capability, $about) ?? $this->answer->no($kind, $vendor);
        if ($no !== null) {
            return $this->end($job, $no);
        }
        $limit = TaskPaper::limit($this->settings, $work);
        if ($job->started_at !== null && $job->started_at->addSeconds($limit)->lessThan($this->clock->now())) {
            return $this->end($job, Ending::unavailable('no_answer', isFault: true));
        }
        $paper = $this->paper($job, $vendor, $work, $about, $limit);
        if ($paper === null) {
            return $this->end($job, Ending::failed('nothing_to_read'));
        }
        if ($job->input_hash !== null && $job->input_hash !== $paper->hash) {
            return $this->askAnew($job, $kind);
        }

        $isBegunNow = $this->isBegunNow($job, $paper);
        if (in_array($job->status, self::OVER, true)) {
            // Somebody ended it a moment ago.
            return false;
        }

        try {
            $said = $this->hearFrom($job, $kind, $paper, $isBegunNow);
        } catch (SoundShut $shut) {
            return $this->end($job, $shut->ending);
        }

        return is_bool($said) ? $said : $this->take($job, $kind, $work, $about, $limit, $said);
    }

    /**
     * What the service says to it. A bool: nothing yet, and what step() answers then.
     *
     * @throws SoundShut
     */
    private function hearFrom(AiJob $job, AiKind $kind, TaskPaper $paper, bool $isBegunNow): ServiceAnswer|bool
    {
        try {
            return $isBegunNow ? $this->send($job, $paper) : $this->service->ask($job->id);
        } catch (ServiceTrouble $e) {
            if ($e->trouble !== Trouble::Unknown) {
                return $this->after($e->trouble, $job, $kind);
            }
            try {
                $said = $this->sendAgain($job, $paper);
            } catch (ServiceTrouble $again) {
                // Still unknown after it was sent: next time.
                return $this->after($again->trouble === Trouble::Unknown ? Trouble::Busy : $again->trouble, $job, $kind);
            }
            if ($said === null) {
                return $this->end($job, Ending::failed('sent_too_often', isFault: true));
            }

            return $said;
        }
    }

    /** The job broke by itself, three times. Its row must not stay open, or nothing new could be asked about the same thing. */
    public function giveUp(string $jobId): void
    {
        $job = AiJob::query()->find($jobId);
        if ($job !== null) {
            $this->end($job, Ending::failed('broken'));
        }
    }

    private function paper(AiJob $job, AiVendor $vendor, AiWork $work, AiAbout $about, int $limit): ?TaskPaper
    {
        $inputs = $work->inputs((string) $job->subject_id, $about);

        return $inputs === null ? null : TaskPaper::write($job, $vendor, $work, $about, $inputs, $limit);
    }

    /** Of two workers with the same task one begins it. The other goes on and asks. */
    private function isBegunNow(AiJob $job, TaskPaper $paper): bool
    {
        $now = $this->clock->now();
        $isBegun = AiJob::query()->whereKey($job->id)->where('status', 'queued')
            ->update(['status' => 'running', 'started_at' => $now, 'runs' => 1, 'input_hash' => Bytea::literal($paper->hash), 'updated_at' => $now]) === 1;
        $job->refresh();

        return $isBegun;
    }

    /** Null: it was sent often enough. @throws ServiceTrouble|SoundShut */
    private function sendAgain(AiJob $job, TaskPaper $paper): ?ServiceAnswer
    {
        $isAllowed = AiJob::query()->whereKey($job->id)->where('status', 'running')->where('runs', '<', self::MOST_SENDS)
            ->update(['runs' => DB::raw('runs + 1'), 'updated_at' => $this->clock->now()]) === 1;

        return $isAllowed ? $this->send($job, $paper) : null;
    }

    /** @throws ServiceTrouble|SoundShut */
    private function send(AiJob $job, TaskPaper $paper): ServiceAnswer
    {
        if ($paper->inputs->sound !== null) {
            $this->service->bringSound($job->id, ($paper->inputs->sound)());
        }

        return $this->service->give($job->id, $paper->body);
    }

    private function after(Trouble $trouble, AiJob $job, AiKind $kind): bool
    {
        Log::warning('ai.no_answer', ['ai_job_id' => $job->id, 'why' => $trouble->value]);

        return match ($trouble) {
            Trouble::SignAgain, Trouble::Busy, Trouble::Unknown => $this->later($job),
            Trouble::Away, Trouble::NotBelieved => $this->later($job, isFault: true),
            Trouble::OtherContent => $this->askAnew($job, $kind),
            Trouble::Forgotten => $this->end($job, Ending::failed('forgotten')),
            Trouble::Refused => $this->end($job, Ending::failed('refused', isFault: true)),
        };
    }

    private function later(AiJob $job, bool $isFault = false): bool
    {
        if ($isFault) {
            $this->breaker->fault($job->capability);
        }
        // The watchman looks for tasks nobody touched.
        AiJob::query()->whereKey($job->id)->whereNotIn('status', self::OVER)->update(['updated_at' => $this->clock->now()]);

        return true;
    }

    /** What it was made from has changed since: an answer would be about yesterday's words. A new task takes the new ones. */
    private function askAnew(AiJob $job, AiKind $kind): bool
    {
        return $this->again($job, $kind, Ending::failed(self::INPUT_CHANGED));
    }

    private function again(AiJob $job, AiKind $kind, Ending $why, ?ServiceUsage $usage = null): bool
    {
        $this->end($job, $why, $usage);
        $new = $this->ask->handle($kind, $job->capability, (string) $job->subject_id);
        $work = $this->works->of($kind);
        if ($work instanceof SomebodyWaits && ($new === null || in_array($new->status, self::OVER, true))) {
            // The new one got a no at once, so nobody works on it who could tell the person.
            DB::transaction(function () use ($work, $job, $new): void {
                $work->hold((string) $job->subject_id);
                $work->unanswered((string) $job->subject_id, $new->id ?? $job->id);
            }, 3);
        }

        return false;
    }

    private function take(AiJob $job, AiKind $kind, AiWork $work, AiAbout $about, int $limit, ServiceAnswer $said): bool
    {
        if ($said->isRunning) {
            return $this->later($job);
        }
        if ($said->error !== null) {
            // A sound that cannot be heard is no fault of the AI.
            return $this->end($job, Ending::failed($said->error, isFault: $said->error !== 'bad_sound'), $said->usage);
        }
        try {
            $no = DB::transaction(fn (): ?Ending => $this->store($job, $kind, $work, $about, $limit, $said), 3);
        } catch (UnreadableAnswer $e) {
            Log::warning('ai.unreadable', ['ai_job_id' => $job->id, 'what' => $e->what]);

            return $this->end($job, Ending::failed('bad_answer', isFault: true), $said->usage);
        }
        if ($no?->code === self::INPUT_CHANGED) {
            return $this->again($job, $kind, $no, $said->usage);
        }
        if ($no !== null) {
            return $this->end($job, $no, $said->usage);
        }
        $this->breaker->answered($job->capability);
        $this->letGo($job->id);

        return false;
    }

    /** Everything is asked once more with the consult held: a no that came meanwhile, another doctor, other words (R1, R2, R7, R9). */
    private function store(AiJob $job, AiKind $kind, AiWork $work, AiAbout $about, int $limit, ServiceAnswer $said): ?Ending
    {
        if ($about->consultId !== null) {
            $this->hold->handle($about->consultId);
        }
        if ($work instanceof SomebodyWaits) {
            $work->hold((string) $job->subject_id);
        }
        $row = AiJob::query()->lockForUpdate()->findOrFail($job->id);
        if (in_array($row->status, self::OVER, true)) {
            return null;
        }
        $now = $work->about((string) $row->subject_id);
        $vendor = AiVendor::query()->findOrFail($row->vendor_id);
        if ($now === null) {
            return Ending::failed('subject_gone');
        }
        $no = $this->listen->no($row->capability, $now) ?? $this->answer->no($kind, $vendor);
        if ($no !== null) {
            return $no;
        }
        // Loose on purpose: two of these are equal when all their values are. Another doctor makes another picture.
        if ($now != $about || $this->paper($row, $vendor, $work, $now, $limit)?->hash !== $row->input_hash) {
            return Ending::failed(self::INPUT_CHANGED);
        }
        $work->store($row, $now, $said->result ?? []);
        $this->close($row, 'succeeded', null, $said->usage);

        return null;
    }

    /** Ends the task, whoever comes second finds it ended. */
    private function end(AiJob $job, Ending $how, ?ServiceUsage $usage = null): bool
    {
        $work = $this->works->of(AiKind::from($job->kind));
        $runs = DB::transaction(function () use ($job, $work, $how, $usage): ?int {
            if ($work instanceof SomebodyWaits) {
                $work->hold((string) $job->subject_id);
            }
            $row = AiJob::query()->lockForUpdate()->find($job->id);
            if ($row === null || in_array($row->status, self::OVER, true)) {
                return null;
            }
            $this->close($row, $how->status, $how->code, $usage);
            if ($work instanceof SomebodyWaits && $how->code !== self::INPUT_CHANGED) {
                $work->unanswered((string) $row->subject_id, $row->id);
            }

            return $row->runs;
        }, 3);
        if ($runs !== null && $how->isFault) {
            $this->breaker->fault($job->capability);
        }
        if ($runs > 0) {
            $this->letGo($job->id);
        }

        return false;
    }

    private function close(AiJob $row, string $status, ?string $code, ?ServiceUsage $usage): void
    {
        $row->update([
            'status' => $status, 'error' => $code, 'finished_at' => $this->clock->now(), 'model' => $usage?->model,
            'input_tokens' => $usage?->inputTokens, 'output_tokens' => $usage?->outputTokens, 'audio_seconds' => $usage?->audioSeconds,
            'cost_usd_micros' => $usage->costUsdMicros ?? 0, 'latency_ms' => $usage?->latencyMs,
        ]);
        if ($row->runs > 0) {
            $this->days->count($row, $usage, $status !== 'succeeded');
        }
    }

    /** After the commit. It may fail: the service forgets by itself in ten minutes. */
    private function letGo(string $jobId): void
    {
        try {
            $this->service->drop($jobId);
        } catch (ServiceTrouble $e) {
            Log::warning('ai.not_dropped', ['ai_job_id' => $jobId, 'why' => $e->trouble->value]);
        }
    }
}
