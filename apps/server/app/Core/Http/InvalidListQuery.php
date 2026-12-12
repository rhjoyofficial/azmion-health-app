<?php

declare(strict_types=1);

namespace App\Core\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A list request asked for something the endpoint does not offer: an unknown filter or sort,
 * a bad limit, page or cursor. Laravel calls render(), so the client gets a 422 problem (spec/05 1.4, 1.5).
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

    public function render(Request $request): JsonResponse
    {
        return ProblemDetails::response(
            $request,
            422,
            'invalid_list_query',
            'The list request is not valid.',
            'Use only the filters, sort fields and sizes this list allows.',
            ['errors' => $this->errors],
        );
    }
}
