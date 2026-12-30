<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Reviews;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Support\ReviewSide;
use App\Modules\Support\Support\SupportProblem;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The doctor's own words about a consult they gave (DA-50, plan-WP-15 decision 37): a note for operations and the medical lead, once and
 * without stars. The patient never reads it, and the public never does.
 */
final class GiveFeedback
{
    public function __construct(private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /** @throws SupportProblem */
    public function handle(User $doctor, string $consultId, string $words): void
    {
        $consult = self::consult($doctor, $consultId);
        if ($this->state($consult) !== 'open') {
            throw new SupportProblem(self::isGiven($consult->id) ? 'review_there' : 'review_not_now');
        }
        try {
            DB::transaction(function () use ($doctor, $consult, $words): void {
                $now = $this->clock->now();
                $review = Review::query()->create([
                    'consult_id' => $consult->id, 'author_user_id' => $doctor->id, 'author_side' => 'doctor', 'comment_enc' => $words, 'status' => 'pending',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->audit->audit('support.doctor_note_given', $review, [], ['status' => 'pending']);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new SupportProblem('review_there');
        }
    }

    /** What the page of the consult shows: a field, "sent", or nothing, also for a doctor who did not give it. @return 'open'|'sent'|null */
    public function stateOf(User $doctor, string $consultId): ?string
    {
        $consult = self::find($doctor, $consultId);

        return $consult === null ? null : $this->state($consult);
    }

    /** @return 'open'|'sent'|null */
    private function state(stdClass $consult): ?string
    {
        if (self::isGiven($consult->id)) {
            return 'sent';
        }
        $isHeld = $consult->status === 'closed' && $consult->started_at !== null && $consult->ended_at !== null && $consult->close_kind !== 'unable_to_complete';

        return $isHeld && $this->clock->now()->lt(CarbonImmutable::parse($consult->closed_at)->addDays(ReviewSide::DAYS)) ? 'open' : null;
    }

    private static function isGiven(string $consultId): bool
    {
        return Review::query()->where('consult_id', $consultId)->where('author_side', 'doctor')->exists();
    }

    private static function consult(User $doctor, string $consultId): stdClass
    {
        return self::find($doctor, $consultId) ?? throw new NotFoundHttpException;
    }

    private static function find(User $doctor, string $consultId): ?stdClass
    {
        return DB::table('consults')->where('id', $consultId)->whereIn('doctor_id', DB::table('doctors')->select('id')->where('user_id', $doctor->id)->whereNull('erased_at'))
            ->first(['id', 'status', 'close_kind', 'started_at', 'ended_at', 'closed_at']);
    }
}
