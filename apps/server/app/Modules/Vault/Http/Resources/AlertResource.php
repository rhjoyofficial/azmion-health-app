<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Resources;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Support\Actions\EmergencyHelp;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Support\AlertOutcome;
use App\Modules\Vault\Support\AlertPhone;
use App\Modules\Vault\Support\DutyAlert;
use App\Modules\Vault\Support\ExactNumber;
use App\Modules\Vault\Support\PatientAlert;
use App\Modules\Vault\Support\ShownValue;
use Carbon\CarbonImmutable;
use LogicException;

/** Alerts for the pages and the apps: the row and the detail of a doctor on duty, and the page of the patient's side. */
final readonly class AlertResource
{
    public function __construct(private SettingsService $settings, private Clock $clock, private EmergencyHelp $help) {}

    /**
     * No name, no number and no unit: whoever looks over a shoulder learns nothing of a person.
     *
     * @param  list<CriticalAlert>  $alerts
     * @return list<array{id: string, name_bn: string, name_en: string, raised_at: string, state: string, seconds_left: int|null, is_nobody_told: bool}>
     */
    public function rows(array $alerts): array
    {
        $shown = ShownValue::of(array_map(fn (CriticalAlert $alert): Observation => $alert->observation ?? throw new LogicException('an alert without its value'), $alerts));

        return array_map(fn (CriticalAlert $alert, ShownValue $value): array => [
            'id' => $alert->id,
            'name_bn' => $value->name['bn'],
            'name_en' => $value->name['en'],
            'raised_at' => $alert->raised_at->toIso8601String(),
            'state' => self::state($alert),
            'seconds_left' => $this->secondsLeft($alert),
            'is_nobody_told' => $alert->nobody_told_at !== null,
        ], $alerts, $shown);
    }

    public static function state(CriticalAlert $alert): string
    {
        return match (true) {
            ! AlertOutcome::isOpen($alert) => 'closed',
            $alert->outcome !== null => 'not_reached',
            $alert->acknowledged_at === null => $alert->escalated_at === null ? 'waiting' : 'escalated',
            default => $alert->escalated_at === null ? 'taken' : 'taken_late',
        };
    }

    /** Until the alert is escalated; null when it is, or is finished. */
    private function secondsLeft(CriticalAlert $alert): ?int
    {
        if ($alert->escalated_at !== null || ! AlertOutcome::isOpen($alert)) {
            return null;
        }
        $at = $alert->acknowledged_at === null
            ? $alert->raised_at->addMinutes($this->settings->int('alerts.critical_ack_minutes'))
            : $alert->acknowledged_at->addMinutes($this->settings->int('alerts.critical_outcome_minutes'));

        return max(0, (int) ceil($this->clock->now()->diffInMilliseconds($at) / 1000));
    }

    /** @return array<string, mixed> */
    public function detail(DutyAlert $shown): array
    {
        $alert = $shown->alert;

        return [
            'id' => $alert->id,
            'state' => self::state($alert),
            'seconds_left' => $this->secondsLeft($alert),
            'raised_at' => $alert->raised_at->toIso8601String(),
            'escalated_at' => $alert->escalated_at?->toIso8601String(),
            'escalation' => $alert->escalation,
            'is_nobody_told' => $alert->nobody_told_at !== null,
            'person' => ['name' => $shown->person?->name, 'age' => $shown->age, 'sex' => $shown->person?->sex],
            'value' => ObservationResource::duty($shown->value),
            'latest' => $shown->latest === null ? null : ObservationResource::duty($shown->latest),
            'limits' => [
                'low' => $shown->rule->low_critical === null ? null : ExactNumber::plain($shown->rule->low_critical),
                'high' => $shown->rule->high_critical === null ? null : ExactNumber::plain($shown->rule->high_critical),
            ],
            'taken' => $alert->acknowledged_at === null ? null : ['at' => $alert->acknowledged_at->toIso8601String(), 'by' => $shown->doctors[$alert->acknowledged_by ?? ''] ?? null],
            'holder' => $alert->assigned_doctor_id === null ? null : [
                // Only the take-over names a doctor by the id.
                'id' => $shown->mayTakeOver ? $alert->assigned_doctor_id : null, 'name' => $shown->doctors[$alert->assigned_doctor_id] ?? null, 'is_you' => $shown->isMine],
            'outcomes' => self::outcomes($shown),
            'may_acknowledge' => $shown->mayTake,
            'may_take_over' => $shown->mayTakeOver,
            'may_write_outcome' => $shown->mayWriteOutcome,
            'may_see_number' => $shown->isMine,
        ];
    }

    /** @return list<array{outcome: string, note: string|null, at: string, by: string|null}> oldest first, the last one is the one that counts */
    private static function outcomes(DutyAlert $shown): array
    {
        $alert = $shown->alert;
        $rows = array_map(fn (array $row): array => [
            'outcome' => $row['outcome'], 'note' => $row['note'], 'at' => CarbonImmutable::parse($row['at'])->toIso8601String(), 'by' => $shown->writers[$row['by']] ?? null,
        ], $alert->earlier_outcomes_enc ?? []);
        if ($alert->outcome !== null && $alert->outcome_at !== null) {
            $rows[] = ['outcome' => $alert->outcome, 'note' => $alert->outcome_note_enc, 'at' => $alert->outcome_at->toIso8601String(), 'by' => $shown->writers[$alert->outcome_by ?? ''] ?? null];
        }

        return array_values($rows);
    }

    /** @return array{number: string|null, whose: string|null, is_own: bool} */
    public static function phone(AlertPhone $phone): array
    {
        return ['number' => $phone->number, 'whose' => $phone->whose, 'is_own' => $phone->isOwn];
    }

    /** @return array<string, mixed> */
    public function patient(PatientAlert $shown): array
    {
        return [
            // Once a doctor has answered, the words of the danger are over.
            'message' => $shown->isAnswered() ? null : (app()->getLocale() === 'en' ? $shown->rule->message_en : $shown->rule->message_bn),
            'isAnswered' => $shown->isAnswered(),
            'answeredAt' => $shown->isAnswered() ? $shown->alert->outcome_at?->toIso8601String() : null,
            'value' => ObservationResource::row($shown->value),
            'help' => $this->help->handle($shown->upazilaId),
        ];
    }
}
