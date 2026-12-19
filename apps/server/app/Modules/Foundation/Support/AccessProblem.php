<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of the role editor or the staff pages (plan-WP-09 decisions 29 to 38, 54, 55), with its code and words
 * from `lang/json/admin_access` (`admin_access.problem.<code>`). Thrown before anything is written, or inside the
 * transaction so the whole save rolls back.
 *
 * Over the API (and every JSON call) it renders as problem+json with `code`; a 422 also names the form field in
 * `errors`. On an Inertia page it goes back (303) with the words on the field, so the form shows them where they belong.
 */
final class AccessProblem extends RuntimeException implements ShouldntReport
{
    public function __construct(
        public readonly string $problem,
        public readonly int $status = 422,
        public readonly string $field = 'form',
    ) {
        parent::__construct($problem);
    }

    public function words(): string
    {
        $key = "admin_access.problem.{$this->problem}";
        $text = Words::get($key);

        return $text === $key ? $this->problem : $text;
    }

    public function render(Request $request): Response
    {
        if ($request->header('X-Inertia') !== null) {
            return $this->toInertia();
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $this->words(),
            extensions: $this->status === 422 ? ['errors' => [$this->field => [$this->words()]]] : []);
    }

    public function toInertia(): RedirectResponse
    {
        return redirect()->back(303)->withErrors([$this->field => $this->words()]);
    }
}
