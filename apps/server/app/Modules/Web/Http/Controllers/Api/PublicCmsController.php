<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers\Api;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\PublicUrl;
use App\Modules\Admin\Actions\ReadLiveCms;
use App\Modules\Web\Http\Requests\PublicCmsRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * The public CMS reads (plan-WP-09 decision 45, spec/05 M15): a page (page, FAQ, legal text, service card), the post
 * list (cursor, newest live first) and a post. Live versions only, through Admin's ReadLiveCms. The answer is
 * snake_case with UTC times ending in Z (spec/05 section 1), `draft` for a legal draft, no internal id, editor or sort;
 * an image block carries its public link (/media/{id}) and no file id (departure E-3). A strong ETag (SHA-256 of the
 * body) answers 304 to an app that holds the same body. No session: the api group sets no cookie.
 */
final class PublicCmsController
{
    private const int JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(private readonly ReadLiveCms $reader) {}

    public function page(PublicCmsRequest $request, string $slug): Response|JsonResponse
    {
        $page = $this->reader->page($slug, $request->locale()) ?? abort(404);

        return $this->answer($request, $this->entry($page));
    }

    public function post(PublicCmsRequest $request, string $slug): Response|JsonResponse
    {
        $post = $this->reader->post($slug, $request->locale()) ?? abort(404);

        return $this->answer($request, $this->entry($post));
    }

    public function posts(PublicCmsRequest $request): Response|JsonResponse
    {
        try {
            $list = $this->reader->posts($request->locale(), $request->cursor(), $request->limit());
        } catch (InvalidArgumentException $bad) {
            throw InvalidListQuery::field('cursor', $bad->getMessage());
        }

        return $this->answer($request, [
            'data' => array_map(fn (array $row): array => [
                'slug' => $row['slug'],
                'locale' => $row['locale'],
                'title' => $row['title'],
                'summary' => $row['summary'],
                'live_at' => self::utc($row['live_at']),
                'changed_at' => self::utc($row['changed_at']),
            ], $list['data']),
            'next_cursor' => $list['next_cursor'],
            'has_more' => $list['has_more'],
        ]);
    }

    /**
     * @param  array{kind: string, slug: string, locale: string, title: string, summary: string|null, blocks: list<array<string, mixed>>, seo: array{title: string|null, description: string|null}, draft: bool, live_at: CarbonImmutable, changed_at: CarbonImmutable}  $live
     * @return array<string, mixed>
     */
    private function entry(array $live): array
    {
        return [
            'kind' => $live['kind'],
            'slug' => $live['slug'],
            'locale' => $live['locale'],
            'title' => $live['title'],
            'summary' => $live['summary'],
            'blocks' => array_map(fn (array $block): array => ($block['type'] ?? null) === 'image' ? [
                'type' => 'image',
                'url' => PublicUrl::to('/media/'.(string) ($block['fileId'] ?? '')),
                'alt' => (string) ($block['alt'] ?? ''),
                'caption' => isset($block['caption']) && is_string($block['caption']) ? $block['caption'] : null,
            ] : $block, $live['blocks']),
            'seo' => $live['seo'],
            'draft' => $live['draft'],
            'live_at' => self::utc($live['live_at']),
            'changed_at' => self::utc($live['changed_at']),
        ];
    }

    /** @param  array<string, mixed>  $body */
    private function answer(Request $request, array $body): Response|JsonResponse
    {
        $response = new JsonResponse($body, 200, [], self::JSON_FLAGS);
        $etag = '"'.hash('sha256', (string) $response->getContent()).'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'no-cache, private'];
        $asked = array_map(trim(...), explode(',', (string) $request->headers->get('If-None-Match', '')));
        if (in_array($etag, $asked, true)) {
            return new Response('', 304, $headers);
        }

        return $response->withHeaders($headers);
    }

    private static function utc(CarbonImmutable $moment): string
    {
        return $moment->utc()->toIso8601ZuluString();
    }
}
