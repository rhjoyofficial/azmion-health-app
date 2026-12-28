<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Texts;

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\TemplateStatus;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One text (key, channel, language) as it stands: the published version, the draft beside it, and one number of the screen for
 * both. Whoever saves, publishes or goes back sends that number, so nobody writes over words they have not seen, and an admin
 * publishes only the words that stood on the page (plan-WP-15 decision 19).
 */
final readonly class TextVersions
{
    private function __construct(
        public ?NotificationTemplate $live,
        public ?NotificationTemplate $draft,
        public string $shown,
    ) {}

    /** The number first, the words after it: a save in between makes the number old, never the words. */
    public static function read(NotificationTemplate $any): self
    {
        $rows = NotificationTemplate::query()->where(self::of($any))->where('status', '<>', TemplateStatus::Retired->value);
        $versions = array_values(array_filter(array_map(
            static fn (mixed $id): ?string => ETag::of('notification_templates', (string) $id),
            (clone $rows)->orderBy('id')->pluck('id')->all(),
        )));
        $texts = $rows->orderByDesc('version')->get();

        return new self(
            $texts->firstWhere('status', TemplateStatus::Published),
            $texts->firstWhere('status', TemplateStatus::Draft),
            ETag::ofSet('message_text:'.implode(':', self::of($any)), $versions),
        );
    }

    /**
     * For a change: one at a time for this text, and only from the page as it is now. The advisory lock makes the second one wait
     * and then read what the first one wrote; the rows are touched as well, so that at REPEATABLE READ the second one fails and
     * runs again instead of working on its old view.
     *
     * @throws StaleWrite
     */
    public static function lock(NotificationTemplate $any, ?string $sent): self
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A message text is locked inside the transaction that changes it.');
        }
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['message_text:'.implode(':', self::of($any))]);
        NotificationTemplate::query()->where(self::of($any))->where('status', '<>', TemplateStatus::Retired->value)
            ->toBase()->update(['updated_at' => DB::raw('updated_at')]);
        $now = self::read($any);

        return ETag::matches($sent, $now->shown) ? $now : throw new StaleWrite;
    }

    /**
     * Every write of a row goes through here, because the number of the page is made from `updated_at`. Eloquent would set that to the
     * time of now, and with a clock that stands or goes back a second write would give the number of the first one again. So only
     * ETag::touch() moves it, and always forward.
     */
    public static function write(NotificationTemplate $row): void
    {
        $row->timestamps = ! $row->exists;
        $row->save();
        ETag::touch('notification_templates', $row->id);
    }

    public static function nextNumber(NotificationTemplate $any): int
    {
        return (int) NotificationTemplate::query()->where(self::of($any))->max('version') + 1;
    }

    /** @return array{key: string, channel: string, locale: string} */
    public static function of(NotificationTemplate $text): array
    {
        return ['key' => $text->key, 'channel' => $text->channel->value, 'locale' => $text->locale];
    }
}
