<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Contact;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Support\ContactReaders;
use App\Modules\Support\Support\LoginNames;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The messages of the contact page (plan-WP-15 decision 32), what is due first on top; above them who is shown in a video and does not want
 * it, and danger words that nobody has looked at above all. No words and no name. A complaint is for operations a number, a topic and a date, without an address.
 */
final class ListContactMessages
{
    private const int MOST_ON_TOP = 50;

    public function __construct(private readonly ContactReaders $readers, private readonly Clock $clock) {}

    /** @return array{list: Paginated<array<string, mixed>>, urgent: list<array<string, mixed>>, videos: list<array<string, mixed>>} */
    public function handle(User $staff, Request $request): array
    {
        $state = $request->input('filter.state', 'open');
        $messages = $this->readers->listed($staff)->whereIn('status', match ($state) {
            'open' => ContactDesk::IN_WORK,
            'done' => ['done'],
            'spam' => ['spam'],
            default => throw InvalidListQuery::filter('state', 'Not a state of a message.'),
        });
        $page = ListQuery::from($request)->filters([
            'state' => fn (Builder $query, string $state): Builder => $query,
            'topic' => fn (Builder $query, string $topic): Builder => in_array($topic, WriteContactMessage::TOPICS, true) ? $query->where('topic', $topic) : throw InvalidListQuery::filter('topic', 'Not a topic.'),
            'mine' => fn (Builder $query, string $on): Builder => $query->where('assigned_to', $on === '1' ? $staff->id : throw InvalidListQuery::filter('mine', 'Only 1.')),
        ])->defaultSort($state === 'open' ? 'due_at' : '-created_at')->cursor($messages);
        $urgent = array_values($this->readers->listed($staff)->whereNotNull('urgent_at')->whereNull('urgent_seen_at')->orderBy('urgent_at')->orderBy('id')->limit(self::MOST_ON_TOP)->get()->all());
        // Somebody is shown against their will: they stand in the list too, and once more on top of it.
        $videos = array_values($this->readers->listed($staff)->whereIn('status', ContactDesk::IN_WORK)->where('place', 0)->orderBy('due_at')->orderBy('id')->limit(self::MOST_ON_TOP)->get()->all());

        $all = [...$page->data, ...$urgent, ...$videos];
        $names = LoginNames::of(array_column($all, 'assigned_to'));
        $open = array_fill_keys($this->readers->readable($staff)->whereIn('id', array_column($all, 'id'))->pluck('id')->all(), true);
        $row = fn (ContactMessage $one): array => self::row($one, $names, $this->clock->now(), isset($open[$one->id]));

        return ['list' => $page->through($row), 'urgent' => array_map($row, $urgent), 'videos' => array_map($row, $videos)];
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private static function row(ContactMessage $one, array $names, CarbonImmutable $now, bool $isOpen): array
    {
        return [
            'id' => $one->id,
            'number' => $one->number,
            'topic' => $one->topic,
            'state' => $one->status,
            'isUrgent' => $one->urgent_at !== null && $one->urgent_seen_at === null,
            'createdAt' => $one->created_at->toIso8601ZuluString(),
            'dueAt' => $one->due_at->toIso8601ZuluString(),
            'isLate' => in_array($one->status, ContactDesk::IN_WORK, true) && $one->due_at->lt($now),
            'handledBy' => $isOpen ? $names[$one->assigned_to] ?? null : null,
            'url' => $isOpen ? "/admin/support/contact/{$one->id}" : null,
        ];
    }
}
