<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Whose talk is it (plan-WP-21 decision 21)? Only the login that wrote it opens it, and only while it may still act for the person: asked
 * anew each time. Not yours, not there and not allowed any more are the same 404.
 */
final readonly class Talks
{
    public const string DANGER = 'danger';

    public function __construct(private PersonGuard $people, private Clock $clock) {}

    /** The right to use the helper at all is asked by the route (HelperPermissions). */
    public function mayUse(User $user, string $personId): void
    {
        if (! Str::isUuid($personId) || $this->people->authorize($user, strtolower($personId), Scope::ActFor) === PersonBasis::Shared) {
            throw new NotFoundHttpException;
        }
    }

    public function mine(User $user, string $talkId): AiChatSession
    {
        $talk = Str::isUuid($talkId) ? AiChatSession::query()->whereKey(strtolower($talkId))->where('user_id', $user->id)->first() : null;
        if ($talk === null) {
            throw new NotFoundHttpException;
        }
        $this->mayUse($user, $talk->person_id);

        return $talk;
    }

    /** The same question as yes or no, for the live line. */
    public function isMine(User $user, string $talkId): bool
    {
        $personId = Str::isUuid($talkId) ? AiChatSession::query()->whereKey(strtolower($talkId))->where('user_id', $user->id)->value('person_id') : null;

        return $personId !== null && Gate::forUser($user)->allows(HelperPermissions::USE)
            && in_array($this->people->basisOf($user, $personId, Scope::ActFor), [PersonBasis::Own, PersonBasis::FamilyManager, PersonBasis::Caregiver], true);
    }

    /** Written, not only read: whoever comes second at one talk sees what the first one did. Inside a transaction. */
    public function hold(string $talkId): AiChatSession
    {
        AiChatSession::query()->whereKey($talkId)->toBase()->update(['updated_at' => DB::raw('updated_at')]);

        return AiChatSession::query()->whereKey($talkId)->first() ?? throw new NotFoundHttpException;
    }

    /**
     * A line into a held talk, behind every line that stands there, also when the clock has not moved.
     *
     * @param  array<string, mixed>  $values
     */
    public function write(AiChatSession $talk, array $values): AiChatMessage
    {
        $line = AiChatMessage::query()->create([...$values, 'session_id' => $talk->id, 'sent_at' => $this->next($talk), 'created_at' => $this->clock->now()]);
        $level = $values['triage_class'] ?? 'normal';
        $changes = ['last_message_at' => $line->sent_at];
        if (self::rank($level) > self::rank($talk->highest_triage)) {
            $changes['highest_triage'] = $level;
        }
        $talk->update($changes);

        return $line;
    }

    /** A moment that is later than everything in this talk. */
    public function next(AiChatSession $talk): CarbonImmutable
    {
        $now = CarbonImmutable::instance($this->clock->now());

        return $now->greaterThan($talk->last_message_at) ? $now : $talk->last_message_at->addMicrosecond();
    }

    private static function rank(string $level): int
    {
        return ['normal' => 0, 'beyond_normal' => 1, self::DANGER => 2][$level];
    }
}
