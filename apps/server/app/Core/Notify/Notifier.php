<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Contracts\PushSender;
use App\Core\Notify\Events\NotificationCreated;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DigitStyle;
use App\Core\Ui\BrandTheme;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Tells one login something (spec/01 section 6.1, plan-WP-15 decisions 1, 3 and 10):
 *
 *   $notifier->notify($user, 'booking.confirmed', ['date' => $date, 'time' => $time],
 *       link: new NotificationLink('booking', $booking->id), personId: $personId, about: new MessageAbout('booking', $booking->id),
 *       once: "booking.confirmed:{$booking->id}:{$start}:{$user->id}", validUntil: $start);
 *
 * - Every notice stands in the notice centre, so every key needs a published in_app text. Its SMS and its mail are rows of the
 *   Outbox, written in the same transaction and sent after the commit; there each is asked again whether it may still go.
 * - An SMS needs a row in NoticeRules (pot, circle, night, must arrive), published words and a yes of the setting. A mail
 *   needs published words. Push waits for the phone app.
 * - Language: the one asked for, else the user's, else Bangla (DR-22); a text that does not exist in it comes in the other one.
 *   `{{brand}}` is filled in here. All texts are filled in before anything is written, so a missing value refuses the whole.
 */
final class Notifier
{
    /** @var list<string> */
    public const array LOCALES = ['bn', 'en'];

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly TemplateRenderer $renderer,
        private readonly Outbox $outbox,
        private readonly NoticeKeys $keys,
        private readonly SmsByNotice $byNotice,
        private readonly PushSender $push,
    ) {}

    /**
     * @param  array<string, string|int>  $values  values a text does not use are ignored
     * @param  list<NotifyChannel>|null  $channels  null = every channel with a published text; in_app is always added
     * @param  string|null  $once  `{key}:{thing}:{state}:{login}`, for everything that comes from an event or a clock: told once
     * @param  CarbonImmutable|null  $validUntil  later than this the SMS and the mail are of no use; a consult puts its start here
     * @param  CarbonImmutable|null  $notBefore  holds the SMS only
     * @param  MessageAbout|null  $about  what is asked before it leaves: is it still true? Only NoticeRules::tellsWhatHappened() needs none
     * @param  bool  $withSms  false: this login reads it in the app, another one of the same person gets the SMS (decision 8)
     * @return Notification|null null: told before; an SMS that had ended as "not true any more" may still have been written
     */
    public function notify(
        User $user,
        string $templateKey,
        array $values = [],
        ?NotificationLink $link = null,
        ?string $personId = null,
        ?string $locale = null,
        ?array $channels = null,
        ?string $once = null,
        ?CarbonImmutable $validUntil = null,
        ?CarbonImmutable $notBefore = null,
        ?MessageAbout $about = null,
        bool $withSms = true,
    ): ?Notification {
        $locale = $this->localeFor($user, $locale);
        $rule = NoticeRules::of($templateKey);
        $smsKey = $rule->words ?? $templateKey;
        $wantsSms = $withSms && $rule !== null && $this->byNotice->isOn($rule)
            && ($channels === null ? $this->isPublished($smsKey, NotifyChannel::Sms) : in_array(NotifyChannel::Sms, $channels, true));
        $others = array_filter($channels ?? $this->publishedChannels($templateKey), fn (NotifyChannel $one): bool => $one !== NotifyChannel::Sms);
        $channels = NotifyChannel::sorted([NotifyChannel::InApp, ...$others, ...($wantsSms ? [NotifyChannel::Sms] : [])]);
        $circle = $channels === [NotifyChannel::InApp] ? null : $this->circleOf($templateKey, $rule, $personId, $about);
        if ($circle === null) {
            $channels = [NotifyChannel::InApp];
        }

        /** @var array<string, RenderedMessage> $messages */
        $messages = [];
        foreach ($channels as $channel) {
            $messages[$channel->value] = $this->render($channel === NotifyChannel::Sms ? $smsKey : $templateKey, $channel, $locale, $values, $this->digitsFor($user));
        }

        return DB::transaction(function () use ($user, $templateKey, $link, $personId, $channels, $messages, $rule, $circle, $once, $validUntil, $notBefore, $about): ?Notification {
            $isNew = $once === null || $this->keys->claim(self::step($once, NotifyChannel::InApp)) !== null;
            $notice = $isNew ? $this->write($user, $templateKey, $messages[NotifyChannel::InApp->value], $channels, $link, $personId) : null;

            $sms = $messages[NotifyChannel::Sms->value] ?? null;
            if ($sms !== null && $rule !== null && $circle !== null) {
                $this->outbox->sms(OutgoingSms::toLogin(
                    $user->id, $templateKey, $sms->body, $rule->pot, $circle, $personId, $about,
                    $once === null ? null : self::step($once, NotifyChannel::Sms), $validUntil, $notBefore, $rule->mustArrive,
                    $sms->templateVersion, $notice?->id, $notice?->created_at,
                ));
            }
            $mail = $messages[NotifyChannel::Email->value] ?? null;
            if ($mail !== null && $circle !== null) {
                $this->outbox->mail(new OutgoingMail(
                    $user->id, $templateKey, (string) $mail->title, $mail->body, $circle, $personId, $about,
                    $once === null ? null : self::step($once, NotifyChannel::Email), $validUntil, $mail->templateVersion, $notice?->id, $notice?->created_at,
                ));
            }

            if ($notice !== null) {
                $this->tellOpenPages($notice, $link);
            }

            return $notice;
        });
    }

    /**
     * Whom the SMS and the mail ask again when they leave. Null: a sender forgot the rule, the person or the thing. That is reported,
     * the notice stands in the app, behind the login, and nothing leaves.
     */
    private function circleOf(string $templateKey, ?NoticeRule $rule, ?string $personId, ?MessageAbout $about): ?Circle
    {
        try {
            return Circle::checked($rule?->circle, $personId, $about);
        } catch (LogicException $fault) {
            report(new LogicException("notice {$templateKey} stays in the app: {$fault->getMessage()}", previous: $fault));

            return null;
        }
    }

    /** After the commit; a live line that is down is reported and takes nothing away: the page also asks by itself. */
    private function tellOpenPages(Notification $notice, ?NotificationLink $link): void
    {
        $live = new NotificationCreated($notice->user_id, $notice->id, $link?->type, $notice->template_key);
        DB::afterCommit(fn () => rescue(fn () => event($live)));
    }

    /** One key for each way: an SMS that comes later than its notice is not swallowed by it. */
    private static function step(string $once, NotifyChannel $channel): string
    {
        return "{$once}:{$channel->value}";
    }

    /** @param  list<NotifyChannel>  $channels */
    private function write(User $user, string $key, RenderedMessage $text, array $channels, ?NotificationLink $link, ?string $personId): Notification
    {
        $now = $this->clock->now();
        $hasPush = in_array(NotifyChannel::Push, $channels, true);

        return Notification::query()->create([
            'created_at' => $now,
            'updated_at' => $now,
            'user_id' => $user->id,
            'person_id' => $personId,
            'template_key' => $key,
            'template_version' => $text->templateVersion,
            'channels' => $channels,
            // The row is the notice. What became of its SMS and mail stands in their own rows.
            'delivered_channels' => [NotifyChannel::InApp],
            'title' => $text->title,
            'body_enc' => $text->body,
            // An empty JSON object, not a list, when there is no link (the column holds an object).
            'data' => $link?->toArray() ?? (object) [],
            'push_status' => $hasPush ? ($this->push->available() ? 'queued' : 'skipped') : null,
        ]);
    }

    /** @param  array<string, string|int>  $values */
    private function render(string $key, NotifyChannel $channel, string $locale, array $values, DigitStyle $digits): RenderedMessage
    {
        $template = NotificationTemplate::query()->publishedFor($key, $channel, $locale)->first()
            ?? NotificationTemplate::query()->publishedFor($key, $channel, $this->otherLocale($locale))->first()
            ?? throw TemplateNotFound::for($key, $channel, $locale);
        $values = ['brand' => BrandTheme::for(Request::create('/'))->name($template->locale)] + $values;

        return new RenderedMessage(
            locale: $template->locale,
            templateVersion: $template->version,
            title: $template->title === null ? null : $this->renderer->renderTitle($template->title, $values, $digits),
            body: $this->renderer->render($template->body, $values, $digits),
        );
    }

    private function isPublished(string $key, NotifyChannel $channel): bool
    {
        return NotificationTemplate::query()->where('key', $key)->where('channel', $channel->value)->where('status', TemplateStatus::Published->value)->exists();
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
