<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Cms;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Modules\Admin\Actions\CreateCmsEntry;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The form of a blog topic (plan-WP-10 decision 22a), with the bounds of the columns:
 * - POST /admin/cms/topics { slug, nameBn, nameEn, sort };
 * - PATCH /admin/cms/topics/{topic} { nameBn, nameEn, sort, isActive, version }. A `slug` in it is refused, whatever it
 *   holds: the address of a topic never changes. A missing or old version is answered stale_write by SaveCmsTopic.
 * A taken slug and the ceiling of 100 topics are SaveCmsTopic's.
 */
final class SaveCmsTopicRequest extends FormRequest
{
    use ProblemValidation;

    public const int NAME_MAX = 60;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $name = ['required', 'string', 'max:'.self::NAME_MAX, self::readableName(...)];
        $shared = ['nameBn' => $name, 'nameEn' => $name, 'sort' => ['required', 'integer', 'min:0', 'max:9999']];

        return $this->isMethod('PATCH')
            ? [...$shared, 'slug' => ['missing'], 'isActive' => ['required', 'boolean'], 'version' => ['nullable', 'string', 'max:200']]
            : [...$shared, 'slug' => ['required', 'string', 'max:'.CreateCmsEntry::SLUG_MAX, 'regex:'.CreateCmsEntry::SLUG_PATTERN]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $slug = Words::get('admin_cms.topics.slug_error');
        $name = Words::get('admin_cms.topics.name_error', ['max' => self::NAME_MAX]);
        $sort = Words::get('admin_cms.order.error');

        return [
            'slug.required' => $slug, 'slug.string' => $slug, 'slug.max' => $slug, 'slug.regex' => $slug,
            'slug.missing' => Words::get('admin_cms.topics.slug_fixed_error'),
            'nameBn.required' => $name, 'nameBn.string' => $name, 'nameBn.max' => $name,
            'nameEn.required' => $name, 'nameEn.string' => $name, 'nameEn.max' => $name,
            'sort.required' => $sort, 'sort.integer' => $sort, 'sort.min' => $sort, 'sort.max' => $sort,
        ];
    }

    /**
     * A name a reader can see: at least one letter or digit, and no hidden character (control and format characters, line
     * and paragraph separators) except U+200C and U+200D, which Bangla words need.
     */
    private static function readableName(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }
        if (preg_match('/(?![\x{200C}\x{200D}])[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $value) !== 0) {
            $fail(Words::get('admin_cms.error.block.control_character'));
        } elseif (preg_match('/[\p{L}\p{N}]/u', $value) !== 1) {
            $fail(Words::get('admin_cms.topics.name_error', ['max' => self::NAME_MAX]));
        }
    }

    /** @return array{slug: string, name_bn: string, name_en: string, sort: int} */
    public function newTopic(): array
    {
        return ['slug' => (string) $this->validated('slug'), ...$this->shared()];
    }

    /** @return array{name_bn: string, name_en: string, sort: int, is_active: bool} */
    public function changes(): array
    {
        return [...$this->shared(), 'is_active' => $this->boolean('isActive')];
    }

    public function version(): ?string
    {
        $version = $this->validated('version');

        return is_string($version) ? $version : null;
    }

    /** @return array{name_bn: string, name_en: string, sort: int} the names arrive trimmed (TrimStrings) */
    private function shared(): array
    {
        return [
            'name_bn' => (string) $this->validated('nameBn'),
            'name_en' => (string) $this->validated('nameEn'),
            'sort' => (int) $this->validated('sort'),
        ];
    }
}
