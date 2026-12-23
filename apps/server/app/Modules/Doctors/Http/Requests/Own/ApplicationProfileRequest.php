<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Requests\Own;

use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Modules\Doctors\Http\Support\OwnLimits;
use App\Modules\Doctors\Support\SpokenLanguages;
use Closure;
use Illuminate\Validation\Rule;

/** PUT /console/application/profile { name, title, sex, languages, bio_bn, bio_en, contact_phone, bmdc_number }. */
final class ApplicationProfileRequest extends OwnFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $bio = ['nullable', 'string', 'max:'.OwnLimits::bioMaxChars(app(SettingsService::class))];

        return [
            'name' => ['required', 'string', 'min:2', 'max:120', self::ONE_LINE],
            'title' => ['nullable', 'string', 'max:40', self::ONE_LINE],
            'sex' => ['required', Rule::in(OwnLimits::SEXES)],
            ...self::languageRules(),
            'bio_bn' => $bio,
            'bio_en' => $bio,
            'contact_phone' => ['nullable', 'string', self::phoneRule()],
            'bmdc_number' => ['required', 'string', 'max:40'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::words('languages_wrong', 'languages', 'languages.*');
    }

    /** @return array{full_name: string, title: string|null, sex: string, languages: list<string>, bio_bn: string|null, bio_en: string|null, contact_phone: string|null, bmdc_number: string} */
    public function values(): array
    {
        $phone = $this->text('contact_phone');

        return [
            'full_name' => (string) $this->text('name'),
            'title' => $this->text('title'),
            'sex' => (string) $this->text('sex'),
            'languages' => self::languagesOf($this->validated('languages')),
            'bio_bn' => $this->text('bio_bn'),
            'bio_en' => $this->text('bio_en'),
            'contact_phone' => $phone === null ? null : BdPhone::parse($phone),
            'bmdc_number' => (string) $this->text('bmdc_number'),
        ];
    }

    /** @return array<string, list<mixed>> one to five codes of the list, each once */
    public static function languageRules(): array
    {
        return [
            'languages' => ['required', 'array', 'list', 'min:1', 'max:5'],
            'languages.*' => ['string', 'distinct', Rule::in(SpokenLanguages::CODES)],
        ];
    }

    /** @return list<string> in the order of our list, whatever order was sent */
    public static function languagesOf(mixed $sent): array
    {
        return array_values(array_intersect(SpokenLanguages::CODES, is_array($sent) ? $sent : []));
    }

    public static function phoneRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || BdPhone::tryParse($value) === null) {
                $fail(self::words('phone_not_valid', 'phone')['phone']);
            }
        };
    }
}
