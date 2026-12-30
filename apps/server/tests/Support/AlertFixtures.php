<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\RuleSets\RuleSetKind;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Vault\Actions\Values\RecordObservations;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\ObservationType;
use App\Modules\Vault\Support\AlertNotices;
use App\Modules\Vault\Support\NewValue;
use App\Modules\Vault\Support\SavedValue;
use App\Modules\Vault\Support\ValueSource;
use App\Modules\Vault\Support\VaultProblem;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Dangerous values for tests (WP-18b). The clock starts on Friday 15 January 2027, 12:00 in Dhaka; the danger list is a small one of our own,
 * so no test hangs on the sample numbers. A value is typed through RecordObservations, as in life.
 */
final class AlertFixtures
{
    /** code => [unit, lowest safe, highest safe] */
    public const array LIMITS = [
        'glucose' => ['mmol/L', '3.0000', '20.0000'], 'potassium' => ['mmol/L', '2.5000', '6.5000'], 'sodium' => ['mmol/L', '120.0000', '160.0000'],
        'haemoglobin' => ['g/dL', '6.0000', null], 'creatinine' => ['mg/dL', null, '10.0000'], 'systolic' => ['mmHg', '80.0000', '180.0000'],
        'diastolic' => ['mmHg', null, '120.0000'], 'pulse' => ['/min', '40.0000', '130.0000'], 'temperature' => ['°F', '95.0000', '104.0000'], 'oxygen' => ['%', '90.0000', null],
    ];

    /** The clock, the texts, an SMS service that takes everything, the open switch and the danger list. */
    public static function boot(): TestClock
    {
        $clock = QueueFixtures::boot();
        FakeSmsGateway::bind();
        MessageFixtures::setting('vault.values_open', true);
        self::publish();

        return $clock;
    }

    /** A new danger list is active, without these codes. */
    public static function publish(string ...$without): string
    {
        $lines = [];
        foreach (array_diff_key(self::LIMITS, array_flip($without)) as $code => [$unit, $low, $high]) {
            $lines[] = ['code' => $code, 'unit' => $unit, 'low_critical' => $low, 'high_critical' => $high];
        }

        return RuleSetFixtures::activeSet(RuleSetKind::CriticalValues, $lines);
    }

    /** A shift that runs from 11:00 to 17:00 with one doctor who is there. @return array{0: DutyShift, 1: User} */
    public static function duty(string $name = 'Duty Doctor'): array
    {
        $doctor = RosterFixtures::doctor(['DUT'], $name);

        return [QueueFixtures::shift($doctor), RosterFixtures::login($doctor)];
    }

    /** Another doctor on this shift. */
    public static function also(DutyShift $shift, string $name = 'Second Doctor'): User
    {
        $doctor = RosterFixtures::doctor(['DUT'], $name);
        CalendarFixtures::seat($shift->id, $doctor->id);
        QueueFixtures::seats($shift, 'available', $doctor);

        return RosterFixtures::login($doctor);
    }

    public static function endShift(DutyShift $shift): void
    {
        DB::table('duty_shifts')->where('id', $shift->id)->update(['ends_at' => now()]);
    }

    public static function doctorId(User $login): string
    {
        return Doctor::query()->where('user_id', $login->id)->sole()->id;
    }

    public static function value(string $code, string $number, ?CarbonImmutable $at = null, ?string $low = null, ?string $high = null): NewValue
    {
        return new NewValue((string) ObservationType::query()->active()->where('code', $code)->value('id'), $number, $at ?? CarbonImmutable::now(), $low, $high);
    }

    /** @return list<SavedValue> */
    public static function type(User $who, Person $person, NewValue ...$values): array
    {
        app()->forgetScopedInstances();

        return app(RecordObservations::class)->handle($who, $person->id, ValueSource::Wellness, array_values($values));
    }

    /** A sugar far above the limit, typed at home. */
    public static function danger(User $who, Person $person, string $number = '30'): CriticalAlert
    {
        return self::type($who, $person, self::value('glucose', $number))[0]->alert ?? throw new \RuntimeException('no alert');
    }

    /** The code of a refusal, or null. */
    public static function refused(Closure $call): ?string
    {
        try {
            $call();
        } catch (VaultProblem $refused) {
            return "{$refused->status} {$refused->problem}";
        }

        return null;
    }

    /** @return list<string> the logins that have this notice, oldest first */
    public static function told(string $key): array
    {
        return Notification::query()->where('template_key', $key)->orderBy('created_at')->orderBy('id')->pluck('user_id')->all();
    }

    /** @return list<string> the logins that got the SMS of an escalation, oldest first */
    public static function texted(): array
    {
        return MessageLog::query()->where('template_key', AlertNotices::ESCALATED)->where('channel', 'sms')->orderBy('created_at')->orderBy('id')->pluck('user_id')->all();
    }
}
