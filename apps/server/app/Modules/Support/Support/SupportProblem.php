<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of an Action of support and complaints, with its code and its words from `lang/json/support_errors`. Thrown before
 * anything is written, or inside the transaction so that nothing of it is kept.
 *
 * A JSON caller gets problem+json with `code`; an Inertia form goes back (303) with the words on the field. Nothing that was typed goes
 * into the session.
 */
final class SupportProblem extends RuntimeException implements ShouldntReport
{
    /** @param  array<string, string|int>  $values  for the words, never a name */
    public function __construct(
        public readonly string $problem,
        public readonly int $status = 409,
        public readonly string $field = 'form',
        private readonly array $values = [],
    ) {
        parent::__construct($problem);
    }

    public function words(): string
    {
        return Words::get("support_errors.{$this->problem}", $this->values);
    }

    public function render(Request $request): Response
    {
        if ($request->hasHeader('X-Inertia')) {
            return redirect()->back(303)->withErrors([$this->field => $this->words()]);
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $this->words(),
            extensions: $this->status === 422 || $this->field !== 'form' ? ['errors' => [$this->field => [$this->words()]]] : []);
    }
}
