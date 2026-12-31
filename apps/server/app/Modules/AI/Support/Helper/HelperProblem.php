<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use App\Modules\Support\Actions\EmergencyHelp;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of the helper with its code and its words from `lang/json/helper_errors`. Every one of them names 999: whoever is refused
 * may have an emergency that no list of words has seen.
 */
final class HelperProblem extends RuntimeException implements ShouldntReport
{
    /** @param  array<string, mixed>  $facts  numbers and ids, never a word of the talk */
    public function __construct(public readonly string $problem, public readonly int $status = 409, private readonly array $facts = [])
    {
        parent::__construct($problem);
    }

    /** No list of danger signs is published: nobody could be warned, so nobody is asked (plan-WP-21 decision 3). */
    public static function closed(): self
    {
        return new self('helper_closed', 503);
    }

    public function render(Request $request): Response
    {
        return ProblemDetails::response($request, $this->status, $this->problem, Words::get("helper_errors.{$this->problem}"),
            extensions: [...$this->facts, 'emergencyNumber' => EmergencyHelp::NUMBER]);
    }
}
