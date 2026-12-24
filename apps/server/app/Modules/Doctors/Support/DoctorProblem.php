<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of an Action of the doctors module or of the fee offers, with the code the plan names. The words stand in the
 * language file of the group that throws it: `<namespace>.problem.<code>`; the ones several groups share are in
 * `doctors_common`. Thrown before anything is written, or inside the transaction so nothing of it is kept.
 *
 * JSON callers get the problem with its code (a 422 names the field too); an Inertia form goes back with the words on the
 * field. $facts are extra members of the JSON answer (the list of shifts, the clashing times): ids and times only.
 */
final class DoctorProblem extends RuntimeException implements ShouldntReport
{
    /** @param  array<string, mixed>  $facts */
    public function __construct(
        public readonly string $problem,
        public readonly int $status,
        public readonly string $field = 'form',
        public readonly string $namespace = 'doctors_common',
        public readonly array $facts = [],
    ) {
        parent::__construct($problem);
    }

    public function words(): string
    {
        $key = "{$this->namespace}.problem.{$this->problem}";
        $text = Words::get($key);

        return $text === $key ? $this->problem : $text;
    }

    public function render(Request $request): Response
    {
        if ($request->hasHeader('X-Inertia')) {
            // The words only: what was typed is not sent back into the session (no phone, number or name in it).
            return redirect()->back(303)->withErrors([$this->field => $this->words()]);
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $this->words(),
            extensions: [...$this->facts, ...($this->status === 422 ? ['errors' => [$this->field => [$this->words()]]] : [])]);
    }
}
