<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal about an order at a partner, with its code and its words from `lang/json/service_errors`. A JSON caller gets problem+json
 * with `code`; a form goes back (303) with the words on its field. $facts are sums, ids and times, never a name and no health word.
 */
final class ServiceProblem extends RuntimeException implements ShouldntReport
{
    /** @param array<string, mixed> $facts */
    public function __construct(
        public readonly string $problem,
        public readonly int $status = 409,
        public readonly string $field = 'form',
        public readonly array $facts = [],
    ) {
        parent::__construct($problem);
    }

    public function words(): string
    {
        return Words::get("service_errors.{$this->problem}", array_filter($this->facts, static fn (mixed $fact): bool => is_int($fact) || is_string($fact)));
    }

    public function render(Request $request): Response
    {
        if ($request->hasHeader('X-Inertia')) {
            return redirect()->back(303)->withErrors([$this->field => $this->words()]);
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $this->words(),
            extensions: [...$this->facts, ...($this->status === 422 ? ['errors' => [$this->field => [$this->words()]]] : [])]);
    }
}
