<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\PrivacyRule;
use Illuminate\Database\Query\Builder;

/** The hidden items of a person as the sharing page lists them (plan-WP-08 decision 18), in two queries whatever their number. */
final class HiddenItemLists
{
    public function __construct(private readonly PatientDisplayNames $names) {}

    /** @return list<array{ruleId: string, itemType: string, itemId: string, hiddenFrom: array{id: string, name: string}|null, hiddenAt: string, unhideUrl: string}> the newest first */
    public function of(string $personId): array
    {
        return $this->rows(array_values(PrivacyRule::query()->where('person_id', $personId)->whereNotExists(self::deletedPaper(...))->orderByDesc('created_at')->orderByDesc('id')->get()->all()));
    }

    /** A paper that was deleted before ForgetHiddenItem was there: its line would lead nowhere. */
    private static function deletedPaper(Builder $paper): void
    {
        $paper->selectRaw('1')->from('vault_items')->whereColumn('vault_items.id', 'privacy_rules.item_id')
            ->where('privacy_rules.item_type', HiddenItemType::VaultItem->value)->where('vault_items.status', 'deleted');
    }

    /**
     * @param  list<PrivacyRule>  $rules
     * @return list<array{ruleId: string, itemType: string, itemId: string, hiddenFrom: array{id: string, name: string}|null, hiddenAt: string, unhideUrl: string}>
     */
    public function rows(array $rules): array
    {
        $users = array_filter(array_map(fn (PrivacyRule $rule): ?string => $rule->hidden_from_user_id, $rules));
        $names = $this->names->namesFor(array_values(array_unique($users)));

        return array_map(fn (PrivacyRule $rule): array => [
            'ruleId' => $rule->id,
            'itemType' => (string) $rule->item_type,
            'itemId' => (string) $rule->item_id,
            'hiddenFrom' => $rule->hidden_from_user_id === null ? null
                : ['id' => (string) $rule->hidden_from_user_id, 'name' => $names[(string) $rule->hidden_from_user_id] ?? ''],
            'hiddenAt' => PeopleLists::iso($rule->created_at),
            'unhideUrl' => "/app/people/{$rule->person_id}/hidden-items/{$rule->id}",
        ], $rules);
    }

    /**
     * @param  list<array{ruleId: string, itemType: string, itemId: string, hiddenFrom: array{id: string, name: string}|null, hiddenAt: string, unhideUrl: string}>  $rows
     * @return list<array{id: string, item_type: string, item_id: string, hidden_from: array{id: string, name: string}|null, hidden_at: string}>
     */
    public static function forApi(array $rows): array
    {
        return array_map(fn (array $row): array => [
            'id' => $row['ruleId'], 'item_type' => $row['itemType'], 'item_id' => $row['itemId'],
            'hidden_from' => $row['hiddenFrom'], 'hidden_at' => $row['hiddenAt'],
        ], $rows);
    }
}
