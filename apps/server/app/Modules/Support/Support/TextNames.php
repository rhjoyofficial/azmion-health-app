<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\TemplateRenderer;
use App\Core\Ui\Words;
use App\Modules\Support\Actions\Texts\TextRules;

/**
 * What the staff call a message: the title of its notice, or, where it has none (a code, a text without a notice), a name of ours.
 * It says which message it was, never what one held: a title has no value of a person in it but our own name.
 */
final class TextNames
{
    public function __construct(private readonly TemplateRenderer $renderer) {}

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public function of(array $keys): array
    {
        $locale = app()->getLocale();
        $titles = NotificationTemplate::query()->where('status', 'published')->where('channel', NotifyChannel::InApp->value)->where('locale', $locale)
            ->whereIn('key', $keys)->pluck('title', 'key')->all();
        $brand = TextRules::brand($locale);
        $names = [];
        foreach ($keys as $key) {
            $title = (string) ($titles[$key] ?? '');
            $isPlain = $title !== '' && array_diff($this->renderer->placeholders($title), ['brand']) === [];
            $word = "message_texts.name.{$key}";
            $names[$key] = match (true) {
                $isPlain => $this->renderer->render($title, ['brand' => $brand]),
                ($ours = Words::get($word)) !== $word => $ours,
                default => $key,
            };
        }

        return $names;
    }
}
