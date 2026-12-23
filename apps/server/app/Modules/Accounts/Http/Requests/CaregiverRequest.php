<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use App\Modules\Accounts\Support\CaregiverLinks;
use App\Modules\Accounts\Support\Scope;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Linking a caregiver (with a phone) and changing a link (without one), plan-WP-08 decisions 21 and 22: the scopes on
 * offer now, `consult_on_behalf` only with `consults`, one of the end presets or no end date. Linking is the consent to
 * share, so it names the version of the text the form showed (review RW8A-SEC, M2).
 */
final class CaregiverRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(CaregiverLinks $links): array
    {
        $offered = $links->offered();

        return ($this->isMethod('post') ? InviteAdultRequest::phoneRules() + ['versions' => ['required', 'array'], ShownLocale::FIELD => ShownLocale::withVersions()] : []) + [
            'scopes' => ['bail', 'present', 'array', function (string $attribute, mixed $value, Closure $fail) use ($offered): void {
                $scopes = (array) $value;
                $known = array_filter($scopes, fn (mixed $scope): bool => is_string($scope) && in_array($scope, $offered, true));
                if (count($known) !== count($scopes)) {
                    $fail(Words::get('accounts_errors.scope_not_offered'));
                } elseif (in_array(Scope::ConsultOnBehalf->value, $scopes, true) && ! in_array(Scope::Consults->value, $scopes, true)) {
                    $fail(Words::get('accounts_errors.scope_needs_consults'));
                }
            }],
            'end_preset_days' => [$this->isMethod('post') ? 'present' : 'sometimes', 'nullable', 'integer', Rule::in($links->endPresets())],
        ];
    }

    /** E.164. */
    public function phone(): string
    {
        return BdPhone::parse((string) $this->input('phone'));
    }

    /** @return list<string> */
    public function scopes(): array
    {
        return CaregiverLinks::ordered(array_filter($this->array('scopes'), is_string(...)));
    }

    /** A change that does not name the end date keeps the one the link has. */
    public function keepsEnd(): bool
    {
        return ! $this->has('end_preset_days');
    }

    public function endPresetDays(): ?int
    {
        return $this->input('end_preset_days') === null ? null : $this->integer('end_preset_days');
    }

    /** @return array<array-key, mixed> */
    public function versions(): array
    {
        return $this->array('versions');
    }
}
