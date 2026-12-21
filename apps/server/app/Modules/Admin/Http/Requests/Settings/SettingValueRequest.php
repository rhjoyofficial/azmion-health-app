<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Settings;

use App\Core\Http\ProblemValidation;
use App\Core\Settings\Checks\NotScheduled;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\ScopeTargetDirectory;
use App\Core\Settings\ScopeType;
use App\Core\Settings\SettingScope;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/**
 * POST /admin/settings/{key}/preview (plan-WP-09 decision 8): { value, scope, scopeId, effectiveFrom, expectedVersion }.
 * The value itself is checked by the service (type, single-key and cross checks); here: the scope is one the key
 * may live at, a non-global scope names a real target, the Dhaka wall-clock time is not in the past (and not later at
 * all for a key that cannot be scheduled, decision 10), and the page's version is a whole number.
 */
class SettingValueRequest extends FormRequest
{
    use ProblemValidation;

    private ?CarbonImmutable $from = null;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'value' => ['present'],
            'scope' => ['required', 'string', 'in:'.implode(',', $this->definition()->scopeTypes())],
            'scopeId' => ['nullable', 'required_unless:scope,global', 'prohibited_if:scope,global', 'uuid'],
            'effectiveFrom' => ['nullable', 'string', 'max:19'],
            'expectedVersion' => ['required', 'integer', 'min:0'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $errors = $validator->errors();
            $now = app(Clock::class)->now();
            $typed = $this->input('effectiveFrom');
            if (is_string($typed) && $typed !== '' && ! $errors->has('effectiveFrom')) {
                try {
                    $this->from = DhakaTime::fromDhaka($typed);
                } catch (InvalidArgumentException) {
                    $errors->add('effectiveFrom', Words::get('admin_settings.error.time_format'));
                }
                if ($this->from !== null && $this->from->lessThan($now)) {
                    $errors->add('effectiveFrom', Words::get('admin_settings.error.time_past'));
                }
                $notScheduled = $this->from === null ? null : NotScheduled::problem($this->definition(), $this->from, $now);
                if ($notScheduled !== null) {
                    $errors->add('effectiveFrom', "{$this->definition()->key} {$notScheduled}");
                }
            }

            // Read only as a string: this closure also runs when the field rules failed (an array answers 422 from the
            // `string` rule, never a 500 here; verifier round 2, R2-L2).
            $scope = $this->input('scope');
            $type = is_string($scope) ? ScopeType::tryFrom($scope) : null;
            $id = $this->input('scopeId');
            if ($type !== null && $type !== ScopeType::Global && is_string($id) && ! $errors->has('scope') && ! $errors->has('scopeId')
                && app(ScopeTargetDirectory::class)->labels($type, [strtolower($id)]) === []) {
                $errors->add('scopeId', Words::get('admin_settings.error.no_target'));
            }
        }];
    }

    public function definition(): SettingDefinition
    {
        $definition = $this->route('setting');
        if (! $definition instanceof SettingDefinition) {
            abort(404);
        }

        return $definition;
    }

    public function scope(): SettingScope
    {
        return self::scopeOf(ScopeType::from((string) $this->validated('scope')), strtolower((string) $this->validated('scopeId')));
    }

    /** The scope of one level, as a page or a route names it. */
    public static function scopeOf(ScopeType $type, string $id): SettingScope
    {
        return match ($type) {
            ScopeType::Global => SettingScope::global(),
            ScopeType::Doctor => SettingScope::doctor($id),
            ScopeType::Speciality => SettingScope::speciality($id),
            ScopeType::Area => SettingScope::area($id),
            ScopeType::Role => SettingScope::role($id),
        };
    }

    /** The UTC moment of the typed Dhaka time; null = now. */
    public function effectiveFrom(): ?CarbonImmutable
    {
        return $this->from;
    }

    public function expectedVersion(): int
    {
        return (int) $this->validated('expectedVersion');
    }
}
