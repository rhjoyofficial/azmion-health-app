<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Time\DateFormat;
use App\Core\Ui\Words;
use App\Modules\Accounts\Support\PersonBasis;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of a booking Action (plan-WP-12, routes), with its code and its words from `lang/json/booking_errors`. Thrown
 * before anything is written, or inside the transaction so that nothing of it is kept.
 *
 * A JSON caller gets problem+json with `code`; a 422 names the field too. An Inertia form goes back (303) with the words on
 * the field. $facts are extra members of the JSON answer: ids, amounts and times, never a name or a health word.
 */
final class BookingProblem extends RuntimeException implements ShouldntReport
{
    /**
     * @param  array<string, mixed>  $facts
     * @param  string|null  $sentence  the words, when they are not those of the code
     */
    public function __construct(
        public readonly string $problem,
        public readonly int $status = 409,
        public readonly string $field = 'form',
        public readonly array $facts = [],
        private readonly ?string $sentence = null,
    ) {
        parent::__construct($problem);
    }

    /**
     * Two consults at one time. The person hears it as it is. Everybody else hears one neutral sentence, the same whether they may see
     * the other consult or it is hidden from them, and never its time or its doctor.
     */
    public static function timeClash(PersonBasis $basis, ?string $personName): self
    {
        return new self('time_clash', field: 'slot', sentence: match (true) {
            $basis === PersonBasis::Own => null,
            $personName === null || $personName === '' => Words::get('booking_errors.time_clash_nameless'),
            default => Words::get('booking_errors.time_clash_for', ['person' => $personName]),
        });
    }

    /**
     * "Let this time go" on a page that knew of no payment, and it is paid. The page that opens is the paid consult, so the words have a
     * field of their own there. For the app it is the `share_changed` that it knows: ask again with the share of now.
     */
    public static function alreadyPaid(): self
    {
        return new self('share_changed', field: 'let_go', sentence: Words::get('booking_errors.paid_meanwhile'));
    }

    /** Times were held and let go again and again: when it is possible again, to the minute and never too early, and whom to ask. */
    public static function tooManyLetGo(int $limit, CarbonImmutable $again, string $officePhone): self
    {
        $again = $again->ceilMinute();

        return new self('too_many_unpaid', field: 'unpaid', facts: ['reason' => 'lapsed', 'limit' => $limit, 'again_at' => $again->toIso8601ZuluString()],
            sentence: Words::get('booking_errors.too_many_let_go', ['time' => DateFormat::dateTime($again), 'phone' => $officePhone]));
    }

    public function words(): string
    {
        return $this->sentence ?? Words::get("booking_errors.{$this->problem}");
    }

    public function render(Request $request): Response
    {
        if ($request->hasHeader('X-Inertia')) {
            // The words only: nothing that was typed goes back into the session.
            return redirect()->back(303)->withErrors([$this->field => $this->words()]);
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $this->words(),
            extensions: [...$this->facts, ...($this->status === 422 ? ['errors' => [$this->field => [$this->words()]]] : [])]);
    }
}
