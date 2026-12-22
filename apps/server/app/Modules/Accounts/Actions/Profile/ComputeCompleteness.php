<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Profile;

use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Models\Person;

/**
 * How complete a profile is (plan-WP-08 decisions 5 and 6, FR-ACC-17): the filled fields of
 * `accounts.profile_required_fields` as a whole percent, and which ones are missing. A sex of `unknown` counts as not
 * filled, as at sign-up. No required field at all is 100 percent.
 */
final class ComputeCompleteness
{
    public function __construct(private readonly SettingsService $settings) {}

    /** @return array{pct: int, missing: list<string>} */
    public function handle(Person $person): array
    {
        $required = array_values(array_filter($this->settings->list('accounts.profile_required_fields'), is_string(...)));
        $missing = array_values(array_filter($required, fn (string $field): bool => ! self::filled($person, $field)));

        return [
            'pct' => $required === [] ? 100 : intdiv(100 * (count($required) - count($missing)), count($required)),
            'missing' => $missing,
        ];
    }

    private static function filled(Person $person, string $field): bool
    {
        return match ($field) {
            'name' => trim((string) $person->display_name) !== '',
            'birth_date' => $person->birth_date !== null,
            'sex' => in_array($person->sex, ['female', 'male', 'other'], true),
            'area' => $person->upazila_id !== null,
            'blood_group' => $person->blood_group !== null,
            'preferred_language' => in_array($person->preferred_language, ['bn', 'en'], true),
            default => false,
        };
    }
}
