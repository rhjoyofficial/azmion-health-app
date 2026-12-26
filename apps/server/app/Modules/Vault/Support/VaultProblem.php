<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Http\ProblemDetails;
use App\Core\Ui\Words;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of a Vault Action, with its code and its words from `lang/json/vault_errors` (`vault_errors.<code>`).
 *
 * Every JSON call, the pages of an upload included, gets problem+json with `code`; a 422 also names the field in `errors`.
 * An Inertia form goes back (303) with the words on the field (`form` when no one field is wrong).
 */
final class VaultProblem extends RuntimeException implements ShouldntReport
{
    /**
     * @param  array<string, int|string>  $values  the placeholder values of the words, also sent beside the code
     * @param  string|null  $reason  a finer word of the same refusal (`pdf_not_kept` and why), with its own text
     * @param  int|null  $retryAfter  seconds until the same request may work
     * @param  string|null  $backTo  where a form goes when the page it was on is gone too
     */
    public function __construct(
        public readonly string $problem,
        public readonly int $status = 422,
        public readonly string $field = 'form',
        public readonly array $values = [],
        public readonly ?string $reason = null,
        public readonly ?int $retryAfter = null,
        public readonly ?string $backTo = null,
    ) {
        parent::__construct($problem);
    }

    public function words(): string
    {
        if ($this->reason !== null) {
            $key = "vault_errors.{$this->problem}_reason.{$this->reason}";
            $text = Words::get($key, $this->values);
            if ($text !== $key) {
                return $text;
            }
        }

        return Words::get("vault_errors.{$this->problem}", $this->values);
    }

    public function render(Request $request): Response
    {
        if ($request->header('X-Inertia') !== null && ! $request->is('api/*')) {
            return ($this->backTo === null ? redirect()->back(303) : redirect($this->backTo, 303))->withErrors([$this->field => $this->words()]);
        }

        $answer = ProblemDetails::response($request, $this->status, $this->problem, $this->words(), extensions: [
            ...$this->values,
            ...($this->reason === null ? [] : ['reason' => $this->reason]),
            ...($this->status === 422 ? ['errors' => [$this->field => [$this->words()]]] : []),
        ]);
        if ($this->retryAfter !== null) {
            $answer->headers->set('Retry-After', (string) $this->retryAfter);
        }

        return $answer;
    }
}
