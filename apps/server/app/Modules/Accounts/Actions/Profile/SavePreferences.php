<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Profile;

use App\Core\Time\Clock;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the display choices of any account kind on its own users row (plan-WP-08 decision 10) and marks each field sent as
 * really chosen: UiPreferences reads a column only when its name is in `ui_chosen`, so a column default never beats a
 * setting. No version (the row is written at every sign-in) and no audit row (not health, money, consent or role data).
 */
final class SavePreferences
{
    /** The columns, as the CHECK of `ui_chosen` names them. */
    public const array FIELDS = ['locale', 'digits', 'low_data_mode', 'large_text'];

    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  array{locale?: string, digits?: string, low_data_mode?: bool, large_text?: bool}  $choices  checked by the Form Request
     * @return list<string> every field this account has chosen so far, in the order of FIELDS
     */
    public function handle(User $actor, array $choices): array
    {
        return DB::transaction(function () use ($actor, $choices): array {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $marked = [...$user->ui_chosen, ...array_keys($choices)];
            $chosen = array_values(array_filter(self::FIELDS, fn (string $field): bool => in_array($field, $marked, true)));
            if ($choices !== []) {
                $user->forceFill([...$choices, 'ui_chosen' => $chosen, 'updated_at' => $this->clock->now()])->save();
            }

            return $chosen;
        }, 2);
    }
}
