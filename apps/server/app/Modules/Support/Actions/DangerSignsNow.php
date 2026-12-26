<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions;

use App\Core\RuleSets\NoActiveRuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Core\RuleSets\RuleSetStatus;
use App\Modules\Support\Models\DangerSign;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The danger signs to ask now (plan-WP-12 decision 9, FR-BKG-11): the published list, in its order, for one person's age and
 * sex. What is not known hides nothing: without an age every age group is asked, and pregnancy is left out only for a man or a
 * boy, or for an age at which it cannot be. The caller keeps `version` and sends it back with the answer, so an answer to an
 * old list is seen.
 *
 * Null when no list is published at this moment: the page then shows the emergency numbers and lets the person go on
 * (decision 10), and the booking says so in its audit row.
 */
final class DangerSignsNow
{
    private const int CHILD_UNDER = 18;

    private const int ELDERLY_FROM = 60;

    /** Wide on purpose: a question too many costs a second, a question too few may cost a life. */
    private const array PREGNANCY_AGES = [10, 60];

    public function __construct(private readonly RuleSetService $rules) {}

    /** @return array{version: string, signs: list<array{id: string, code: string, labelBn: string, labelEn: string, action: string}>}|null */
    public function handle(?int $age, ?string $sex): ?array
    {
        $version = $this->version();
        if ($version === null) {
            return null;
        }
        $signs = DangerSign::query()->where('rule_set_id', $version)->whereIn('applies_to', self::groups($age, $sex))
            ->orderBy('sort')->orderBy('id')->get(['id', 'code', 'label_bn', 'label_en', 'action']);

        return ['version' => $version, 'signs' => array_values($signs->map(fn (DangerSign $sign): array => [
            'id' => $sign->id, 'code' => $sign->code, 'labelBn' => $sign->label_bn, 'labelEn' => $sign->label_en, 'action' => $sign->action,
        ])->all())];
    }

    /** The published version, or null when there is none at this moment. */
    public function version(): ?string
    {
        try {
            return $this->rules->active(RuleSetKind::DangerSigns)->id;
        } catch (NoActiveRuleSet) {
            return null;
        }
    }

    /**
     * What a ticked sign means on the list that the page showed (plan-WP-12 decision 7 and its exception): is it the published
     * list of now, and which of these ids are signs of exactly this list? Null for a list that was never published. The caller
     * decides what follows. Inside a transaction the list is held: it is not replaced before the answer is stored.
     *
     * @param  list<string>  $ids
     * @return array{isCurrent: bool, known: list<string>}|null
     */
    public function answered(string $version, array $ids): ?array
    {
        // Active and retired are the two states only a publish leads to (a check of the table).
        $status = Str::isUuid($version) ? DB::table('rule_sets')->where('id', $version)->where('kind', RuleSetKind::DangerSigns->value)
            ->whereIn('status', [RuleSetStatus::Active->value, RuleSetStatus::Retired->value])->sharedLock()->value('status') : null;
        if ($status === null) {
            return null;
        }
        $known = $ids === [] ? [] : DangerSign::query()->where('rule_set_id', $version)->whereIn('id', $ids)->orderBy('sort')->orderBy('id')->pluck('id')->all();

        return ['isCurrent' => $status === RuleSetStatus::Active->value, 'known' => array_values($known)];
    }

    /** Was a list ever published? A website that never had one sells no time (plan-WP-12 decision 11). */
    public function everPublished(): bool
    {
        return DB::table('rule_sets')->where('kind', RuleSetKind::DangerSigns->value)
            ->whereIn('status', [RuleSetStatus::Active->value, RuleSetStatus::Retired->value])->exists();
    }

    /** @return list<string> the values of `danger_signs.applies_to` that are asked */
    private static function groups(?int $age, ?string $sex): array
    {
        return array_keys(array_filter([
            'all' => true,
            'child' => $age === null || $age < self::CHILD_UNDER,
            'adult' => $age === null || $age >= self::CHILD_UNDER,
            'elderly' => $age === null || $age >= self::ELDERLY_FROM,
            'pregnancy' => $sex !== 'male' && ($age === null || ($age >= self::PREGNANCY_AGES[0] && $age <= self::PREGNANCY_AGES[1])),
        ]));
    }
}
