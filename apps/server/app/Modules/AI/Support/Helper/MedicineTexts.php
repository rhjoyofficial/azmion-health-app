<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Core\RuleSets\NoActiveRuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\MedicineExplanation;
use App\Modules\Prescriptions\Reads\OwnMedicines;
use App\Modules\Support\Support\DangerWords;

/**
 * What the own medicines are for (FR-AIP-04, plan-WP-21 decision 11): approved texts for each content, and only for a medicine on an own
 * prescription that counts now. One content without a text, and none is shown: half of an answer would look like the whole.
 */
final readonly class MedicineTexts
{
    public const string SWITCH = 'helper.medicine_explainer';

    public function __construct(private OwnMedicines $medicines, private RuleSetService $rules, private SettingsService $settings) {}

    public function isOn(): bool
    {
        return $this->settings->fresh(self::SWITCH) === true;
    }

    /** @return array{id: string, name: string, contents: list<array{id: string, name: string}>}|null */
    public function pressed(User $user, AiChatSession $talk, string $itemId): ?array
    {
        return $this->medicines->open($user, $talk->person_id, $itemId);
    }

    /**
     * @param  list<array{id: string, name: string}>  $contents
     * @return list<MedicineExplanation>|null null: not for every content, or the doctor typed the name and nobody knows its contents
     */
    public function of(array $contents): ?array
    {
        try {
            $version = $this->rules->active(RuleSetKind::MedicineExplanations)->id;
        } catch (NoActiveRuleSet) {
            return null;
        }
        $texts = MedicineExplanation::query()->where('rule_set_id', $version)->whereIn('ingredient_id', array_column($contents, 'id'))->get()->keyBy('ingredient_id');
        $all = [];
        foreach ($contents as $content) {
            $text = $texts->get($content['id']);
            if ($text === null) {
                return null;
            }
            $all[] = $text;
        }

        return $all === [] ? null : $all;
    }

    /**
     * The own medicine a question names. Its button is the answer: a name that is typed opens nothing else.
     *
     * @return string|null the id of its line on the prescription
     */
    public function namedIn(User $user, AiChatSession $talk, string $text): ?string
    {
        if (! $this->isOn()) {
            return null;
        }
        $text = ' '.DangerWords::plain($text).' ';
        foreach ($this->medicines->all($user, $talk->person_id) as $medicine) {
            foreach ([$medicine['name'], ...array_column($medicine['contents'], 'name')] as $name) {
                if (DangerWords::plain($name) !== '' && str_contains($text, DangerWords::phrase($name).' ')) {
                    return $medicine['id'];
                }
            }
        }

        return null;
    }
}
