<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NoticeKeys;
use App\Core\Notify\NoticeWords;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\Outbox;
use App\Core\Notify\OutgoingSms;
use App\Core\Notify\Pot;
use App\Core\Notify\Pots;
use App\Core\Notify\TemplateRenderer;
use App\Core\Settings\AlarmPhoneNumbers;
use App\Core\Settings\Checks\AlarmPhones;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who is woken by a danger word (plan-WP-15 decision 34): an SMS to each phone of `support.alarm_phones`. Never in the request of the
 * person who wrote: RingAlarmJob after the commit, and the clock of every minute for what is left.
 *
 * One brake for the whole house: one round in 10 minutes, whoever wrote and through whichever door. One row of `notice_keys` decides
 * who starts it (race N14). When half of the pot of the day is gone, one round an hour, so that a joke cannot use up the night.
 * Each hit rings as soon as the brake allows, and once more when nobody has looked after 15 minutes. After that it is a task (AlarmClock).
 */
final class StaffAlarm
{
    public const string TEXT = 'staff.danger_words';

    public const int AGAIN_AFTER_MINUTES = 15;

    private const string ROUND = 'alarm.round:house';

    private const int BRAKE_MINUTES = 10;

    private const int SLOW_BRAKE_MINUTES = 60;

    /** Whatever can carry a danger word: the three columns are the same on each. */
    private const array PLACES = ['support_threads', 'complaints', 'contact_messages'];

    public function __construct(
        private readonly NoticeKeys $keys,
        private readonly Pots $pots,
        private readonly Outbox $outbox,
        private readonly NoticeWords $words,
        private readonly TemplateRenderer $renderer,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @return bool a round went out */
    public function ring(): bool
    {
        $phones = $this->phones();
        $now = $this->clock->now();
        if ($phones === [] || ! $this->isDue($now)) {
            return false;
        }
        $texts = $this->words->of(self::TEXT);
        $locale = $this->settings->enum('lang.staff_default');
        $text = $texts->first(fn (NotificationTemplate $one): bool => $one->channel === NotifyChannel::Sms && $one->locale === $locale);
        if ($text === null) {
            return false;
        }
        $body = $this->renderer->render($text->body, ['brand' => $this->words->brand($locale), 'count' => $this->waiting()]);
        $since = $now->subMinutes($this->isHalfGone() ? self::SLOW_BRAKE_MINUTES : self::BRAKE_MINUTES);

        return DB::transaction(function () use ($phones, $now, $since, $body, $text): bool {
            if (! $this->keys->turn(self::ROUND, $since)) {
                return false;
            }
            foreach ($phones as $phone) {
                $this->outbox->sms(OutgoingSms::toNumber($phone, self::TEXT, $body, Pot::NightAlarm,
                    once: self::TEXT.":{$now->toIso8601ZuluString('microsecond')}:{$phone}", validUntil: $now->addHour(), templateVersion: $text->version));
            }

            return true;
        }, 3);
    }

    /** How many cases hold a danger word that nobody of ours has looked at. */
    public function waiting(): int
    {
        return array_sum(array_map(fn (string $place): int => self::unseen($place)->count(), self::PLACES));
    }

    /** @return list<string> */
    public function phones(): array
    {
        return array_values(AlarmPhoneNumbers::of(array_column($this->settings->json(AlarmPhones::KEY), 'proof')));
    }

    /** A hit that no round has told of yet, or one that nobody has looked at 15 minutes after it came and that had no second round. */
    private function isDue(CarbonImmutable $now): bool
    {
        $last = $this->keys->lastTurn(self::ROUND);
        $old = $now->subMinutes(self::AGAIN_AFTER_MINUTES);

        return array_any(self::PLACES, fn (string $place): bool => self::unseen($place)
            ->when($last !== null, fn (Builder $hits) => $hits->where(fn (Builder $either) => $either->where('urgent_at', '>', $last)
                ->orWhere(fn (Builder $second) => $second->where('urgent_at', '<=', $old)->where('urgent_at', '>', $last?->subMinutes(self::AGAIN_AFTER_MINUTES)))))
            ->exists());
    }

    private static function unseen(string $place): Builder
    {
        return DB::table($place)->whereNotNull('urgent_at')->whereNull('urgent_seen_at');
    }

    private function isHalfGone(): bool
    {
        $pot = $this->pots->today()[Pot::NightAlarm->value];

        return $pot['ceiling'] <= $pot['parts'] * 2;
    }
}
