<?php

declare(strict_types=1);

namespace App\Core\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use RuntimeException;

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
     * modal (plan-WP-06 R6). API and JSON requests keep the 422 problem.
     */
    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if (! $request->is('api/*') && ! $request->expectsJson()) {
            if ($request->hasHeader('X-Inertia')) {
                return back()->withErrors(['list' => __('common.errors.list_invalid')]);
            }

            // A plain browser visit (a typed or bookmarked URL): the same list without the bad
            // parts, with the list error, never raw problem+json (verifier round 1, LOW 8).
            return redirect()->to($this->withoutBadParts($request))
                ->withErrors(['list' => __('common.errors.list_invalid')]);
        }

        return ProblemDetails::response(
            $request,
            422,
            'invalid_list_query',
            'The list request is not valid.',
            'Use only the filters, sort fields and sizes this list allows.',
            ['errors' => $this->errors],
        );
    }

    /** The request URL minus every query part an error names ("sort", "filter.status", "limit" ...). */
    private function withoutBadParts(Request $request): string
    {
        $query = $request->query();

        foreach (array_keys($this->errors) as $field) {
            Arr::forget($query, $field);
        }
        if (isset($query['filter']) && $query['filter'] === []) {
            unset($query['filter']);
        }

        return $query === [] ? $request->url() : $request->url().'?'.Arr::query($query);
    }
}
