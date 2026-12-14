<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Http\ProblemDetails;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of a phone code, a ticket or a code request, with its code from `lang/json/auth_errors` (plan-WP-07
 * decisions 5 to 9, spec/05 1.4). Thrown only where nothing was written first (a bad number or purpose, no SMS
 * sender, the per-phone limit, a bad ticket); a wrong code is committed on its row and RETURNED as a CodeCheck,
 * whose problem() gives this refusal for the HTTP layer (R5). The message is the code alone: never a phone number,
 * a code or a ticket (spec/03 8.6).
 *
 * Over the API it renders as problem+json with its extensions (`retry_after_seconds`, `tries_left`, `errors`) and
 * headers (`Retry-After`). On an Inertia page it goes back (303) with `{code, minutes, triesLeft}` in the session flash
 * `auth_problem`, the `problem` page prop of types/auth-pages.d.ts (the same flash the PIN refusals use).
 */
// An expected refusal answered to the caller (and counted in auth_events where it matters), never an error report.
final class CodeProblem extends RuntimeException implements ShouldntReport
{
    /** Session flash key of the page's `problem` prop (shared with the factor refusals of group B). */
    public const string FLASH = 'auth_problem';

    /**
     * @param  array<string, mixed>  $extensions  extra problem members
     * @param  array<string, string>  $headers  response headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $problemCode,
        public readonly ?string $field = null,
        public readonly array $extensions = [],
        public readonly array $headers = [],
        public readonly ?int $minutes = null,
    ) {
        parent::__construct($problemCode);
    }

    public static function phoneInvalid(): self
    {
        return new self(422, 'phone_invalid', 'phone', ['errors' => ['phone' => [self::message('phone_invalid', null)]]]);
    }

    public static function purposeNotAllowed(): self
    {
        return new self(422, 'purpose_not_allowed');
    }

    public static function smsUnavailable(): self
    {
        return new self(503, 'sms_unavailable');
    }

    public static function tooManyAttempts(int $retryAfterSeconds): self
    {
        return new self(429, 'too_many_attempts', null, ['retry_after_seconds' => $retryAfterSeconds],
            ['Retry-After' => (string) $retryAfterSeconds], max(1, intdiv($retryAfterSeconds + 59, 60)));
    }

    /** Wrong or expired code; the tries left only when the caller may see them (patient side, R3). */
    public static function codeInvalid(?int $triesLeft): self
    {
        return new self(422, 'code_invalid', 'code', $triesLeft === null ? [] : ['tries_left' => $triesLeft]);
    }

    public static function ticketInvalid(): self
    {
        return new self(422, 'ticket_invalid');
    }

    public static function ticketUsed(): self
    {
        return new self(409, 'ticket_used');
    }

    /** The message in the request language, `{m}` filled with the minutes. */
    public function title(): string
    {
        return self::message($this->problemCode, $this->minutes);
    }

    public function render(Request $request): Response
    {
        if ($request->header('X-Inertia') !== null) {
            return $this->toInertia();
        }

        return ProblemDetails::response($request, $this->status, $this->problemCode, $this->title(), extensions: $this->extensions)
            ->withHeaders($this->headers);
    }

    /** Back to the page the person came from, with the problem for its Alert. */
    public function toInertia(): RedirectResponse
    {
        $triesLeft = $this->extensions['tries_left'] ?? null;

        return redirect()->back(303)
            ->with(self::FLASH, ['code' => $this->problemCode, 'minutes' => $this->minutes, 'triesLeft' => is_int($triesLeft) ? $triesLeft : null])
            ->withHeaders($this->headers);
    }

    private static function message(string $code, ?int $minutes): string
    {
        $key = "auth_errors.{$code}";
        $text = __($key);

        return str_replace('{m}', (string) ($minutes ?? ''), is_string($text) && $text !== $key ? $text : $code);
    }
}
