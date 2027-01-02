<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Time\DateFormat;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The accept of a deletion refused by DeletionChecks (plan-WP-08 decision 33): 409 with the code, or on AD-23 the words
 * under the button. For `erasure_blocked` a sentence for each reason follows the message; the raw words are in no answer.
 * All of it is ONE text, because a page gets only the first message of a field.
 */
final class DeletionRefused extends RuntimeException implements ShouldntReport
{
    public const string FIELD = 'acceptDeletion';

    public readonly string $problem;

    public function __construct(private readonly DeletionStop $stop, private readonly string $personId)
    {
        $this->problem = $stop->refusal;
        parent::__construct($stop->refusal);
    }

    public function words(): string
    {
        // The message of this code speaks to the adult themself ("You are the last adult"); here staff read it.
        $message = in_array($this->problem, ['last_adult_with_dependants', 'family_without_holder'], true)
            ? StopReasons::sentence((string) $this->stop->stoppedBy)
            : Words::get("accounts_errors.{$this->problem}", $this->stop->until === null ? [] : ['date' => DateFormat::date($this->stop->until)]);

        return implode(' ', [$message, ...StopReasons::sentences($this->stop->blockers, $this->personId)]);
    }

    public function render(Request $request): Response
    {
        return $request->header('X-Inertia') !== null
            ? redirect()->back(303)->withErrors([self::FIELD => $this->words()])
            : ProblemDetails::response($request, 409, $this->problem, $this->words());
    }
}
