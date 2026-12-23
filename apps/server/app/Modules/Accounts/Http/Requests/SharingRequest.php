<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Modules\Accounts\Support\SharingLists;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** The whole sharing of a person (plan-WP-08 decision 17): user id => the scopes that adult is to have. */
final class SharingRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'grants' => ['bail', 'present', 'array', function (string $attribute, mixed $value, Closure $fail): void {
                foreach ((array) $value as $userId => $scopes) {
                    if (! Str::isUuid($userId) || ! is_array($scopes) || ! self::known($scopes)) {
                        $fail(Words::get('accounts_errors.scope_not_offered'));

                        return;
                    }
                }
            }],
        ];
    }

    /** @return array<string, list<string>> */
    public function grants(): array
    {
        $grants = [];
        foreach ($this->array('grants') as $userId => $scopes) {
            $grants[strtolower((string) $userId)] = SharingLists::ordered((array) $scopes);
        }

        return $grants;
    }

    /** @param  array<array-key, mixed>  $scopes */
    private static function known(array $scopes): bool
    {
        foreach ($scopes as $scope) {
            if (! in_array($scope, SharingLists::SCOPES, true)) {
                return false;
            }
        }

        return true;
    }
}
