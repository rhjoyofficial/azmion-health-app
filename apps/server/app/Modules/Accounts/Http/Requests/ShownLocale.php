<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Actions\ConsentStatus;
use Closure;

/**
 * The field `shownLocale`: the language of the sign-up texts the page or the app showed, sent back beside `versions`
 * (review of WP-08 group C, H1). A consent names the exact words the person read: one text for each key, version and
 * language. The language of a page follows its cookie or Accept-Language, not the account, so only the page knows it.
 * Required, and refused when no sign-up text is published in it; the server never puts another language in its place.
 */
final class ShownLocale
{
    public const string FIELD = 'shownLocale';

    /** @return list<mixed> */
    public static function rules(): array
    {
        return ['bail', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || app(ConsentStatus::class)->shown($value)->isEmpty()) {
                $fail('validation.in')->translate();
            }
        }];
    }
}
