<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Models\User;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Support\Models\Complaint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Whose complaint is it on the side of the people who write to us (plan-WP-15 decision 21)? The right on the person whom it names is
 * asked every time:
 *
 * - whoever filed it, while they may act for that person: all of it;
 * - whoever filed it and has lost that right: number, topic, state and their own words. No answer of ours, and no way to go on;
 * - the person themself, once they have a login: all but the words of the other one, and they may go on with it.
 *
 * What was made of a message of the contact page belongs to nobody here: whoever pressed the button is one of ours.
 */
final class OwnComplaint
{
    public function __construct(private readonly BookingAccess $people) {}

    /** @return Builder<Complaint> */
    public static function of(User $reader): Builder
    {
        return Complaint::query()->whereNull('contact_message_id')->where(fn (Builder $any) => $any->where('raised_by', $reader->id)
            ->orWhereIn('person_id', DB::table('persons')->select('id')->where('user_id', $reader->id)));
    }

    /** Locked when it is to be changed. */
    public function find(User $reader, string $id, bool $toChange = false): Complaint
    {
        $complaint = self::of($reader)->whereKey($id)->when($toChange, fn (Builder $row) => $row->lockForUpdate())->first();
        if ($complaint === null || ($toChange && ! $this->readsAnswers($reader, $complaint))) {
            throw new NotFoundHttpException;
        }

        return $complaint;
    }

    /** They read what we answer, and they may go on with it. */
    public function readsAnswers(User $reader, Complaint $complaint): bool
    {
        return $complaint->person_id === null || $this->people->isSide($reader, $complaint->person_id);
    }

    /**
     * Of the notices: to which of these complaints this reader may still read our answer.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function answeredTo(User $reader, array $ids): array
    {
        $complaints = $ids === [] ? [] : self::of($reader)->whereKey($ids)->get(['id', 'person_id'])->all();

        return array_values(array_map(static fn (Complaint $one): string => $one->id, array_filter($complaints, fn (Complaint $one): bool => $this->readsAnswers($reader, $one))));
    }

    /** Only whoever wrote the words reads them again. */
    public static function wrote(User $reader, Complaint $complaint): bool
    {
        return $complaint->raised_by === $reader->id;
    }
}
