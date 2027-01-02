<?php

declare(strict_types=1);

namespace App\Modules\Admin\Policies;

use App\Core\Auth\BasePolicy;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingsWithoutEffect;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Who sees and edits which setting (plan-WP-09 decision 7), per definition, in this order:
 * - edit: the definition's own edit_permission (settings.edit, settings.edit_clinical, settings.edit_medical_lead or
 *   settings.edit_content), exactly what SettingsService asks again on every write;
 * - see the value: whoever may edit it, and a holder of admin.settings.read_money for a key of class money (FIN);
 * - open the history: a holder of settings.edit or admin.settings.read_history for every key (ADM, APR), and a key's
 *   own editor for a key that is not sensitive (ML for 25 of its 27, CE for its one);
 * - listed on AD-32: may see the value or open the history.
 * Nobody sees, edits or finds a setting that no code reads yet (SettingsWithoutEffect, plan-WP-26 decision 4).
 * A key the user may not see at all answers 404 (a guessed key leaks nothing); a listed key without the asked
 * right answers 403. The list itself is filtered in SQL by listed() with the keys heldKeys() found, once per page.
 */
final class SettingDefinitionPolicy extends BasePolicy
{
    public const string EDIT = 'settings.edit';

    public const string READ_MONEY = 'admin.settings.read_money';

    public const string READ_HISTORY = 'admin.settings.read_history';

    /** The six keys that open AD-32 (`can_any:`, decision 46): the four edit keys and the two read keys. */
    public const array READ_KEYS = [
        self::EDIT, 'settings.edit_clinical', 'settings.edit_medical_lead', 'settings.edit_content', self::READ_MONEY, self::READ_HISTORY,
    ];

    /**
     * Which of the six keys the user holds (six Gate questions), so a page asks once and then decides per row.
     *
     * @return list<string>
     */
    public function heldKeys(User $user): array
    {
        $gate = Gate::forUser($user);

        return array_values(array_filter(self::READ_KEYS, fn (string $key): bool => $gate->allows($key)));
    }

    public function canEdit(User $user, SettingDefinition $definition): bool
    {
        return self::edits($this->heldKeys($user), $definition);
    }

    public function canSeeValue(User $user, SettingDefinition $definition): bool
    {
        return self::seesValue($this->heldKeys($user), $definition);
    }

    public function canSeeHistory(User $user, SettingDefinition $definition): bool
    {
        return self::seesHistory($this->heldKeys($user), $definition);
    }

    public function isListed(User $user, SettingDefinition $definition): bool
    {
        return self::listedFor($this->heldKeys($user), $definition);
    }

    /** The editor page: the value is on it, so the right to see the value opens it. */
    public function view(User $user, SettingDefinition $definition): Response
    {
        return $this->answer($user, $definition, self::seesValue(...));
    }

    /** Preview, save, remove an override, cancel a scheduled change. */
    public function update(User $user, SettingDefinition $definition): Response
    {
        return $this->answer($user, $definition, self::edits(...));
    }

    public function history(User $user, SettingDefinition $definition): Response
    {
        return $this->answer($user, $definition, self::seesHistory(...));
    }

    /** @param  list<string>  $held */
    public static function edits(array $held, SettingDefinition $definition): bool
    {
        return ! SettingsWithoutEffect::has($definition->key) && in_array($definition->edit_permission, $held, true);
    }

    /** @param  list<string>  $held */
    public static function seesValue(array $held, SettingDefinition $definition): bool
    {
        return self::edits($held, $definition)
            || (! SettingsWithoutEffect::has($definition->key) && $definition->step_up_class === 'money' && in_array(self::READ_MONEY, $held, true));
    }

    /** @param  list<string>  $held */
    public static function seesHistory(array $held, SettingDefinition $definition): bool
    {
        return ! SettingsWithoutEffect::has($definition->key) && (in_array(self::EDIT, $held, true)
            || in_array(self::READ_HISTORY, $held, true)
            || (self::edits($held, $definition) && ! $definition->is_sensitive));
    }

    /** @param  list<string>  $held */
    public static function listedFor(array $held, SettingDefinition $definition): bool
    {
        return self::seesValue($held, $definition) || self::seesHistory($held, $definition);
    }

    /**
     * The definitions listed for these held keys, as SQL (the same rule as listedFor(): an editor's own key, a money
     * key for read_money, every key for settings.edit or read_history).
     *
     * @param  Builder<SettingDefinition>  $query
     * @param  list<string>  $held
     * @return Builder<SettingDefinition>
     */
    public static function listed(Builder $query, array $held): Builder
    {
        $query->whereNotIn('key', SettingsWithoutEffect::KEYS);
        if (in_array(self::EDIT, $held, true) || in_array(self::READ_HISTORY, $held, true)) {
            return $query;
        }

        return $query->where(function (Builder $listed) use ($held): void {
            $listed->whereIn('edit_permission', $held === [] ? [''] : $held);
            if (in_array(self::READ_MONEY, $held, true)) {
                $listed->orWhere('step_up_class', 'money');
            }
        });
    }

    /** @param  callable(list<string>, SettingDefinition): bool  $right */
    private function answer(User $user, SettingDefinition $definition, callable $right): Response
    {
        $held = $this->heldKeys($user);
        if ($right($held, $definition)) {
            return Response::allow();
        }

        return self::listedFor($held, $definition) ? Response::deny() : $this->notFound();
    }
}
