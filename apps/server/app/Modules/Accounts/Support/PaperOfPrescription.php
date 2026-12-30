<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A signed prescription lies in the health records as well, and there is one place for "hidden": the prescription (plan-WP-17 decision 36).
 * Whoever asks or writes a rule about such a paper of the records is sent to its prescription here, so the paper of the next version is
 * hidden from its first second, and nothing is ever copied.
 */
final class PaperOfPrescription
{
    /** @return array{0: HiddenItemType, 1: string} what a rule about this item is written for */
    public static function ruleFor(string $personId, HiddenItemType $type, string $itemId): array
    {
        $prescriptionId = $type === HiddenItemType::VaultItem
            ? self::papers()->where('paper.person_id', $personId)->where('paper.id', $itemId)->value('version.prescription_id') : null;

        return is_string($prescriptionId) ? [HiddenItemType::Prescription, $prescriptionId] : [$type, $itemId];
    }

    /**
     * @param  list<string>  $itemIds  of `vault_items`
     * @return array<string, string> the prescription of each one that is the paper of a prescription
     */
    public static function prescriptionsOf(array $itemIds): array
    {
        $found = [];
        foreach (self::papers()->whereIn('paper.id', $itemIds)->get(['paper.id', 'version.prescription_id']) as $row) {
            $found[(string) $row->id] = (string) $row->prescription_id;
        }

        return $found;
    }

    /** The papers of this person whose prescription has a rule; the caller says from whom, on `rule`. */
    public static function withRule(string $personId): Builder
    {
        return self::papers()->join('privacy_rules as rule', fn ($join) => $join->on('rule.item_id', '=', 'version.prescription_id')->on('rule.person_id', '=', 'paper.person_id'))
            ->where('rule.item_type', HiddenItemType::Prescription->value)->where('paper.person_id', $personId);
    }

    /** The inside of an EXISTS on a query of `vault_items`: the rules of the prescription behind a row. The caller says from whom, on `rule`. */
    public static function rulesOfRow(Builder $rule): Builder
    {
        return $rule->selectRaw('1')->from('prescription_versions as version')
            ->join('privacy_rules as rule', 'rule.item_id', '=', 'version.prescription_id')
            ->whereColumn('version.id', 'vault_items.prescription_version_id')->whereColumn('rule.person_id', 'vault_items.person_id')
            ->where('rule.item_type', HiddenItemType::Prescription->value);
    }

    private static function papers(): Builder
    {
        return DB::table('vault_items as paper')->join('prescription_versions as version', 'version.id', '=', 'paper.prescription_version_id');
    }
}
