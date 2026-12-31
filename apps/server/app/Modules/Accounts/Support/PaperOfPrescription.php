<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * A signed prescription lies in the health records as well, and there is one place for "hidden": the prescription (plan-WP-17 decision 36).
 * Whoever asks or writes a rule about such a paper of the records is sent to its prescription here, so the paper of the next version is
 * hidden from its first second, and nothing is ever copied. A hidden consult hides its prescriptions, and so their papers, the same way
 * (decision of 31 Dec 2026): the rule stands at the consult alone, and showing the consult again shows them again.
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
     * What else hides these items than a rule of their own: for the paper of a prescription its prescription and the consult that wrote it,
     * for a prescription its consult.
     *
     * @param  list<string>  $itemIds
     * @return array<string, array<string, string>> item id => the type and the id of the others whose rule hides it
     */
    public static function hiddenWith(HiddenItemType $type, array $itemIds): array
    {
        $rows = match (true) {
            $itemIds === [] => [],
            $type === HiddenItemType::VaultItem => self::papers()->whereIn('paper.id', $itemIds)->get(['paper.id', 'version.prescription_id as with_prescription', 'rx.consult_id as with_consult']),
            $type === HiddenItemType::Prescription => DB::table('prescriptions as rx')->whereIn('rx.id', $itemIds)->get(['rx.id', 'rx.id as with_prescription', 'rx.consult_id as with_consult']),
            default => [],
        };
        $found = [];
        foreach ($rows as $row) {
            $found[(string) $row->id] = [HiddenItemType::Prescription->value => (string) $row->with_prescription, HiddenItemType::Consult->value => (string) $row->with_consult];
        }

        return $found;
    }

    /** The prescription behind a paper of the records, or null when the paper is none. */
    public static function prescriptionOf(string $vaultItemId): ?string
    {
        return self::hiddenWith(HiddenItemType::VaultItem, [$vaultItemId])[$vaultItemId][HiddenItemType::Prescription->value] ?? null;
    }

    /** The papers of this person whose prescription, or the consult that wrote it, has a rule; the caller says from whom, on `rule`. */
    public static function withRule(string $personId): Builder
    {
        return self::papers()->join('privacy_rules as rule', static fn (JoinClause $join) => self::hides($join)->on('rule.person_id', '=', 'paper.person_id'))
            ->where('paper.person_id', $personId);
    }

    /** The prescriptions of this person whose consult has a rule; the caller says from whom, on `rule`. */
    public static function ofHiddenConsults(string $personId): Builder
    {
        return DB::table('prescriptions as rx')->join('privacy_rules as rule', 'rule.item_id', '=', 'rx.consult_id')
            ->whereColumn('rule.person_id', 'rx.person_id')->where('rule.item_type', HiddenItemType::Consult->value)->where('rx.person_id', $personId);
    }

    /** The inside of an EXISTS on a query of `vault_items`: the rules of the prescription behind a row and of its consult. The caller says from whom, on `rule`. */
    public static function rulesOfRow(Builder $rule): Builder
    {
        return $rule->selectRaw('1')->from('prescription_versions as version')->join('prescriptions as rx', 'rx.id', '=', 'version.prescription_id')
            ->join('privacy_rules as rule', static fn (JoinClause $join) => self::hides($join))
            ->whereColumn('version.id', 'vault_items.prescription_version_id')->whereColumn('rule.person_id', 'vault_items.person_id');
    }

    /** The inside of an EXISTS on a query of `prescriptions`: the rules of the consult of a row. The caller says from whom, on `rule`. */
    public static function rulesOfConsult(Builder $rule): Builder
    {
        return $rule->selectRaw('1')->from('privacy_rules as rule')->whereColumn('rule.person_id', 'prescriptions.person_id')
            ->where('rule.item_type', HiddenItemType::Consult->value)->whereColumn('rule.item_id', 'prescriptions.consult_id');
    }

    private static function hides(JoinClause $rule): JoinClause
    {
        return $rule->on(static fn (JoinClause $of) => $of
            ->on(static fn (JoinClause $own) => $own->on('rule.item_id', '=', 'rx.id')->where('rule.item_type', HiddenItemType::Prescription->value))
            ->orOn(static fn (JoinClause $consult) => $consult->on('rule.item_id', '=', 'rx.consult_id')->where('rule.item_type', HiddenItemType::Consult->value)));
    }

    private static function papers(): Builder
    {
        return DB::table('vault_items as paper')->join('prescription_versions as version', 'version.id', '=', 'paper.prescription_version_id')
            ->join('prescriptions as rx', 'rx.id', '=', 'version.prescription_id');
    }
}
