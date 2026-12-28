<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Texts;

use App\Core\Http\PublicUrl;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NoticeRules;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\TemplateRenderer;
use App\Core\Notify\TemplateStatus;
use App\Core\Time\DhakaTime;
use App\Modules\Support\Support\TextNames;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** One text of AD-37 in both languages: what is sent, the draft beside it, the versions before (props: MessageTextPage). */
final class ReadText
{
    /** Older ones stand in the database, and nobody goes back that far. */
    private const int OLD_ONES = 20;

    public function __construct(private readonly TextRules $rules, private readonly TemplateRenderer $renderer, private readonly TextNames $titles) {}

    /** @return array<string, mixed> */
    public function handle(string $id, bool $mayPublish): array
    {
        $any = NotificationTemplate::query()->findOrFail($id);
        $now = [];
        $old = [];
        foreach (['bn', 'en'] as $locale) {
            $of = (clone $any)->forceFill(['locale' => $locale]);
            $now[$locale] = TextVersions::read($of);
            $old[$locale] = NotificationTemplate::query()->where(TextVersions::of($of))->where('status', TemplateStatus::Retired->value)
                ->orderByDesc('version')->limit(self::OLD_ONES)->get();
        }
        abort_if($now['bn']->live === null || $now['en']->live === null, 404);
        $names = self::names(collect([...$old['bn'], ...$old['en'], $now['bn']->live, $now['en']->live, $now['bn']->draft, $now['en']->draft])->filter());

        $texts = [];
        foreach ($now as $locale => $text) {
            /** @var NotificationTemplate $live */
            $live = $text->live;
            $texts[$locale] = [
                'version' => $text->shown,
                'live' => $this->words($live, $names),
                'draft' => $text->draft === null ? null : $this->words($text->draft, $names),
                'old' => $old[$locale]->map(fn (NotificationTemplate $one): array => [
                    ...$this->words($one, $names),
                    'restoreUrl' => $mayPublish ? self::url($one, '/restore') : null,
                ])->values()->all(),
                'values' => $this->rules->values($live),
                'titleValues' => $this->rules->titleValues($live),
                'mustKeep' => $this->rules->mustKeep($live),
                'saveUrl' => self::url($live),
                'publishUrl' => $mayPublish && $text->draft !== null ? self::url($live, '/publish') : null,
            ];
        }

        return [
            'textKey' => $any->key,
            'name' => $this->titles->of([$any->key])[$any->key],
            'area' => explode('.', $any->key)[0],
            'channel' => $any->channel->value,
            'pot' => $any->channel === NotifyChannel::Sms ? NoticeRules::of($any->key)?->pot->value : null,
            'mostParts' => TextRules::MOST_PARTS,
            'mayPublish' => $mayPublish,
            'texts' => $texts,
            'backUrl' => PublicUrl::to('/admin/message-texts'),
        ];
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed> MessageTextWords
     */
    private function words(NotificationTemplate $text, array $names): array
    {
        $isOurs = $text->edited_by === NotificationTemplate::SEEDED_BY;

        return [
            'id' => $text->id,
            'number' => $text->version,
            'title' => $text->title,
            'body' => $text->body,
            'preview' => ['title' => $text->title === null ? null : $this->example($text, $text->title), 'body' => $this->example($text, $text->body)],
            'parts' => $this->rules->parts($text, $text->body),
            'costs' => $this->rules->costs($text, $text->body),
            'at' => DhakaTime::toDhaka($text->updated_at)->toIso8601String(),
            'by' => $isOurs ? null : ($names[$text->edited_by] ?? ''),
        ];
    }

    /** With our name and an example of a day and a time; every other value stands as its name in brackets. */
    private function example(NotificationTemplate $text, string $words): string
    {
        $values = [];
        foreach ($this->renderer->placeholders($words) as $name) {
            $values[$name] = match ($name) {
                'brand' => TextRules::brand($text->locale),
                'date' => '15/01/2027',
                'time' => '5:30 pm',
                default => "[{$name}]",
            };
        }

        return $this->renderer->render($words, $values);
    }

    /**
     * Who wrote them, in one query; an account without a name is left out.
     *
     * @param  Collection<int, NotificationTemplate>  $texts
     * @return array<string, string>
     */
    private static function names(Collection $texts): array
    {
        /** @var array<string, string> $names */
        $names = DB::table('staff_profiles')->whereIn('user_id', $texts->pluck('edited_by')->unique()->all())->pluck('display_name', 'user_id')->all();

        return $names;
    }

    private static function url(NotificationTemplate $text, string $rest = ''): string
    {
        return PublicUrl::to("/admin/message-texts/{$text->id}{$rest}");
    }
}
