<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Actions\ConsentStatus;
use Closure;
use Illuminate\Http\Request;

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

    /**
     * For a form that carries a consent only sometimes, or on a text that is not one of the sign-up: whoever sends the
     * version of a text says in which language it was read. A language without that text is the Action's refusal.
     *
     * @return list<mixed>
     */
    public static function withVersions(): array
    {
        return ['bail', 'nullable', 'required_with:versions', 'string', 'in:bn,en'];
    }

    /** What such a form sent; null when it carries no consent. */
    public static function of(Request $request): ?string
    {
        $shown = $request->input(self::FIELD);

        return is_string($shown) ? $shown : null;
    }
}
