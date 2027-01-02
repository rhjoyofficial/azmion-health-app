<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Watch;

use App\Core\Notify\Mail\MailSender;
use App\Core\Notify\Sms\SmsMessage;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Ui\BrandTheme;
use App\Modules\Foundation\Models\ServiceAlarm;
use App\Modules\Foundation\Support\SecurityNotices;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The alarm for the database itself. Admins, phones, words, settings and the message log all lie in it, so while it is well fill() puts
 * what is needed into the Pocket, and look() lives from that alone: SMS to the alarm phones and mail to the admins, handed to the
 * companies directly. No row can be written meanwhile; cameBack() writes down what happened.
 *
 * @phpstan-import-type Contact from Pocket
 * @phpstan-import-type Told from Pocket
 * @phpstan-import-type Inside from Pocket
 * @phpstan-import-type Away from Pocket
 */
final readonly class WithoutDatabase
{
    private const int IN_A_ROW_MINUTES = 3;

    /** Nobody can say "seen" while the database is away, and no pot counts these. So it ends by itself. */
    private const int MOST_ROUNDS = 12;

    public function __construct(private Pocket $pocket, private SmsSender $sms, private MailSender $mail, private Clock $clock) {}

    /** One look that found the database dead. Asks the database nothing. */
    public function look(string $fault): void
    {
        $inside = $this->pocket->open();
        if ($inside === null) {
            Log::critical('The database does not answer, and the watch has nobody to tell it to.');

            return;
        }
        $now = $this->clock->now();
        $away = $inside['away'];
        if ($away === null || ($away['misses'] < 2 && $now->subMinutes(self::IN_A_ROW_MINUTES)->greaterThan($away['last']))) {
            $away = ['since' => self::text($now), 'last' => self::text($now), 'misses' => 0, 'rounds' => 0, 'fault' => $fault, 'told' => []];
        }
        $away['last'] = self::text($now);
        $away['misses']++;
        $isTurn = $inside['told_at'] === null || $now->subMinutes($inside['repeat'])->greaterThanOrEqualTo($inside['told_at']);
        if ($away['misses'] >= 2 && $away['rounds'] < self::MOST_ROUNDS && $isTurn) {
            $inside['told_at'] = self::text($now);
            $away['rounds']++;
            // Before the sending: a disk that is full by now must not ring every minute.
            $this->pocket->close(['away' => $away] + $inside);
            array_push($away['told'], ...$this->tell($inside, $now));
        }
        $this->pocket->close(['away' => $away] + $inside);
    }

    /** The database answers again: what was told without it goes into the book, and ServiceAlarms ends the alarm like every other one. */
    public function cameBack(): void
    {
        $inside = $this->pocket->open();
        if ($inside === null || $inside['away'] === null) {
            return;
        }
        $away = $inside['away'];
        if ($away['misses'] >= 2) {
            DB::transaction(function () use ($away, $inside): void {
                $alarm = ServiceAlarm::query()->where('service', Probes::DATABASE)->whereNull('ended_at')->first()
                    ?? ServiceAlarm::query()->create(['service' => Probes::DATABASE, 'started_at' => $away['since'], 'detail' => Str::limit($away['fault'], 300)]);
                if ($away['told'] !== []) {
                    $alarm->forceFill(['told_at' => $inside['told_at']])->save();
                    $users = DB::table('users')->whereIn('id', array_column($away['told'], 'user_id'))->pluck('id')->all();
                    foreach ($away['told'] as $one) {
                        DB::table('service_alarm_notices')->insert(['service_alarm_id' => $alarm->id, ...$one, 'user_id' => in_array($one['user_id'] ?? null, $users, true) ? $one['user_id'] : null]);
                    }
                }
            });
        }
        $this->pocket->close(['away' => null] + $inside);
    }

    /** At the end of every look that found the database well. */
    public function fill(SettingsService $settings): void
    {
        $locale = $settings->enum('lang.staff_default');
        $words = fn (string $which): string => str_replace('{brand}', BrandTheme::for(Request::create('/'))->name($locale), (string) __("admin_system.database_red.{$which}", [], $locale));
        $mails = [];
        foreach (SecurityNotices::activeAdmins() as $admin) {
            $service = $admin->email === null ? null : $this->mail->serviceFor($admin->id);
            if ($admin->email !== null && $service !== null) {
                $mails[] = ['to' => $admin->email, 'service' => $service, 'user_id' => $admin->id];
            }
        }
        $told = ServiceAlarm::query()->where('service', Probes::DATABASE)->max('told_at');
        $this->pocket->close([
            'phones' => array_map(fn (string $phone): array => ['to' => $phone, 'service' => $this->sms->serviceFor($phone) ?? 'none'], AlarmCall::phones($settings)),
            'mails' => $mails,
            'repeat' => $settings->int('monitoring.repeat_minutes'),
            'sms' => $words('sms'), 'subject' => $words('subject'), 'body' => $words('body'),
            'told_at' => is_string($told) ? self::text(CarbonImmutable::parse($told)) : null,
            'away' => null,
        ]);
    }

    /**
     * @param  Inside  $inside
     * @return list<Told>
     */
    private function tell(array $inside, CarbonImmutable $now): array
    {
        $told = [];
        $kept = fn (string $way, string $outcome, array $who): array => ['what' => AlarmNews::Red->value, 'way' => $way, 'outcome' => $outcome, 'told_at' => self::text($now), ...$who];
        foreach ($inside['phones'] as $phone) {
            $answer = $this->sms->send($phone['service'], new SmsMessage($phone['to'], $inside['sms'], (string) Str::uuid7()));
            $told[] = $kept('sms', $answer->kind === 'accepted' ? 'sent' : 'failed', ['phone_mask' => BdPhone::mask($phone['to'])]);
        }
        foreach ($inside['mails'] as $mail) {
            $answer = $this->mail->send($mail['service'], $mail['to'], MailSender::together($inside['subject'], $inside['body']), (string) Str::uuid7());
            $told[] = $kept('mail', $answer->kind === 'accepted' ? 'sent' : 'failed', ['user_id' => $mail['user_id'] ?? '']);
        }
        if (! in_array('sent', array_column($told, 'outcome'), true)) {
            Log::critical('The database does not answer, and no message about it was taken by anybody.');
        }

        return $told;
    }

    private static function text(CarbonImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }
}
