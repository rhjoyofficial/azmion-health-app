<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Requests;

use App\Core\Http\ProblemValidation;
use App\Core\Time\DigitStyle;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\ReceivedInvitations;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Accepting an invitation (plan-WP-08 decision 14): six digits, Latin or Bangla, and the ticks of the kind that has a text. */
final class AcceptInvitationRequest extends FormRequest
{
    use ProblemValidation;

    private ?string $kind = null;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // An own-account move has no code (decision 38); an id that is not this account's is the Action's 404, not a missing code.
            'code' => [Rule::requiredIf(! in_array($this->kind(), [null, 'own_account'], true)), 'nullable', 'string', 'digits:6'],
            'ticks' => ['sometimes', 'nullable', 'array'],
            'versions' => ['sometimes', 'nullable', 'array'],
            'shownLocale' => ['sometimes', 'nullable', 'string', Rule::in(['bn', 'en'])],
        ];
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        if (is_string($code)) {
            $this->merge(['code' => trim(DigitStyle::Latin->apply($code))]);
        }
    }

    /** The kind of the invitation in the address, when it is to the number of this account. */
    public function kind(): ?string
    {
        return $this->kind ??= app(ReceivedInvitations::class)->kindOf(AccountPages::user($this), strtolower((string) $this->route('invitation')));
    }

    /** The language of the texts the page showed (own_account); the page's own when it was not sent. */
    public function shownLocale(): string
    {
        return $this->string('shownLocale')->toString() ?: app()->getLocale();
    }

    public function code(): string
    {
        return (string) $this->input('code');
    }

    /** @return array<array-key, bool> */
    public function ticks(): array
    {
        return array_map(fn (mixed $tick): bool => filter_var($tick, FILTER_VALIDATE_BOOLEAN), $this->array('ticks'));
    }

    /** @return array<array-key, mixed> */
    public function versions(): array
    {
        return $this->array('versions');
    }
}
