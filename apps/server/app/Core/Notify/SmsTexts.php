<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Ui\BrandTheme;
use Illuminate\Http\Request;
use SensitiveParameter;

/**
 * The published words of an SMS (plan-WP-15 decision 5): in the language that was asked for, else in the other one. `{{brand}}` is
 * always filled in here, in the language of the text, so no text and no sender holds our name as letters.
 */
final class SmsTexts
{
    public function __construct(private readonly TemplateRenderer $renderer) {}

    /**
     * @param  array<string, string|int>  $values
     * @return SmsText|null null: no published words for this key
     */
    public function of(string $key, ?string $locale, #[SensitiveParameter] array $values = []): ?SmsText
    {
        $template = null;
        foreach ($locale === 'en' ? ['en', 'bn'] : ['bn', 'en'] as $language) {
            $template ??= NotificationTemplate::query()->publishedFor($key, NotifyChannel::Sms, $language)->first();
        }
        if ($template === null) {
            return null;
        }
        $brand = BrandTheme::for(Request::create('/'))->name($template->locale);

        return new SmsText($key, $this->renderer->render((string) $template->body, ['brand' => $brand] + $values), $template->version);
    }
}
