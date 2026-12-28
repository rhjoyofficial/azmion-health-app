<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of the checkout or of a refund, with its code and its words from `lang/json/payment_errors`. A JSON caller gets
 * problem+json with `code`; a form goes back (303) with the words on its field and the code in the flash. $facts are sums, ids and times, nothing else.
 */
final class PaymentProblem extends RuntimeException implements ShouldntReport
{
    public const string FLASH = 'payment_problem';

    /** @param array<string, mixed> $facts */
    public function __construct(
        public readonly string $problem,
        public readonly int $status = 409,
        public readonly string $field = 'form',
        public readonly array $facts = [],
    ) {
        parent::__construct($problem);
    }

    /** The sum the page showed is not the sum of now: it asks again with the new lines. */
    public static function priceChanged(Quote $quote): self
    {
        return new self('price_changed', field: 'total', facts: ['quote' => $quote->toArray()]);
    }

    public function words(): string
    {
        return Words::get("payment_errors.{$this->problem}", array_filter($this->facts, static fn (mixed $fact): bool => is_int($fact) || is_string($fact)));
    }

    public function render(Request $request): Response
    {
        if ($request->hasHeader('X-Inertia')) {
            // A page that offers another button asks the code, never the words.
            Inertia::flash(self::FLASH, ['code' => $this->problem, 'facts' => $this->facts]);

            return redirect()->back(303)->withErrors([$this->field => $this->words()]);
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $this->words(),
            extensions: [...$this->facts, ...($this->status === 422 ? ['errors' => [$this->field => [$this->words()]]] : [])]);
    }
}
