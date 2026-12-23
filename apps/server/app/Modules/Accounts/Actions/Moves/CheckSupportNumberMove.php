<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\MoveDecision;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The first of the two people (plan-WP-08 decision 37): an OPS or ADM user calls BOTH numbers (review RW8D2, H-3; the calls
 * happen outside this system, ShowMoveNumbers gives the numbers) and marks the request `verified`, with a note of the video
 * call (`check_note`), what the two calls gave and a written reason (the audit row). Nothing moves yet: a second person
 * approves.
 *
 * Whoever answers the old number and does not know of the move is the strongest sign of a theft: that answer is kept for
 * the next one who opens the request, and the check is refused. It can come before anybody was seen on video, so it is the
 * one answer taken without a face or a note: the reason says it. On a way back it stops nothing, so there both are needed as
 * with every answer, and the second person reads the note (lead decisions, 23 Dec 2026).
 */
final class CheckSupportNumberMove
{
    public const string DOES_NOT_KNOW = 'does_not_know';

    /** What the person on the old number said: phone_change_requests.old_number_answer. */
    public const array ANSWERS = ['knows', self::DOES_NOT_KNOW, 'no_answer'];

    /** The shortest note of a video call. */
    public const int NOTE_MIN = 10;

    public function __construct(
        private readonly MoveDecision $decision,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $note  the note of the video call; not needed, and not kept, when does_not_know stops the check
     * @param  string  $oldNumberAnswer  what the old number said: knows, does_not_know or no_answer
     * @param  bool  $faceMatched  the face matched on the video call to the new number; no request is checked without it
     *
     * @throws AccountsProblem|AuthorizationException|ValidationException
     */
    public function handle(User $checker, string $requestId, ?string $note, string $reason, string $oldNumberAnswer, bool $faceMatched): void
    {
        $checked = DB::transaction(function () use ($checker, $requestId, $note, $reason, $oldNumberAnswer, $faceMatched): bool {
            $request = $this->decision->take($checker, $requestId, ['pending']);
            $this->decision->refuseOwnNumber($checker, $request);
            $this->decision->refuseFirstChecker($checker, $request);
            // On a way back the number called is the one the wrong move gave: its answer is written, and stops nothing.
            if ($oldNumberAnswer === self::DOES_NOT_KNOW && ! $request->returns) {
                $request->forceFill(['old_number_answer' => $oldNumberAnswer])->save();
                $this->audit->audit('phone_move.owner_does_not_know', $request, [], ['old_number_answer' => $oldNumberAnswer], $reason);

                return false;
            }
            $missing = $this->missing($note, $faceMatched);
            if ($missing !== []) {
                throw ValidationException::withMessages($missing);
            }
            $request->forceFill(['status' => 'verified', 'checked_by' => $checker->id, 'checked_at' => $this->clock->now(), 'check_note' => $note,
                'face_matched' => true, 'old_number_answer' => $oldNumberAnswer])->save();
            $this->audit->audit('phone_move.checked', $request, ['status' => 'pending'],
                ['status' => 'verified', 'checked_by' => $checker->id, 'old_number_answer' => $oldNumberAnswer], $reason);

            return true;
        }, 2);
        if (! $checked) {
            throw new AccountsProblem('phone_move_owner_does_not_know', 409);
        }
    }

    /**
     * What a check still needs, whatever the form let through.
     *
     * @return array<string, string> a sentence per field
     */
    private function missing(?string $note, bool $faceMatched): array
    {
        $missing = [];
        if (! $faceMatched) {
            $missing['face_matched'] = Words::get('accounts.admin.move.error.face');
        }
        if (mb_strlen(trim((string) $note)) < self::NOTE_MIN) {
            $missing['note'] = Words::get('accounts.admin.move.error.note_short', ['min' => self::NOTE_MIN]);
        }

        return $missing;
    }
}
