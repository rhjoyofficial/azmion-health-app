<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Values;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonFacts;
use App\Modules\Vault\Actions\Alerts\RaiseCriticalAlert;
use App\Modules\Vault\Models\CriticalValueRule;
use App\Modules\Vault\Models\Observation;
use App\Modules\Vault\Models\ObservationType;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\DangerAnswer;
use App\Modules\Vault\Support\DangerCheck;
use App\Modules\Vault\Support\ExactNumber;
use App\Modules\Vault\Support\NewValue;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\SavedValue;
use App\Modules\Vault\Support\ValueSource;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultProblem;
use App\Modules\Vault\Support\VaultRight;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Saves the numbers somebody typed, one to ten, all or none (plan-WP-18 decisions 25 to 28). Each is held against the danger list in the
 * same transaction: a dangerous value and its alert commit together or not at all.
 */
final class RecordObservations
{
    public const int MAX = 10;

    /** The clock of a phone may run ahead by so much. */
    private const int AHEAD_MINUTES = 5;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly PersonRow $people,
        private readonly VaultAccess $access,
        private readonly PersonFacts $facts,
        private readonly DangerCheck $danger,
        private readonly RaiseCriticalAlert $raise,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  list<NewValue>  $values
     * @param  string|null  $vaultItemId  the report the numbers stand in; needed for that source, and only for that one
     * @param  bool  $isPressureRight  asked about a lower pressure that is not below the upper one, the reader said that it is right
     * @return list<SavedValue> in the order they were given
     */
    public function handle(User $actor, string $personId, ValueSource $source, array $values, ?string $vaultItemId = null, bool $isPressureRight = false): array
    {
        if ($values === [] || count($values) > self::MAX || ($source === ValueSource::Report) === ($vaultItemId === null)) {
            throw new LogicException('one to ten values, and a report with its paper');
        }
        if (! $this->settings->bool('vault.values_open')) {
            throw new VaultProblem('values_not_open', 409);
        }
        try {
            return DB::transaction(fn (): array => $this->save($actor, $personId, $source, $values, $vaultItemId, $isPressureRight, isListNew: false), 3);
        } catch (QueryException $refused) {
            // The danger list was replaced between the check and the alert: once more, against the new one.
            if (! str_contains($refused->getMessage(), 'critical_alerts_rule_active_guard')) {
                throw $refused;
            }
        }

        return DB::transaction(fn (): array => $this->save($actor, $personId, $source, $values, $vaultItemId, $isPressureRight, isListNew: true), 3);
    }

    /**
     * @param  list<NewValue>  $values
     * @return list<SavedValue>
     */
    private function save(User $actor, string $personId, ValueSource $source, array $values, ?string $vaultItemId, bool $isPressureRight, bool $isListNew): array
    {
        $this->people->lock($personId);
        $this->access->authorize($actor, $personId, $source->right());
        $birthDate = $this->facts->birthDate($personId) ?? throw new NotFoundHttpException;
        if ($vaultItemId !== null) {
            $this->paper($actor, $personId, $vaultItemId);
        }
        $types = ObservationType::query()->active()->whereIn('id', array_filter(array_column($values, 'typeId'), Str::isUuid(...)))->get()->keyBy('id');
        $limits = $this->danger->limitsOf(array_values($types->pluck('code')->all()), $isListNew);

        $checked = [];
        foreach ($values as $index => $value) {
            $type = $types->get(strtolower($value->typeId));
            if ($type === null || ! $source->takes($type->value_group)) {
                throw new VaultProblem('value_type_unknown', field: "values.{$index}.type");
            }
            $checked[] = [$type, $this->danger->lineFor($type, $limits, "values.{$index}.number"), $this->number($type, $value, $index), $this->moment($value, $birthDate, $index)];
        }
        if (! $isPressureRight) {
            $this->askAboutPressure($checked);
        }

        $saved = [];
        foreach ($values as $index => $value) {
            [$type, $line, $number, $at] = $checked[$index];
            $saved[] = $this->write($actor, $personId, $source, $value, $vaultItemId, $type, $line, $number, $at, $birthDate);
        }

        return $saved;
    }

    private function write(User $actor, string $personId, ValueSource $source, NewValue $value, ?string $vaultItemId, ObservationType $type, ?CriticalValueRule $line, ExactNumber $number, CarbonImmutable $at, CarbonImmutable $birthDate): SavedValue
    {
        $answer = $this->danger->answer($type, $line, $number, $at, $birthDate);
        $isDangerous = $line !== null && $answer !== DangerAnswer::AgeNotCovered && DangerCheck::isDangerous($line, $number);
        $tells = $isDangerous && $answer === DangerAnswer::Checked;
        if ($tells && $source === ValueSource::Wellness && ! $this->settings->bool('alerts.wellness_values_alert')) {
            [$answer, $tells] = [DangerAnswer::NotSent, false];
        }
        $row = Observation::query()->create([
            'person_id' => $personId, 'code' => $type->code, 'label' => $type->label('en'), 'unit' => $type->unit, 'value_num' => $number->text,
            'ref_low' => $value->refLow, 'ref_high' => $value->refHigh, 'source' => $source->value, 'vault_item_id' => $vaultItemId,
            'observed_at' => $at, 'entered_by' => $actor->id, 'is_critical' => $isDangerous, 'danger_check' => $answer->value,
        ]);
        $this->audit->audit('vault.value.recorded', $row, after: ['source_type' => $source->value]);

        return new SavedValue($row, $tells ? $this->raise->handle($row, $line) : null);
    }

    private function paper(User $actor, string $personId, string $vaultItemId): void
    {
        $paper = Str::isUuid($vaultItemId) ? VaultItem::query()->where('person_id', $personId)->find($vaultItemId) : null;
        if ($paper === null) {
            throw new NotFoundHttpException;
        }
        $this->access->authorizeItem($actor, $paper, VaultRight::ConfirmValue);
    }

    /**
     * The two numbers of one measurement typed into each other's box: a question, never a swap. What the reader says is right is saved as
     * it was typed and held against the danger list like every other number.
     *
     * @param  list<array{ObservationType, ?CriticalValueRule, ExactNumber, CarbonImmutable}>  $checked
     */
    private function askAboutPressure(array $checked): void
    {
        foreach ($checked as [$upper, , $upperNumber, $upperAt]) {
            foreach ($checked as [$lower, , $lowerNumber, $lowerAt]) {
                if ($upper->code === 'systolic' && $lower->code === 'diastolic' && $upperAt->equalTo($lowerAt) && ! $upperNumber->isOutside(null, $lowerNumber->text)) {
                    throw new VaultProblem('pressure_mixed_up', field: 'pressure');
                }
            }
        }
    }

    /** The most extreme true numbers are the ones a limit refuses: the words of the refusal say what to do (decision 26). */
    private function number(ObservationType $type, NewValue $value, int $index): ExactNumber
    {
        $number = ExactNumber::of($value->number);
        if ($number === null || $number->isOutside($type->plausible_min, $type->plausible_max)) {
            throw new VaultProblem('not_plausible', field: "values.{$index}.number", values: [
                'min' => ExactNumber::plain((string) $type->plausible_min), 'max' => ExactNumber::plain((string) $type->plausible_max), 'unit' => $type->unit,
            ]);
        }
        [$low, $high] = [ExactNumber::of($value->refLow), ExactNumber::of($value->refHigh)];
        if (($value->refLow !== null && $low === null) || ($value->refHigh !== null && $high === null) || $low?->isOutside(null, $value->refHigh)) {
            throw new VaultProblem('range_wrong', field: "values.{$index}.range");
        }

        return $number;
    }

    private function moment(NewValue $value, CarbonImmutable $birthDate, int $index): CarbonImmutable
    {
        $now = $this->clock->now();
        if ($value->observedAt > $now->addMinutes(self::AHEAD_MINUTES)) {
            throw new VaultProblem('observed_in_future', field: "values.{$index}.observed_at");
        }
        if ($value->observedAt->setTimezone('Asia/Dhaka')->format('Y-m-d') < $birthDate->format('Y-m-d')) {
            throw new VaultProblem('observed_before_birth', field: "values.{$index}.observed_at");
        }

        return $value->observedAt > $now ? $now : $value->observedAt;
    }
}
