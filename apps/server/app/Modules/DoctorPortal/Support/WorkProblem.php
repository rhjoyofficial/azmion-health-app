<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of the doctor's working place with its code and its words from `lang/json/work_errors` (plan-WP-19). Thrown before anything is
 * written, or inside the transaction so that nothing of it is kept. $facts are ids, counts and times: never a name and never a health word.
 */
final class WorkProblem extends RuntimeException implements ShouldntReport
{
    /** @param  array<string, mixed>  $facts */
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
        return Words::get("work_errors.{$this->problem}");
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
