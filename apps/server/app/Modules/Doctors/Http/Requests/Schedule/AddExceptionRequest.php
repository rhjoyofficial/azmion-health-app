<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Schedule;

use App\Core\Http\ProblemValidation;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Modules\Doctors\Enums\ExceptionKind;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * One leave, break, extra time or, from staff, blocked time (plan-WP-11 decision 32): { kind, starts_at, ends_at, note,
 * slot_minutes, modes, speciality_id, reason }. A page sends the two times as Dhaka wall clock, "YYYY-MM-DD HH:MM", an app
 * as moments, "2027-01-17T03:00:00Z" (spec/05 1.3). Only extra hours carry minutes, modes and a speciality; without one they
 * are for the main speciality. What depends on the calendar (the start is still to come, the speciality is the doctor's own
 * and active) is the Action's to check, under the lock.
 */
final class AddExceptionRequest extends FormRequest
{
    use ProblemValidation, StaffReason;

    public const int MAX_DAYS = 366;

    public const int MAX_EXTRA_HOURS = 24;

    private const string FORMATS = 'Y-m-d H:i,Y-m-d\TH:i:s\Z';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $kinds = array_map(fn (ExceptionKind $kind): string => $kind->value, ExceptionKind::cases());
        $extra = ExceptionKind::ExtraHours->value;

        return [
            'kind' => ['required', 'string', Rule::in($this->isStaff() ? $kinds : array_diff($kinds, [ExceptionKind::Blocked->value]))],
            'starts_at' => ['required', 'string', 'date_format:'.self::FORMATS],
            'ends_at' => ['required', 'string', 'date_format:'.self::FORMATS],
            'note' => ['nullable', 'string', 'max:300'],
            'slot_minutes' => ["required_if:kind,{$extra}", "prohibited_unless:kind,{$extra}", 'nullable', 'integer',
                'between:'.WeeklyPlanRequest::MIN_MINUTES.','.WeeklyPlanRequest::MAX_MINUTES, 'multiple_of:5'],
            'modes' => ["required_if:kind,{$extra}", "prohibited_unless:kind,{$extra}", 'nullable', 'array', 'list', 'min:1', 'max:2'],
            'modes.*' => ['required', 'string', 'distinct', Rule::in(['video', 'audio'])],
            'speciality_id' => ["prohibited_unless:kind,{$extra}", 'nullable', 'string', 'uuid'],
            ...$this->reasonRules(),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'kind' => Words::get('schedule.field.kind'),
            'starts_at' => Words::get('schedule.field.starts_at'),
            'ends_at' => Words::get('schedule.field.ends_at'),
            'note' => Words::get('schedule.field.note'),
            'slot_minutes' => Words::get('schedule.field.minutes'),
            'modes' => Words::get('schedule.field.modes'),
            'speciality_id' => Words::get('schedule.field.speciality'),
            'reason' => Words::get('schedule.field.reason'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $values = $this->values();
            $isExtra = $values['kind'] === ExceptionKind::ExtraHours;
            $minutes = (int) $values['starts_at']->diffInMinutes($values['ends_at']);
            // To the second, as the table asks it: an app may send seconds.
            $longest = $isExtra ? $values['starts_at']->addHours(self::MAX_EXTRA_HOURS) : $values['starts_at']->addDays(self::MAX_DAYS);
            $isTooLong = $values['ends_at'] > $longest;
            $problem = match (true) {
                $minutes <= 0 => Words::get('schedule.error.end_before_start'),
                ! $isExtra && $isTooLong => Words::get('schedule.error.too_long', ['n' => self::MAX_DAYS]),
                $isExtra && $isTooLong => Words::get('schedule.error.extra_too_long', ['n' => self::MAX_EXTRA_HOURS]),
                $isExtra && ($values['starts_at']->getTimestamp() % 300 !== 0 || $values['ends_at']->getTimestamp() % 300 !== 0) => Words::get('schedule.error.five_minutes', ['n' => 5, 'time' => '9:05 am']),
                $isExtra && $minutes % (int) $values['slot_minutes'] !== 0 => Words::get('schedule.error.whole_consults', ['n' => (int) $values['slot_minutes']]),
                default => null,
            };
            if ($problem !== null) {
                $validator->errors()->add('ends_at', $problem);
            }
        }];
    }

    /** @return array{kind: ExceptionKind, starts_at: CarbonImmutable, ends_at: CarbonImmutable, note: string|null, slot_minutes: int|null, modes: list<string>|null, speciality_id: string|null} */
    public function values(): array
    {
        $kind = ExceptionKind::from((string) $this->input('kind'));
        $isExtra = $kind === ExceptionKind::ExtraHours;
        $note = trim((string) $this->input('note'));
        $speciality = (string) $this->input('speciality_id');
        /** @var list<string> $modes */
        $modes = $isExtra ? $this->input('modes', []) : [];

        return [
            'kind' => $kind,
            'starts_at' => self::moment((string) $this->input('starts_at')),
            'ends_at' => self::moment((string) $this->input('ends_at')),
            'note' => $note === '' ? null : $note,
            'slot_minutes' => $isExtra ? (int) $this->input('slot_minutes') : null,
            'modes' => $isExtra ? $modes : null,
            'speciality_id' => $isExtra && $speciality !== '' ? strtolower($speciality) : null,
        ];
    }

    private static function moment(string $sent): CarbonImmutable
    {
        return str_ends_with($sent, 'Z') ? CarbonImmutable::parse($sent)->utc() : DhakaTime::fromDhaka($sent);
    }
}
