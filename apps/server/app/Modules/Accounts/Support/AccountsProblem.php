<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of an Accounts Action (plan-WP-08), with its code and its words from `lang/json/accounts_errors`
 * (`accounts_errors.<code>`). Thrown before anything is written, or inside the transaction so the whole save rolls back.
 *
 * Over the API (and every JSON call) it renders as problem+json with `code`; a 422 also names the form field in
 * `errors`. On an Inertia page it goes back (303) with the words on the field (`form` when no one field is wrong), in
 * Inertia's shared `errors` (types/accounts-pages.d.ts).
 */
final class AccountsProblem extends RuntimeException implements ShouldntReport
{
    /** @param  array<string, int|string>  $values  the placeholder values of the words */
    public function __construct(
        public readonly string $problem,
        public readonly int $status = 422,
        public readonly string $field = 'form',
        public readonly array $values = [],
    ) {
        parent::__construct($problem);
    }

    public function words(): string
    {
        return Words::get("accounts_errors.{$this->problem}", $this->values);
    }

    public function render(Request $request): Response
    {
        if ($request->header('X-Inertia') !== null && ! $request->is('api/*')) {
            return redirect()->back(303)->withErrors([$this->field => $this->words()]);
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $this->words(),
            extensions: [...$this->values, ...($this->status === 422 ? ['errors' => [$this->field => [$this->words()]]] : [])]);
    }
}
