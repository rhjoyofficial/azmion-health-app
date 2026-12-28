<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Texts;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\TemplateStatus;
use App\Modules\Support\Support\TextNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The texts of AD-37, one row for a key and its channel, both languages in it, 20 a page. */
final class ListTexts
{
    public function __construct(private readonly TextRules $rules, private readonly TextNames $names) {}

    /** @return Paginated<array<string, mixed>> MessageTextRow */
    public function handle(Request $request): Paginated
    {
        $page = ListQuery::from($request)->defaultSort('key')->filters([
            'channel' => fn (Builder $query, string $channel): Builder => $query->where('channel', NotifyChannel::tryFrom($channel)->value ?? throw InvalidListQuery::field('filter.channel', 'Unknown channel.')),
            'area' => fn (Builder $query, string $area): Builder => $query->whereRaw("split_part(key, '.', 1) = ?", [$area]),
            'waiting' => fn (Builder $query, string $yes): Builder => $query->whereExists(fn ($draft) => $draft->selectRaw('1')->from('notification_templates as d')
                ->join('notification_templates as p', fn ($join) => $join->on('p.key', '=', 'd.key')->on('p.channel', '=', 'd.channel')->on('p.locale', '=', 'd.locale')->where('p.status', TemplateStatus::Published->value))
                ->whereColumn('d.key', 'notification_templates.key')->whereColumn('d.channel', 'notification_templates.channel')->where('d.status', TemplateStatus::Draft->value)
                ->whereRaw('(d.title, d.body) IS DISTINCT FROM (p.title, p.body)')),
        ])->cursor(self::firstOfEach());

        $texts = NotificationTemplate::query()->whereIn('key', array_map(fn (NotificationTemplate $row): string => $row->key, $page->data))
            ->where('status', '<>', TemplateStatus::Retired->value)->get()
            ->groupBy(fn (NotificationTemplate $text): string => "{$text->key} {$text->channel->value}");

        $names = $this->names->of(array_values(array_unique(array_map(fn (NotificationTemplate $row): string => $row->key, $page->data))));

        $brand = ['bn' => TextRules::brand('bn'), 'en' => TextRules::brand('en')];

        /** @var Paginated<array<string, mixed>> $rows */
        $rows = new Paginated(array_map(function (NotificationTemplate $row) use ($texts, $names, $brand): array {
            $words = [];
            $parts = [];
            $waiting = [];
            foreach (['bn', 'en'] as $locale) {
                $own = $texts->get("{$row->key} {$row->channel->value}")?->where('locale', $locale);
                $live = $own?->firstWhere('status', TemplateStatus::Published);
                $draft = $own?->firstWhere('status', TemplateStatus::Draft);
                $words[$locale] = (string) ($live->title ?? $live?->body);
                $parts[$locale] = $live === null ? null : $this->rules->parts($live, $live->body, $brand[$locale]);
                if ($draft !== null && [$draft->title, $draft->body] !== [$live?->title, $live?->body]) {
                    $waiting[] = $locale;
                }
            }

            return ['id' => $row->id, 'key' => $row->key, 'name' => $names[$row->key], 'area' => explode('.', $row->key)[0], 'channel' => $row->channel->value, 'words' => $words, 'parts' => $parts, 'waiting' => $waiting];
        }, $page->data), $page->meta, $page->links);

        return $rows;
    }

    /** @return list<string> the first word of every key, for the filter */
    public function areas(): array
    {
        /** @var list<string> $areas */
        $areas = DB::table('notification_templates')->where('status', TemplateStatus::Published->value)->selectRaw("DISTINCT split_part(key, '.', 1) AS area")->orderBy('area')->pluck('area')->all();

        return $areas;
    }

    /**
     * Every text is there in Bangla, so its published Bangla version stands for the pair.
     *
     * @return Builder<NotificationTemplate>
     */
    private static function firstOfEach(): Builder
    {
        return NotificationTemplate::query()->select(['id', 'key', 'channel', 'locale'])->where('status', TemplateStatus::Published->value)->where('locale', 'bn');
    }
}
