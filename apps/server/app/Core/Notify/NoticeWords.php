<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Settings\SettingsService;
use App\Core\Time\DigitStyle;
use App\Core\Ui\BrandTheme;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * How a notice reads: its published texts, our name, the digits. A job tells thousands of people the same thing, so while a job of
 * the queue runs they are read once and dropped at its end: a new text counts from the next job. Outside a job nothing is kept.
 *
 * Only how a message looks belongs here. What stops a message (SmsByNotice, the limits, sample mode, everything about the person)
 * is read for each one.
 */
final class NoticeWords
{
    /** @var list<array<string, mixed>> what each running job keeps, the innermost last: a job may run another one at once inside itself */
    private array $jobs = [];

    public function __construct(private readonly SettingsService $settings) {}

    /** @return Collection<int, NotificationTemplate> the published texts of a key, of every channel and language */
    public function of(string $templateKey): Collection
    {
        return $this->kept("texts.{$templateKey}", fn (): Collection => NotificationTemplate::query()
            ->where('key', $templateKey)->where('status', TemplateStatus::Published->value)->get());
    }

    public function brand(string $locale): string
    {
        return $this->kept('brand', fn (): BrandTheme => BrandTheme::for(Request::create('/')))->name($locale);
    }

    /** The digits of a login that has chosen none (BR-12). */
    public function digits(): DigitStyle
    {
        return $this->kept('digits', fn (): DigitStyle => DigitStyle::from($this->settings->enum('lang.digits')));
    }

    public function jobBegins(): void
    {
        $this->jobs[] = [];
    }

    public function jobEnds(): void
    {
        array_pop($this->jobs);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private function kept(string $what, Closure $read): mixed
    {
        $job = array_key_last($this->jobs);
        if ($job === null) {
            return $read();
        }

        return $this->jobs[$job][$what] ??= $read();
    }
}
