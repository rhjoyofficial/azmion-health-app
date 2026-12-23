<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Requests;

use App\Core\Ui\UiPreferences;
use App\Modules\Education\Actions\ReadPublicVideos;
use App\Modules\Web\Support\SiteRedirect;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;

/**
 * What the address of the public video list may ask for (plan-WP-10 decision 24, by the rules of decisions 8 and 22). A
 * topic that no button of the list shows is the common 404: unknown, switched off, private only and crooked look the same. A
 * bad search or cursor sends the visitor on, once, to the same list with what passed.
 */
final class VideoListRequest extends FormRequest
{
    /** @var list<array{key: string, name: string}> */
    private array $topics = [];

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            // 2 to 60 characters, none of them a control character; bytes that are no UTF-8 match nothing.
            'q' => ['bail', 'nullable', 'string', 'regex:/\A\P{Cc}{2,60}\z/u'],
            'cursor' => ['bail', 'nullable', 'string', 'uuid'],
        ];
    }

    /**
     * The address alone: a body sent along with a GET is not read.
     *
     * @return array<array-key, mixed>
     */
    public function validationData(): array
    {
        $query = $this->query->all();

        return is_string($query['q'] ?? null) ? [...$query, 'q' => trim($query['q'])] : $query;
    }

    /**
     * The active topics with a public video in this language, read once for the check and the buttons.
     *
     * @return list<array{key: string, name: string}>
     */
    public function topics(): array
    {
        return $this->topics;
    }

    public function topic(): ?string
    {
        return $this->text('topic');
    }

    public function search(): ?string
    {
        return $this->text('q');
    }

    public function cursor(): ?string
    {
        return $this->text('cursor');
    }

    /** The bare list, or the list of one topic: the two addresses a search engine may keep. */
    public function isOwnAddress(): bool
    {
        $asked = array_keys($this->query->all());

        return $asked === [] || ($asked === ['topic'] && $this->topic() !== null);
    }

    /** The first page of the same list: the answer to a cursor that names no video of it. */
    public function toFirstPage(): RedirectResponse
    {
        return $this->toList($this->search());
    }

    protected function prepareForValidation(): void
    {
        $videos = $this->container->make(ReadPublicVideos::class);
        // Before anything else is looked at: a list that is switched off never redirects.
        if (! $videos->enabled()) {
            abort(404);
        }

        $this->topics = $videos->topics(UiPreferences::for($this)->locale());
        $topic = $this->query->all()['topic'] ?? '';
        if ($topic !== '' && ! in_array($topic, array_column($this->topics, 'key'), true)) {
            abort(404);
        }
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException($this->toList($validator->errors()->has('q') ? null : $this->search()));
    }

    /** The cursor always goes: it is a place in the list of the very search it was made for. */
    private function toList(?string $search): RedirectResponse
    {
        return SiteRedirect::toList('site.videos', UiPreferences::for($this)->locale(), ['topic' => $this->topic(), 'q' => $search]);
    }

    private function text(string $name): ?string
    {
        $value = $this->query->all()[$name] ?? null;
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }
}
