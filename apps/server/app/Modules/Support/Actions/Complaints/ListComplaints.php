<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Complaints;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\ComplaintReaders;
use App\Modules\Support\Support\LoginNames;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The complaints for our own people (AD-19): what is due first stands on top, danger words that nobody has looked at above all. No words and
 * no name of a person. What somebody may not open has no address (plan-WP-15 decision 30).
 */
final class ListComplaints
{
    public const array IN_WORK = ['open', 'acknowledged', 'investigating', 'escalated'];

    private const int MOST_URGENT = 50;

    public function __construct(private readonly ComplaintReaders $readers, private readonly Clock $clock) {}

    /** @return array{list: Paginated<array<string, mixed>>, urgent: list<array<string, mixed>>} */
    public function handle(User $staff, Request $request, string $base): array
    {
        $state = $request->input('filter.state', 'open');
        $cases = $this->readers->listed($staff)->whereIn('status', match ($state) {
            'open' => self::IN_WORK,
            'answered' => ['resolved'],
            'closed' => ['closed'],
            default => throw InvalidListQuery::filter('state', 'Not a state of a complaint.'),
        });
        $page = ListQuery::from($request)->filters([
            'state' => fn (Builder $query, string $state): Builder => $query,
            'mine' => fn (Builder $query, string $on): Builder => $query->where('assigned_to', $on === '1' ? $staff->id : throw InvalidListQuery::filter('mine', 'Only 1.')),
            'late' => fn (Builder $query, string $on): Builder => $query->where('due_at', '<', $on === '1' ? $this->clock->now() : throw InvalidListQuery::filter('late', 'Only 1.')),
        ])->defaultSort($state === 'open' ? 'due_at' : '-created_at')->cursor($cases);
        $urgent = array_values($this->readers->listed($staff)->whereNotNull('urgent_at')->whereNull('urgent_seen_at')->orderBy('urgent_at')->orderBy('id')->limit(self::MOST_URGENT)->get()->all());

        $all = [...$page->data, ...$urgent];
        $names = LoginNames::of(array_column($all, 'assigned_to'));
        $open = array_fill_keys($this->readers->readable($staff)->whereIn('id', array_column($all, 'id'))->pluck('id')->all(), true);
        $row = fn (Complaint $one): array => self::row($one, $names, $this->clock->now(), isset($open[$one->id]) ? "{$base}/{$one->id}" : null);

        return ['list' => $page->through($row), 'urgent' => array_map($row, $urgent)];
    }

    /**
     * What we can show the regulator (decision 31): each complaint of a year without a name, a word or a doctor, for a file.
     *
     * @return iterable<list<string|int>>
     */
    public function withoutNames(User $staff, int $year): iterable
    {
        yield ['number', 'topic', 'received', 'first_answer', 'answered', 'days', 'reopened'];
        $day = fn (?\DateTimeInterface $at): string => $at === null ? '' : DhakaTime::date(CarbonImmutable::instance($at));
        $cases = $this->readers->listed($staff)->where('created_at', '>=', DhakaTime::dayStart("{$year}-01-01"))->where('created_at', '<', DhakaTime::dayStart(($year + 1).'-01-01'));
        foreach ($cases->select(['id', 'number', 'category', 'created_at', 'first_reply_at', 'resolved_at', 'reopened_count'])->lazyById(500, 'id') as $one) {
            yield [
                $one->number, $one->category, $day($one->created_at), $day($one->first_reply_at), $day($one->resolved_at),
                $one->resolved_at === null ? '' : (int) DhakaTime::dayStart($one->created_at)->diffInDays(DhakaTime::dayStart($one->resolved_at)), $one->reopened_count,
            ];
        }
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private static function row(Complaint $one, array $names, CarbonImmutable $now, ?string $url): array
    {
        return [
            'id' => $one->id,
            'number' => $one->number,
            'topic' => $one->category,
            'state' => $one->status,
            'isClinical' => $one->clinical,
            'isUrgent' => $one->urgent_at !== null && $one->urgent_seen_at === null,
            'createdAt' => $one->created_at->toIso8601ZuluString(),
            'dueAt' => $one->due_at->toIso8601ZuluString(),
            'isLate' => in_array($one->status, self::IN_WORK, true) && $one->due_at->lt($now),
            'handledBy' => $names[$one->assigned_to] ?? null,
            'url' => $url,
        ];
    }
}
