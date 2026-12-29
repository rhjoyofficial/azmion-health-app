<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\NoActiveRuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingsService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Is this website ready for signatures (plan-WP-17 decision 8)? On a real website every point must be true AND `rx.signing_enabled` must
 * say yes: neither opens the lock alone. A practice machine needs only a key for the seal.
 */
final class SigningReady
{
    /** 17b, the paper with its QR page and the patient's side: without it a signature reaches nobody. Set by that package. */
    public const bool PATIENT_SIDE_BUILT = false;

    public function __construct(private readonly SettingsService $settings, private readonly RuleSetService $rules, private readonly SealKeys $keys) {}

    public function isOpen(): bool
    {
        return $this->missing() === [];
    }

    /** @return list<'switched_off'|'sample_medicines'|'rules_not_real'|'no_names_of_the_law'|'open_questions'|'no_seal_key'|'patient_side_missing'> */
    public function missing(): array
    {
        $noKey = $this->keys->current() === null;
        if ($this->settings->bool('system.sample_mode')) {
            return $noKey ? ['no_seal_key'] : [];
        }

        return array_values(array_filter([
            $this->settings->bool('rx.signing_enabled') ? null : 'switched_off',
            $this->isListReal() ? null : 'sample_medicines',
            $this->areRulesReal() ? null : 'rules_not_real',
            DB::table('ingredients')->where('never_remote', true)->where('law_group', 'narcotic_or_psychotropic')->where('is_sample', false)->exists() ? null : 'no_names_of_the_law',
            $this->hasOpenQuestions() ? 'open_questions' : null,
            $noKey ? 'no_seal_key' : null,
            self::isPatientSideBuilt() ? null : 'patient_side_missing',
        ]));
    }

    private static function isPatientSideBuilt(): bool
    {
        return self::PATIENT_SIDE_BUILT;
    }

    private function isListReal(): bool
    {
        return DB::table('medicines')->where('is_active', true)->exists() && DB::table('medicines')->where('is_active', true)->where('is_sample', true)->doesntExist();
    }

    /** Published by somebody else than the one who made them. */
    private function areRulesReal(): bool
    {
        try {
            $set = RuleSet::query()->findOrFail($this->rules->active(RuleSetKind::MedicineRules)->id);
        } catch (NoActiveRuleSet) {
            return false;
        }

        return ! $set->sample_mode && $set->published_by !== null && $set->created_by !== $set->published_by
            && ! DB::scalar('SELECT users_same_person(?, ?)', [$set->created_by, $set->published_by]);
    }

    /** A question about a content of an active medicine, or about a new name: until it is answered nobody knows what the list says. */
    private function hasOpenQuestions(): bool
    {
        return DB::table('ingredient_decisions as d')->whereNull('d.answer')->where(fn (Builder $about) => $about->whereNull('d.ingredient_id')
            ->orWhereExists(fn (Builder $used) => $used->selectRaw('1')->from('medicine_ingredients as x')->join('medicines as m', 'm.id', '=', 'x.medicine_id')
                ->whereColumn('x.ingredient_id', 'd.ingredient_id')->where('m.is_active', true)))->exists();
    }
}
