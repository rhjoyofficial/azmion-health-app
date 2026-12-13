<?php

declare(strict_types=1);

namespace App\Core\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A list request asked for something the endpoint does not offer: an unknown filter or sort,
 * a bad limit, page or cursor. Laravel calls render(): an API or JSON client gets a 422 problem
 * (spec/05 1.4, 1.5); a web page gets its list error (render() below).
 */
final class InvalidListQuery extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors  field => messages, keys like "filter.status", "sort", "limit"
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The list request is not valid.');
    }

    public static function field(string $field, string $message): self
    {
        return new self([$field => [$message]]);
    }

    /** For an endpoint's own filter closure, for example a status outside the allowed list. */
    public static function filter(string $name, string $message): self
    {
        return self::field('filter.'.$name, $message);
    }

    /**
     * An Inertia visit (a web table changing sort or filters) goes back with one translated error in
     * `errors.list`, so the table shows its error block instead of Inertia's "invalid response"
     * modal (plan-WP-06 R6). A plain browser visit (a typed or bookmarked URL) goes to the same list
     * without the bad parts (verifier round 1, LOW 8). API and JSON requests keep the 422 problem.
     *
     * A redirect never points at the URL that failed (verifier round 2, MEDIUM A): that would loop.
     * When no target differs (the bad part is not in the URL at all), the error page says so (422).
     */
    public function render(Request $request): JsonResponse|RedirectResponse|Response
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return ProblemDetails::response(
                $request,
                422,
                'invalid_list_query',
                'The list request is not valid.',
                'Use only the filters, sort fields and sizes this list allows.',
                ['errors' => $this->errors],
            );
        }

        $targets = [$this->withoutBadParts($request)];
        // The Referer is the client's word: only a previous page on this site is a place to go
        // back to (verifier round 3, LOW 1); anything else gets the cleaned current URL.
        $previous = $request->headers->get('referer');
        // A bare path ("/page", never "//host") cannot leave the site: read it on this host.
        if (is_string($previous) && preg_match('#^/(?![/\\\\])#', $previous) === 1) {
            $previous = url($previous);
        }
        if ($request->hasHeader('X-Inertia') && is_string($previous) && self::sameOrigin($previous, $request)) {
            array_unshift($targets, $previous);
        }

        foreach ($targets as $target) {
            if (! self::sameUrl($target, $request->fullUrl())) {
                return redirect()->to($target)->withErrors(['list' => __('common.errors.list_invalid')]);
            }
        }

        return Inertia::render('error', ['status' => 422])->toResponse($request)->setStatusCode(422);
    }

    /**
     * The request URL minus every query part an error names ("sort", "filter.status", "limit" ...).
     * Built from the raw query string, so every other part comes back byte for byte (PHP would turn
     * "utm.source" into "utm_source"; verifier round 3, LOW 2). A filter name is the text between
     * the brackets, never a dot path: "filter.a.b" removes filter[a.b].
     */
    private function withoutBadParts(Request $request): string
    {
        $raw = $request->server->get('QUERY_STRING');
        $kept = [];

        foreach (explode('&', is_string($raw) ? $raw : '') as $pair) {
            if ($pair !== '' && ! $this->isBadPart(urldecode(explode('=', $pair, 2)[0]))) {
                $kept[] = $pair;
            }
        }

        return $kept === [] ? $request->url() : $request->url().'?'.implode('&', $kept);
    }

    /** Whether a raw query key ("sort", "sort[]", "filter[a.b]", "filter[a][b]") is named by an error. */
    private function isBadPart(string $key): bool
    {
        $top = explode('[', $key, 2)[0];
        $filter = preg_match('/^filter\[([^\]]*)\]/', $key, $match) === 1 ? $match[1] : null;

        foreach (array_keys($this->errors) as $field) {
            if (str_starts_with($field, 'filter.')) {
                $name = substr($field, strlen('filter.'));
                // "filter[]=x" reaches the list as filter[0]: PHP numbers an empty bracket.
                if ($filter === $name || ($filter === '' && ctype_digit($name))) {
                    return true;
                }
            } elseif ($top === $field) {
                return true;
            }
        }

        return false;
    }

    /**
     * A URL on exactly this origin. parse_url and browsers disagree on odd authorities
     * ("http://evil.example\@this-host/" is this host to parse_url, evil.example to a browser),
     * so a URL with a backslash or a control character is refused, and the URL must begin with
     * this request's scheme, host and port followed by "/" or "?" (no userinfo can fit there;
     * verifier round 4).
     */
    private static function sameOrigin(string $url, Request $request): bool
    {
        if (preg_match('/[\\\\\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        $origin = $request->getSchemeAndHttpHost();

        return $url === $origin || str_starts_with($url, $origin.'/') || str_starts_with($url, $origin.'?');
    }

    /** Same path and the same query, whatever the order or encoding of the query parts. */
    private static function sameUrl(string $a, string $b): bool
    {
        $part = function (string $url): array {
            $parts = parse_url($url);
            parse_str($parts['query'] ?? '', $query);

            return [rtrim($parts['path'] ?? '', '/'), self::sorted($query)];
        };

        return $part($a) === $part($b);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function sorted(array $values): array
    {
        ksort($values);

        return array_map(fn (mixed $value): mixed => is_array($value) ? self::sorted($value) : $value, $values);
    }
}
