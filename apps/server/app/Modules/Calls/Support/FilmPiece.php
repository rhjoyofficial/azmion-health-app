<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Calls\Enums\CopyKind;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Models\RecordingReplayFile;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One MB of a film (plan-WP-16 decisions 33 and 34). MayWatch is asked for each of them, whatever the address still allows: whoever loses
 * the right loses the film at the next piece. Without an open line in the log nothing plays.
 */
final class FilmPiece
{
    public function __construct(private readonly FileStore $files, private readonly MayWatch $may, private readonly Viewings $viewings) {}

    public function answer(Request $request, User $user, string $fileId): Response
    {
        return $this->files->play($request, $fileId, function (StoredFile $file) use ($user): bool {
            $copyId = RecordingReplayFile::query()->where('file_id', $file->id)->value('replay_id');
            $copy = $copyId === null ? null : RecordingReplay::query()->whereKey($copyId)->where('status', 'ready')->first();
            $recording = $copy === null ? null : Recording::query()->find($copy->recording_id);
            $viewing = $recording === null ? null : $this->viewings->open($user, $recording->id);
            if ($copy === null || $recording === null || $viewing === null) {
                return false;
            }
            $pass = $this->may->stillMay($user, $recording, $viewing);
            if ($pass === null || ($copy->kind === CopyKind::Full->value && $pass->kind !== CopyKind::Full)) {
                return false;
            }
            $this->viewings->touch($viewing);

            return true;
        });
    }
}
