<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\LoginNames;
use App\Modules\Support\Support\OwnSide;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The conversations for the office (AD-17): who waits longest comes first. The words stand only on the page of one conversation, where
 * each opening is written down. Danger words that nobody has looked at stand above the list, whatever page or filter is open.
 */
final class ListThreads
{
    private const int MOST_URGENT = 50;

    public function __construct(private readonly OwnSide $sides) {}

    /** @return array{list: Paginated<array<string, mixed>>, urgent: list<array<string, mixed>>} */
    public function handle(User $staff, Request $request): array
    {
        $state = $request->input('filter.state', 'waiting');
        $threads = SupportThread::query()->whereNotNull('last_message_at');
        match ($state) {
            'waiting' => $threads->where('status', 'open'),
            'answered' => $threads->where('status', 'waiting_user'),
            'closed' => $threads->where('status', 'closed'),
            default => throw InvalidListQuery::filter('state', 'Not a state of a conversation.'),
        };
        $page = ListQuery::from($request)->filters([
            'state' => fn (Builder $query, string $state): Builder => $query,
            'kind' => fn (Builder $query, string $kind): Builder => $query->where('kind', in_array($kind, ['chat', 'call_back'], true) ? $kind : throw InvalidListQuery::filter('kind', 'Not a kind of conversation.')),
            'mine' => fn (Builder $query, string $on): Builder => $query->where('assigned_to', $on === '1' ? $staff->id : throw InvalidListQuery::filter('mine', 'Only 1.')),
        ])->defaultSort($state === 'closed' ? '-created_at' : 'last_message_at')->cursor($threads);
        $urgent = array_values(SupportThread::query()->whereNotNull('urgent_at')->whereNull('urgent_seen_at')->orderBy('urgent_at')->orderBy('id')->limit(self::MOST_URGENT)->get()->all());

        $names = LoginNames::of(array_merge(...array_map(fn (SupportThread $one): array => [$one->user_id, $one->assigned_to], [...$page->data, ...$urgent])));
        $own = $this->sides->among($staff, array_map(fn (SupportThread $one): string => $one->user_id, [...$page->data, ...$urgent]));
        $row = fn (SupportThread $one): array => self::row($one, $names, isset($own[$one->user_id]));

        return ['list' => $page->through($row), 'urgent' => array_map($row, $urgent)];
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private static function row(SupportThread $one, array $names, bool $isOwnSide): array
    {
        $isUrgent = $one->urgent_at !== null && $one->urgent_seen_at === null;

        return [
            'id' => $one->id,
            'kind' => $one->kind,
            'name' => $names[$one->user_id] ?? null,
            'state' => match ($one->status) {
                'open' => 'waiting', 'waiting_user' => 'answered', default => 'closed'
            },
            'lastAt' => ($one->last_message_at ?? $one->created_at)->toIso8601ZuluString(),
            'callAt' => $one->preferred_call_at?->toIso8601ZuluString(),
            'isUrgent' => $isUrgent,
            'handledBy' => $names[$one->assigned_to] ?? null,
            // Their own side: a colleague does it, but a danger word nobody has seen is for anybody (OwnSide).
            'url' => $isOwnSide && ! $isUrgent ? null : "/admin/support/threads/{$one->id}",
        ];
    }
}
