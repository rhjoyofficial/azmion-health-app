<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Modules\Support\Models\SupportMessage;
use App\Modules\Support\Models\SupportThread;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** The lines of a conversation, the newest page first, oldest line on top. */
final class ThreadLines
{
    private const int AT_ONCE = 50;

    /**
     * @param  string|null  $before  the oldest line that is on the page already
     * @param  array<string, string>|null  $names  by login, for our own people; a person outside reads only "we"
     * @return array{lines: list<array{id: string, isOurs: bool, body: string, at: string, by: string|null}>, before: string|null}
     */
    public function of(SupportThread $thread, ?string $before, ?array $names = null): array
    {
        $rows = $thread->messages()->when($before !== null && Str::isUuid($before), function (Builder $older) use ($before, $thread): void {
            $line = SupportMessage::query()->whereKey($before)->where('thread_id', $thread->id)->first(['id', 'sent_at']);
            if ($line !== null) {
                $older->whereRowValues(['sent_at', 'id'], '<', [$line->sent_at->format('Y-m-d H:i:s.uP'), $line->id]);
            }
        })->orderByDesc('sent_at')->orderByDesc('id')->limit(self::AT_ONCE + 1)->get();
        $more = $rows->count() > self::AT_ONCE;
        $rows = $rows->take(self::AT_ONCE)->reverse()->values();

        return [
            'lines' => array_values($rows->map(fn (SupportMessage $line): array => [
                'id' => $line->id, 'isOurs' => $line->sender_side === 'staff', 'body' => (string) $line->body_enc,
                'at' => $line->sent_at->toIso8601ZuluString(), 'by' => $names[$line->sender_user_id] ?? null,
            ])->all()),
            'before' => $more ? $rows->first()?->id : null,
        ];
    }
}
