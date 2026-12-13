<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Models\Notification;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DigitStyle;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sends a message from a template (spec/01 section 6.1, FR-NTF-01..03):
 *
 *   $notifier->notify($user, 'booking.confirmed', ['doctor_name' => $name, 'starts' => $dateText],
 *       link: new NotificationLink('booking', $booking->id));
 *
 * - Every notification lands in the notification centre (in_app), so every key needs a published in_app template.
 *   Other channels: the ones asked for, or by default every channel with a published template for the key.
 * - Language: the one asked for, else the user's, else Bangla (DR-22 patient default); a channel whose template
 *   has no version in that language uses the other one.
 * - All texts are rendered before anything is written, so a missing value refuses the whole notification.
 * - One transaction writes the row; one DeliverNotification job per channel is queued after the commit.
 *
 * The row pins the in_app template version; the other channels' versions travel with their job.
 * Quiet hours and per-user channel choices are decided by the caller (Notifications module), not here.
 */
final class Notifier
{
    /** @var list<string> */
    public const array LOCALES = ['bn', 'en'];

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly TemplateRenderer $renderer,
    ) {}

    /**
     * @param  array<string, string|int>  $values  placeholder values; values a template does not use are ignored
     * @param  list<NotifyChannel>|null  $channels  null = every channel with a published template; in_app is always added
     */
    public function notify(
        User $user,
        string $templateKey,
        array $values = [],
        ?NotificationLink $link = null,
        ?string $personId = null,
        ?string $locale = null,
        ?array $channels = null,
    ): Notification {
        $locale = $this->localeFor($user, $locale);
        $digits = $this->digitsFor($user);
        $channels = NotifyChannel::sorted([NotifyChannel::InApp, ...($channels ?? $this->publishedChannels($templateKey))]);

        /** @var array<string, RenderedMessage> $messages */
        $messages = [];
        foreach ($channels as $channel) {
            $messages[$channel->value] = $this->render($templateKey, $channel, $locale, $values, $digits);
        }
        $inApp = $messages[NotifyChannel::InApp->value];

        return DB::transaction(function () use ($user, $templateKey, $link, $personId, $channels, $messages, $inApp): Notification {
            $now = $this->clock->now();

            $notification = Notification::query()->create([
                'created_at' => $now,
                'updated_at' => $now,
                'user_id' => $user->id,
                'person_id' => $personId,
                'template_key' => $templateKey,
                'template_version' => $inApp->templateVersion,
                'channels' => $channels,
                'delivered_channels' => [],
                'title' => $inApp->title,
                'body_enc' => $inApp->body,
                // An empty JSON object, not a list, when there is no link (the column holds an object).
                'data' => $link?->toArray() ?? (object) [],
                'push_status' => in_array(NotifyChannel::Push, $channels, true) ? 'queued' : null,
            ]);

            $createdAt = $now->utc()->format(Notification::TIME_FORMAT);
            foreach ($channels as $channel) {
                $message = $channel === NotifyChannel::InApp ? null : $messages[$channel->value];
                DeliverNotification::dispatch($notification->id, $createdAt, $channel, $message)->afterCommit();
            }

            return $notification;
        });
    }

    /** @param  array<string, string|int>  $values */
    private function render(string $key, NotifyChannel $channel, string $locale, array $values, DigitStyle $digits): RenderedMessage
    {
        $template = NotificationTemplate::query()->publishedFor($key, $channel, $locale)->first()
            ?? NotificationTemplate::query()->publishedFor($key, $channel, $this->otherLocale($locale))->first()
            ?? throw TemplateNotFound::for($key, $channel, $locale);

        return new RenderedMessage(
            locale: $template->locale,
            templateVersion: $template->version,
            title: $template->title === null ? null : $this->renderer->renderTitle($template->title, $values, $digits),
            body: $this->renderer->render($template->body, $values, $digits),
        );
    }

    /** @return list<NotifyChannel> */
    private function publishedChannels(string $key): array
    {
        return array_values(NotificationTemplate::query()
            ->where('key', $key)
            ->where('status', TemplateStatus::Published->value)
            ->distinct()
            ->pluck('channel')
            ->map(fn (mixed $channel): NotifyChannel => $channel instanceof NotifyChannel ? $channel : NotifyChannel::from((string) $channel))
            ->all());
    }

    private function localeFor(User $user, ?string $asked): string
    {
        if ($asked !== null && ! in_array($asked, self::LOCALES, true)) {
            throw new InvalidArgumentException("not a supported language: {$asked}");
        }

        // users.locale arrives in WP-03; until then the attribute is simply absent.
        $candidate = $asked ?? ($user->getAttributes()['locale'] ?? null);

        return in_array($candidate, self::LOCALES, true) ? $candidate : 'bn';
    }

    private function otherLocale(string $locale): string
    {
        return $locale === 'bn' ? 'en' : 'bn';
    }

    /** The user's own digit choice (users.digits, WP-03) when there is one, else the setting lang.digits (BR-12). */
    private function digitsFor(User $user): DigitStyle
    {
        $own = $user->getAttributes()['digits'] ?? null;

        return (is_string($own) ? DigitStyle::tryFrom($own) : null) ?? DigitStyle::from($this->settings->enum('lang.digits'));
    }
}
