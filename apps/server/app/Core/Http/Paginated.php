<?php

declare(strict_types=1);

namespace App\Core\Http;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use JsonSerializable;

/**
 * One page of a list in the standard envelope {data, meta, links} (spec/01 6.1, spec/05 1.5).
 * Built by ListQuery; an endpoint maps the rows to their API shape with through() and returns it.
 *
 * @template TItem
 */
final class Paginated implements JsonSerializable, Responsable
{
    /**
     * @param  list<TItem>  $data
     * @param  array<string, int|string|bool|null>  $meta
     * @param  array<string, string|null>  $links
     */
    public function __construct(
        public readonly array $data,
        public readonly array $meta,
        public readonly array $links,
    ) {}

    /**
     * Turns each row into its API shape, for example fn (Booking $b) => BookingResource::make($b)->resolve().
     *
     * @template TOut
     *
     * @param  callable(TItem): TOut  $map
     * @return self<TOut>
     */
    public function through(callable $map): self
    {
        return new self(array_map($map, $this->data), $this->meta, $this->links);
    }

    /** @return array{data: list<TItem>, meta: array<string, int|string|bool|null>, links: array<string, string|null>} */
    public function toArray(): array
    {
        return ['data' => $this->data, 'meta' => $this->meta, 'links' => $this->links];
    }

    /** @return array{data: list<TItem>, meta: array<string, int|string|bool|null>, links: array<string, string|null>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function toResponse($request): JsonResponse
    {
        return new JsonResponse($this->toArray());
    }
}
