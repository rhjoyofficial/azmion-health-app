<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Watching;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingAccessLog;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Models\RecordingReplayFile;
use App\Modules\Calls\Support\Viewings;
use App\Modules\Calls\Support\WatchPass;
use Illuminate\Support\Facades\DB;

/**
 * The press on "play" of a copy that is ready (plan-WP-16 decisions 34 and 35): first the line that says who watches and why, then the
 * signed addresses, one film for each person who was in the call. An older viewing of the same person ends with it.
 */
final class BeginViewing
{
    public function __construct(
        private readonly FileStore $files,
        private readonly Viewings $viewings,
        private readonly AccessLogger $access,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @return list<array{url: string, role: string, offsetMs: int, durationMs: int}> */
    public function handle(User $user, Recording $recording, RecordingReplay $copy, WatchPass $pass, string $playRoute, ?string $ip): array
    {
        $viewing = DB::transaction(function () use ($user, $recording, $copy, $pass, $ip): RecordingAccessLog {
            $old = $this->viewings->open($user, $recording->id);
            if ($old !== null) {
                $this->viewings->end($old);
            }
            // Alive for the whole time from the last press on.
            RecordingReplay::query()->whereKey($copy->id)->update(['expires_at' => $this->clock->now()->addHours($this->settings->int('recordings.copy_hours'))]);
            if ($pass->basis !== AccessBasis::Own) {
                $this->access->log(Consult::query()->findOrFail($recording->consult_id)->person_id, $recording, $pass->basis);
            }

            return RecordingAccessLog::query()->create([
                'recording_id' => $recording->id, 'user_id' => $user->id, 'role' => $pass->role, 'purpose' => $pass->purpose, 'reason' => $pass->reason,
                'basis_type' => $pass->case?->value, 'basis_id' => $pass->caseId, 'started_at' => $this->clock->now(), 'ip' => $ip,
            ]);
        }, 3);
        $this->viewings->touch($viewing);

        $films = RecordingReplayFile::query()->where('replay_id', $copy->id)->orderBy('offset_ms')->orderBy('id')->get();
        $people = CallParticipant::query()->whereIn('id', $films->pluck('call_participant_id'))->get()->keyBy('id');
        $files = StoredFile::query()->whereIn('id', $films->pluck('file_id'))->get()->keyBy('id');
        $answer = [];
        foreach ($films as $film) {
            $file = $files->get($film->file_id);
            $person = $people->get($film->call_participant_id);
            if ($file !== null && $person !== null) {
                $answer[] = ['url' => $this->files->playLink($file, $playRoute, intdiv($film->duration_ms, 1000)), 'role' => $person->role, 'offsetMs' => $film->offset_ms, 'durationMs' => $film->duration_ms];
            }
        }

        return $answer;
    }
}
