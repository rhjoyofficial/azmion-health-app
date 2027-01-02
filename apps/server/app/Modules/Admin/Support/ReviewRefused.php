<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** A refusal of a quality review or of a request for a recording (plan-WP-16 decisions 36 and 38), with its words from `lang/json/recording_office`. */
final class ReviewRefused extends RuntimeException implements ShouldntReport
{
    public function __construct(public readonly string $problem, public readonly int $status = 409, public readonly string $field = 'form')
    {
        parent::__construct($problem);
    }

    public function render(Request $request): Response
    {
        $words = Words::get("recording_office.error.{$this->problem}");
        if ($request->hasHeader('X-Inertia')) {
            return redirect()->back(303)->withErrors([$this->field => $words]);
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $words, extensions: $this->status === 422 ? ['errors' => [$this->field => [$words]]] : []);
    }
}
