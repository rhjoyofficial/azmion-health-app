<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Prescriptions\Enums\DoseUnit;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Prescriptions\Support\DoseLine;
use App\Modules\Prescriptions\Support\FactsAsked;
use App\Modules\Prescriptions\Support\Patient;
use App\Modules\Prescriptions\Support\SafetyFacts;
use App\Modules\Prescriptions\Support\WritingRules;
use Illuminate\Support\Collection;

/**
 * A medicine that was named in a call and that nobody has written yet (plan-WP-20 decision 18): which one of our list it is, and what the
 * checker says of it. The same checks as for a draft (CheckPrescription), but a rule that hangs on the dose or the days only warns: they
 * are not written yet. It writes nothing, and what the doctor takes is checked again as if it was typed.
 *
 * @phpstan-type Heard array{name: string, strength: string|null, days: int|null}
 * @phpstan-type HeardFound array{state: 'found'|'several'|'unknown', medicineId: string|null, name: string|null, isForbidden: bool, says: list<array{bn: string, en: string}>}
 */
final class CheckHeard
{
    /** Strengths and forms of one brand. */
    private const int MOST = 20;

    public function __construct(
        private readonly CaseReader $reader,
        private readonly NeverRemoteCheck $never,
        private readonly RuleCheck $rules,
        private readonly AllergyCheck $allergies,
        private readonly PairCheck $pairs,
        private readonly RuleSetService $sets,
        private readonly ConsultStates $consults,
        private readonly WritingRules $writing,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array<int, Heard>  $heard
     * @return array<int, HeardFound> under the same keys
     */
    public function of(string $consultId, array $heard): array
    {
        $found = $asWritten = $anyDose = [];
        foreach ($heard as $key => $one) {
            [$medicines, $isOne] = $this->named($one);
            $medicine = $medicines->first();
            $found[$key] = [
                'state' => $medicine === null ? 'unknown' : ($isOne ? 'found' : 'several'), 'medicineId' => $isOne ? $medicine?->id : null,
                'name' => $medicine === null ? null : mb_strtoupper($medicine->brand_name), 'isForbidden' => false, 'says' => [],
            ];
            // Of several that hold different things nobody can say yet which one is meant: the check waits for the choice of the doctor.
            if ($medicine !== null && $medicines->unique(self::contentKey(...))->count() === 1) {
                $asWritten[] = self::line((string) $key, $medicine, new DoseLine(ScheduleKind::Marks, DoseUnit::Tablet, days: $one['days']));
                $anyDose[] = self::line((string) $key, $medicine, new DoseLine(ScheduleKind::Weekly, DoseUnit::Tablet, days: 1));
            }
        }
        foreach ($asWritten === [] ? [] : $this->findings($consultId, $asWritten, $anyDose) as [$finding, $isForbidden]) {
            $key = (int) $finding->itemId;
            $found[$key]['isForbidden'] = $found[$key]['isForbidden'] || $isForbidden;
            $found[$key]['says'][] = ['bn' => $finding->textBn, 'en' => $finding->textEn];
        }

        return $found;
    }

    /** Is a pregnancy asked for this patient at all? */
    public function asksPregnancy(string $personId): bool
    {
        $person = Patient::get($personId);

        return FactsAsked::for(CaseReader::age($person, DhakaTime::date($this->clock->now())), null, $person->sex, $this->settings)->pregnancy;
    }

    /**
     * What is loud enough to be said, the forbidden first.
     *
     * @param  list<CheckedLine>  $asWritten
     * @param  list<CheckedLine>  $anyDose
     * @return list<array{Finding, bool}>
     */
    private function findings(string $consultId, array $asWritten, array $anyDose): array
    {
        $consult = $this->consults->get($consultId);
        $living = $this->writing->living($consultId);
        $facts = SafetyFacts::fromJson($living === null ? null : $this->writing->draftOf($living)?->safety_facts_enc);
        $set = $this->sets->active(RuleSetKind::MedicineRules);
        $case = $this->reader->ofLines($asWritten, $consult, $facts, $set->id, $living?->id);
        $firm = $this->reader->ofLines($anyDose, $consult, $facts, $set->id, $living?->id);
        $stops = [];
        foreach ([...$this->never->findings($firm), ...$this->rules->findings($firm)] as $finding) {
            if ($finding->level === Level::Stop) {
                $stops[$finding->key()] = $finding;
            }
        }
        $found = array_map(static fn (Finding $one): array => [$one, true], array_values($stops));
        foreach ([...$this->rules->findings($case), ...$this->allergies->findings($case), ...$this->pairs->findings($case)] as $finding) {
            if ($finding->level !== Level::Quiet && $finding->itemId !== null && ! isset($stops[$finding->key()])) {
                $found[] = [$finding, false];
            }
        }

        return $found;
    }

    /**
     * Exactly this name on the active list, and whether that says which medicine it is: one strength, or the one that was said. When another
     * strength was said than the list has, the name is known and the medicine is not.
     *
     * @param  Heard  $heard
     * @return array{Collection<int, Medicine>, bool}
     */
    private function named(array $heard): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $heard['name']));
        $all = Medicine::query()->with('ingredients')->where('is_active', true)->whereNotNull('contents_closed_at')
            ->where('brand_name', 'ilike', addcslashes($name, '\\%_'))->orderBy('strength')->orderBy('id')->limit(self::MOST)->get();
        if ($heard['strength'] === null) {
            return [$all, $all->count() === 1];
        }
        $plain = static fn (?string $strength): string => mb_strtolower((string) preg_replace('/\s+/u', '', (string) $strength));
        $said = $all->filter(static fn (Medicine $one): bool => $plain($one->strength) === $plain($heard['strength']))->values();

        return $said->isEmpty() ? [$all, false] : [$said, $said->count() === 1];
    }

    private static function contentKey(Medicine $medicine): string
    {
        return $medicine->ingredients->pluck('id')->sort()->implode(',');
    }

    private static function line(string $key, Medicine $medicine, DoseLine $dose): CheckedLine
    {
        return new CheckedLine($key, mb_strtoupper($medicine->brand_name), array_values($medicine->ingredients->sortBy('name')
            ->map(static fn (Ingredient $one): Content => new Content($one->id, $one->name, $one->never_remote))->all()), $dose, $medicine->id);
    }
}
