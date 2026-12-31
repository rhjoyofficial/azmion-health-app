<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Support;

use App\Models\User;
use App\Modules\Accounts\Support\SensitiveAction;
use App\Modules\Calls\Actions\Watching\AskForCopy;
use App\Modules\Calls\Actions\Watching\BeginViewing;
use App\Modules\Calls\Enums\CopyKind;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Support\WatchPass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What all three doors do at the press on "play" (plan-WP-16 decisions 31 to 35): PIN again and the pause after a PIN reset, the copy, and
 * when it is ready the line in the log and the addresses. The caller has asked MayWatch.
 */
final class PressPlay
{
    public function __construct(
        private readonly SensitiveAction $sensitive,
        private readonly AskForCopy $ask,
        private readonly BeginViewing $begin,
    ) {}

    public function answer(Request $request, User $user, Recording $recording, WatchPass $pass, string $playRoute): JsonResponse
    {
        $this->sensitive->check($user);
        $copy = $this->ask->handle($recording->id, $pass->kind);
        $films = $copy->status === 'ready' ? $this->begin->handle($user, $recording, $copy, $pass, $playRoute, $request->ip()) : [];

        return new JsonResponse(['copy' => self::word($copy), 'films' => $films], headers: ['Cache-Control' => 'private, no-store']);
    }

    /** @return 'none'|'making'|'ready'|'failed' what the page says before the press */
    public static function stateOf(Recording $recording, CopyKind $kind): string
    {
        $copy = RecordingReplay::query()->where('recording_id', $recording->id)->where('kind', $kind->value)->where('status', '<>', 'expired')->latest('id')->first();

        return $copy === null ? 'none' : self::word($copy);
    }

    /** @return 'making'|'ready'|'failed' */
    private static function word(RecordingReplay $copy): string
    {
        return match ($copy->status) {
            'ready' => 'ready',
            'failed' => 'failed',
            default => 'making',
        };
    }
}
