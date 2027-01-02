<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Watch;

use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\SmsTexts;
use App\Core\Phone\BdPhone;
use App\Core\Settings\AlarmPhoneNumbers;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Core\Time\DigitStyle;
use App\Models\User;
use App\Modules\Foundation\Models\ServiceAlarm;
use App\Modules\Foundation\Support\SecurityNotices;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells our people: every active admin in the app and by mail, and for the call server, the database and the website the alarm phones by
 * SMS. Each on its own, so that one who cannot be told holds up nobody. The process of the watch sends by itself (WatchServices), no
 * worker is needed. Who was told, and how it went, stands in `service_alarm_notices`.
 */
final readonly class AlarmCall
{
    public function __construct(
        private Notifier $notifier,
        private Outbox $outbox,
        private SmsTexts $texts,
        private SettingsService $settings,
        private Clock $clock,
    ) {}

    /** @return bool somebody has it: in the app, or a company took the SMS */
    public function tell(ServiceAlarm $alarm, AlarmNews $news): bool
    {
        // The same round told twice is one message (the watch died in the middle of it); the next round is another one.
        $once = $news->words().":{$alarm->id}:".($alarm->told_at?->getTimestamp() ?? 0);
        $isTold = false;
        foreach (SecurityNotices::activeAdmins() as $admin) {
            $isTold = $this->one(fn (): bool => $this->admin($alarm, $news, $admin, "{$once}:{$admin->id}")) || $isTold;
        }
        if (in_array($alarm->service, config()->array('health.watch.by_sms'), true)) {
            foreach (self::phones($this->settings) as $phone) {
                $isTold = $this->one(fn (): bool => $this->phone($alarm, $news, $phone, "{$once}:{$phone}")) || $isTold;
            }
        }

        return $isTold;
    }

    /** @return list<string> */
    public static function phones(SettingsService $settings): array
    {
        return array_values(AlarmPhoneNumbers::of(array_column($settings->json('support.alarm_phones'), 'proof')));
    }

    /** @return array{service: string, time: string} the name of the service in this language, and since when it is red */
    public static function values(string $service, CarbonInterface $since, string $locale, DigitStyle $digits): array
    {
        return ['service' => (string) __("admin_system.service.{$service}", locale: $locale), 'time' => DateFormat::dateTime($since, $digits)];
    }

    private function admin(ServiceAlarm $alarm, AlarmNews $news, User $admin, string $once): bool
    {
        $locale = in_array($admin->locale, Notifier::LOCALES, true) ? $admin->locale : $this->settings->enum('lang.staff_default');
        $digits = DigitStyle::tryFrom($admin->digits) ?? DigitStyle::from($this->settings->enum('lang.digits'));
        $channels = $admin->email === null ? [NotifyChannel::InApp] : [NotifyChannel::InApp, NotifyChannel::Email];
        $notice = $this->notifier->notify($admin, $news->words(), self::values($alarm->service, $alarm->started_at, $locale, $digits), locale: $locale, channels: $channels, once: $once);
        if ($notice === null) {
            return true;
        }
        $this->keep($alarm, $news, 'app', 'sent', ['user_id' => $admin->id]);
        $mail = MessageLog::query()->where('notification_id', $notice->id)->where('channel', NotifyChannel::Email->value)->value('status');
        if (is_string($mail)) {
            $this->keep($alarm, $news, 'mail', $mail, ['user_id' => $admin->id]);
        }

        return true;
    }

    private function phone(ServiceAlarm $alarm, AlarmNews $news, string $phone, string $once): bool
    {
        $locale = $this->settings->enum('lang.staff_default');
        $text = $this->texts->of($news->words(), $locale, self::values($alarm->service, $alarm->started_at, $locale, DigitStyle::from($this->settings->enum('lang.digits'))));
        if ($text === null) {
            return false;
        }
        $state = $this->outbox->smsNow(OutgoingSms::toNumber($phone, $news->words(), $text->body, Pot::Urgent, once: $once,
            validUntil: $this->clock->now()->addHour(), templateVersion: $text->version));
        $this->keep($alarm, $news, 'sms', $state->value, ['phone_mask' => BdPhone::mask($phone)]);

        return $state->handedOver();
    }

    /** @param  array{user_id?: string, phone_mask?: string}  $who */
    private function keep(ServiceAlarm $alarm, AlarmNews $news, string $way, string $outcome, array $who): void
    {
        DB::table('service_alarm_notices')->insert(['service_alarm_id' => $alarm->id, 'what' => $news->value, 'way' => $way, 'outcome' => $outcome, 'told_at' => $this->clock->now(), ...$who]);
    }

    /** @param  Closure(): bool  $tell */
    private function one(Closure $tell): bool
    {
        try {
            return $tell();
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
