<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;

/**
 * A refusal of this module with its code and its words from `lang/json/rx_errors` (plan-WP-17, routes). Thrown before anything is
 * written, or inside the transaction so that nothing of it is kept. A JSON caller gets problem+json with `code`; an Inertia form goes back
 * with the words on the field. $facts are ids, counts and times: never a name, a medicine or an illness.
 */
final class RxProblem extends RuntimeException implements ShouldntReport
{
    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, string>  $values  for the `{places}` of the words
     */
    public function __construct(
        public readonly string $problem,
        public readonly int $status = 409,
        public readonly string $field = 'form',
        public readonly array $facts = [],
        private readonly array $values = [],
    ) {
        parent::__construct($problem);
    }

    public function words(): string
    {
        return Words::get("rx_errors.{$this->problem}", $this->values);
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
