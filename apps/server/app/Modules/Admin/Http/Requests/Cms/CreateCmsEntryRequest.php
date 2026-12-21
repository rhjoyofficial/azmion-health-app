<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Cms;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Modules\Admin\Actions\CreateCmsEntry;
use App\Modules\Admin\Support\CmsPages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /admin/cms/pages and /admin/cms/posts (plan-WP-09 decisions 40 and 42; AD-39, AD-40): { kind, slug, titleBn,
 * titleEn }. The kind is one of the list the route serves (posts: post; pages: page, faq, legal, service). The slug
 * format here; reserved and taken slugs in CreateCmsEntry (the rule's owner).
 */
final class CreateCmsEntryRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(CmsPages::kinds($this->type()))],
            'slug' => ['required', 'string', 'max:'.CreateCmsEntry::SLUG_MAX, 'regex:'.CreateCmsEntry::SLUG_PATTERN],
            'titleBn' => ['required', 'string', 'max:200', CmsPages::plainText(...)],
            'titleEn' => ['required', 'string', 'max:200', CmsPages::plainText(...)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $slug = Words::get('admin_cms.new.slug_error');
        $title = Words::get('admin_cms.new.title_error');

        return [
            'slug.required' => $slug, 'slug.string' => $slug, 'slug.max' => $slug, 'slug.regex' => $slug,
            'titleBn.required' => $title, 'titleBn.string' => $title, 'titleBn.max' => $title,
            'titleEn.required' => $title, 'titleEn.string' => $title, 'titleEn.max' => $title,
        ];
    }

    /** `pages` or `posts`, from the route. */
    public function type(): string
    {
        return $this->route('cmsType') === 'posts' ? 'posts' : 'pages';
    }
}
