<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Log;

use App\Core\Database\Casts\Bytea;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Notify\MessageState;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NoticeRules;
use App\Core\Notify\NotifyChannel;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Support\Support\TextNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The message log (AD-61 for the office, plan-WP-15 decision 18): which message went when, to which masked number, and what became of
 * it. **Never its words:** the column is not read at all, also not in sample mode (the test page of the codes is another one).
 */
final class ListMessages
{
    /** What we write ourselves; a service adds words of its own after a clear "no", those can be read but not filtered. */
    public const array REASONS = [
        'too_late', 'no_text', 'no_number', 'no_address', 'number_changed', 'address_changed', 'switched_off', 'not_in_circle', 'not_true_any_more',
        'nobody_to_ask', 'person_limit', 'day_limit', 'number_limit', 'no_service', 'sample', 'erased', 'too_fast', 'finished', 'not_recorded', 'sms_off',
    ];

    /** A number that asked for more codes than a day allows (reason `number_limit`). */
    private const string ASKED_TOO_OFTEN = 'otp.number_limit';

    public function __construct(private readonly TextNames $names) {}

    /** @return Paginated<array<string, mixed>> MessageLogRow */
    public function handle(Request $request, ?string $numberHash): Paginated
    {
        // The id begins with the time it was made, so the primary key gives the newest first in every month.
        $page = ListQuery::from($request)->defaultSort('-id')->filters([
            'status' => fn (Builder $query, string $state): Builder => $query->where('status', MessageState::tryFrom($state)->value ?? throw self::unknown('status')),
            'channel' => fn (Builder $query, string $channel): Builder => $query->where('channel', in_array($channel, ['sms', 'email'], true) ? $channel : throw self::unknown('channel')),
            'template' => fn (Builder $query, string $key): Builder => $query->whereIn('template_key', NoticeRules::keysShownAs($key)),
            'reason' => fn (Builder $query, string $reason): Builder => $query->whereIn('reason', in_array($reason, self::REASONS, true) ? [$reason, "after_unknown_{$reason}"] : throw self::unknown('reason')),
        ])->cursor(self::rows($numberHash));

        $names = $this->names->of(array_values(array_unique(array_map(static fn (MessageLog $row): string => NoticeRules::shownAs($row->template_key), $page->data))));

        /** @var Paginated<array<string, mixed>> $rows */
        $rows = new Paginated(array_map(static fn (MessageLog $row): array => [
            'id' => $row->id,
            'at' => DhakaTime::toDhaka($row->created_at)->toIso8601String(),
            'channel' => $row->channel,
            'template' => NoticeRules::shownAs($row->template_key),
            'name' => $names[NoticeRules::shownAs($row->template_key)],
            'to' => $row->to_masked,
            // Kept for a patient under a legal hold, whose reader was erased (EndMessagesOf): nobody is named in it any more.
            'is_receiver_erased' => $row->to_masked === null && $row->user_id === null,
            'status' => $row->status,
            'reason' => $row->reason,
            'parts' => $row->parts,
        ], $page->data), $page->meta, $page->links);

        return $rows;
    }

    /** @return list<array{key: string, name: string}> the messages that go by SMS or mail, for the filter, by name */
    public function templates(): array
    {
        /** @var list<string> $keys */
        $keys = NotificationTemplate::query()->whereIn('channel', [NotifyChannel::Sms->value, NotifyChannel::Email->value])->distinct()->pluck('key')->all();
        $codes = array_map(static fn (CodePurpose $purpose): string => 'otp.'.$purpose->value, CodePurpose::cases());
        $all = array_values(array_unique([...$keys, ...$codes, self::ASKED_TOO_OFTEN]));
        $names = $this->names->of($all);
        asort($names);

        return array_map(static fn (string $key, string $name): array => ['key' => $key, 'name' => $name], array_keys($names), array_values($names));
    }

    /**
     * Without a number: all. With one: what went to it, and what was written for a login that has it but has not left or was not sent:
     * such a row has no number yet, because it is read only when the message leaves.
     *
     * @return Builder<MessageLog>
     */
    private static function rows(?string $numberHash): Builder
    {
        $query = MessageLog::query()->select(['id', 'created_at', 'channel', 'template_key', 'user_id', 'to_masked', 'status', 'reason', 'parts']);
        if ($numberHash === null) {
            return $query;
        }
        $literal = Bytea::literal($numberHash);
        $logins = User::query()->where('phone_hash', $literal)->pluck('id')->all();

        return $query->where(fn (Builder $either) => $either->where('to_hash', $literal)
            ->when($logins !== [], fn (Builder $or) => $or->orWhere(fn (Builder $own) => $own->whereNull('to_hash')->whereIn('user_id', $logins))));
    }

    private static function unknown(string $filter): InvalidListQuery
    {
        return InvalidListQuery::field("filter.{$filter}", "This list has no such {$filter}.");
    }
}
