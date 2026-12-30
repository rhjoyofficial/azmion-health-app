<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of a call Action (plan-WP-16, routes), with its code and its words from `lang/json/call_errors`. Thrown before anything is
 * written, or inside the transaction so that nothing of it is kept.
 *
 * A JSON caller gets problem+json with `code`; a 422 names the field too. An Inertia form goes back (303) with the words on the
 * field. $facts are extra members of the JSON answer: ids and times, never a name or a health word.
 */
final class CallProblem extends RuntimeException implements ShouldntReport
{
    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, string|int>  $values  what the words name: a time, a number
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

    /** Nobody can come in just now, and it is not the person's fault. The time stays held (decision 11). */
    public static function away(): self
    {
        return new self('call_service_unavailable', 503);
    }

    public static function over(): self
    {
        return new self('call_over');
    }

    public function words(): string
    {
        return Words::get("call_errors.{$this->problem}", $this->values);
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
