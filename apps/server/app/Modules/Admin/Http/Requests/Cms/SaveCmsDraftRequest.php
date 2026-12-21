<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests\Cms;

use App\Core\Http\ProblemValidation;
use App\Core\Ui\Words;
use App\Modules\Admin\Support\CmsPages;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /admin/cms/entries/{entry}/versions (plan-WP-09 decisions 39 and 40): { title, summary, blocks, seo { title,
 * description }, basedOnVersion }, as the AD-39 editor posts it. Title 1 to 200, summary up to 500, SEO title up to
 * 70 and description up to 160, all plain text on one line. The blocks are checked by CmsBlocks in SaveCmsDraft; here
 * only that they are a list. Departure E-2: the editor keeps a picture's display link (`url`) next to its id; that
 * key is dropped before the check, and the stored block never holds it. Departure E-6: the blocks are read from the
 * JSON body as sent, not from the input the middleware trimmed: the space at the end of one text part ("Drink ")
 * is what separates it from the next part, and an empty caption stays empty.
 */
final class SaveCmsDraftRequest extends FormRequest
{
    use ProblemValidation;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200', CmsPages::plainText(...)],
            'summary' => ['nullable', 'string', 'max:500', CmsPages::plainText(...)],
            'blocks' => ['present', 'array', 'list'],
            'seo' => ['nullable', 'array:title,description'],
            'seo.title' => ['nullable', 'string', 'max:70', CmsPages::plainText(...)],
            'seo.description' => ['nullable', 'string', 'max:160', CmsPages::plainText(...)],
            'basedOnVersion' => ['required', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $title = Words::get('admin_cms.new.title_error');

        return [
            'title.required' => $title, 'title.string' => $title, 'title.max' => $title,
            'summary.string' => Words::get('admin_cms.error.summary'), 'summary.max' => Words::get('admin_cms.error.summary'),
            'seo.array' => Words::get('admin_cms.error.seo_keys'),
            'seo.title.string' => Words::get('admin_cms.error.seo_title'), 'seo.title.max' => Words::get('admin_cms.error.seo_title'),
            'seo.description.string' => Words::get('admin_cms.error.seo_description'), 'seo.description.max' => Words::get('admin_cms.error.seo_description'),
            'blocks.present' => Words::get('admin_cms.error.block.not_list'), 'blocks.array' => Words::get('admin_cms.error.block.not_list'),
            'blocks.list' => Words::get('admin_cms.error.block.not_list'),
        ];
    }

    /**
     * @return array{title: string, summary: string|null, blocks: list<mixed>, seo: array{title: string|null, description: string|null}}
     */
    public function draft(): array
    {
        $summary = $this->validated('summary');
        $seoTitle = $this->validated('seo.title');
        $seoDescription = $this->validated('seo.description');
        $blocks = array_values(array_map(
            fn (mixed $block): mixed => is_array($block) && ($block['type'] ?? null) === 'image' ? array_diff_key($block, ['url' => true]) : $block,
            $this->blocksAsSent(),
        ));

        return [
            'title' => (string) $this->validated('title'),
            'summary' => is_string($summary) && $summary !== '' ? $summary : null,
            'blocks' => $blocks,
            'seo' => [
                'title' => is_string($seoTitle) && $seoTitle !== '' ? $seoTitle : null,
                'description' => is_string($seoDescription) && $seoDescription !== '' ? $seoDescription : null,
            ],
        ];
    }

    /** @return array<array-key, mixed> */
    private function blocksAsSent(): array
    {
        if ($this->isJson()) {
            $body = json_decode((string) $this->getContent(), true);
            if (is_array($body) && is_array($body['blocks'] ?? null)) {
                return $body['blocks'];
            }
        }

        return (array) $this->input('blocks');
    }

    public function basedOnVersion(): int
    {
        return (int) $this->validated('basedOnVersion');
    }
}
