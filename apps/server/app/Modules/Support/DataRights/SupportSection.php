<?php

declare(strict_types=1);

namespace App\Modules\Support\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Core\Time\Clock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * `support.cases` (plan-WP-15 decision 43): the conversations and complaints of a person in the copy of their data (SupportCopy) and at a
 * deletion.
 *
 * A deletion keeps them for their years, with a login and a person who have no name any more: a complaint must be provable. What still
 * waits for the person ends: nobody can be called or answered any more, and the years begin with the end. Only a danger word that nobody
 * of ours has looked at keeps its conversation open.
 *
 * Of a review the words go, everywhere and for good; its stars stay as a number that leads to nobody (decision 39).
 *
 * What came through the contact page is not here: anybody could type any name and number there, so no row of it is known to be of this
 * person. It ends by itself after `retention.contact_messages.days`.
 */
final class SupportSection implements PersonDataSection
{
    public const string KEY = 'support.cases';

    private const string RECORD = 'kept for the years of %s, plan-WP-15 decisions 40 and 43';

    public function __construct(private readonly SupportCopy $copy, private readonly Clock $clock) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['complaints', 'support_threads', 'support_messages', 'support_tasks', 'contact_messages', 'reviews'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $this->copy->write(self::KEY, $personId, $bundle);
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $login = $ctx->userId;
        $ofThem = static fn (string $table, string $account): Builder => DB::table($table)
            ->where(static fn (Builder $either) => $either->where('person_id', $personId)->when($login !== null, static fn (Builder $also) => $also->orWhere($account, $login)));
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        // A conversation about a child that a living parent wrote goes on.
        $ofThem('support_threads', 'user_id')->where('status', '<>', 'closed')
            ->where(static fn (Builder $whose) => $whose->where('user_id', $login)->orWhereIn('user_id', DB::table('users')->select('id')->where('status', 'erased')))
            ->where(static fn (Builder $seen) => $seen->whereNull('urgent_at')->orWhereNotNull('urgent_seen_at'))
            ->update(['status' => 'closed', 'closed_at' => $now, 'updated_at' => $now]);
        $ofThem('support_tasks', 'user_id')->whereIn('status', ['open', 'in_progress'])->where('kind', '<>', 'danger_message')
            ->when($login === null, static fn (Builder $tasks) => $tasks->whereNull('user_id'))
            ->update(['status' => 'cancelled', 'updated_at' => $now]);
        // Also what a parent wrote about the consult of a child who is deleted: it is about the child.
        $reviews = static fn (): Builder => DB::table('reviews')->where('author_side', 'patient')
            ->where(static fn (Builder $either) => $either->whereIn('consult_id', DB::table('consults')->select('id')->where('person_id', $personId))
                ->when($login !== null, static fn (Builder $also) => $also->orWhere('author_user_id', $login)));
        $reviews()->whereNotNull('comment_enc')->update(['comment' => null, 'comment_enc' => null, 'updated_at' => $now]);

        $complaints = sprintf(self::RECORD, 'retention.complaints.years');
        $support = sprintf(self::RECORD, 'retention.support.years');

        return (new ErasureReport)
            ->kept('complaints', $ofThem('complaints', 'raised_by')->count(), $complaints)
            ->kept('support_threads', $ofThem('support_threads', 'user_id')->count(), $support)
            ->kept('support_messages', $login === null ? 0 : DB::table('support_messages')->where('sender_user_id', $login)->count(), $support)
            ->kept('support_tasks', $ofThem('support_tasks', 'user_id')->count(), $support)
            ->kept('reviews', $reviews()->count(), 'only the stars, '.sprintf(self::RECORD, 'retention.reviews.years'));
    }
}
