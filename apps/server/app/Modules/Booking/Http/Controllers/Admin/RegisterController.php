<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Modules\Accounts\Actions\RegisterHelpedPatient;
use App\Modules\Accounts\Http\Requests\ConsentTicksRequest;
use App\Modules\Accounts\Http\Requests\HelpedPatientRequest;
use App\Modules\Accounts\Http\Requests\ProfileRequest;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Relationship;
use App\Modules\Booking\Actions\Assist\AskAssistCode;
use App\Modules\Booking\Actions\Assist\RegisterAndHelp;
use App\Modules\Booking\Http\Support\HelpSteps;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Foundation\Http\Requests\CodeRequest;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodePurpose;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A health worker registers the patient beside them (plan-WP-24 decision 27), on the page and with the steps of HelpController. What the worker
 * types says nothing about the number: the answers are the same with and without an account until the code of its owner is right.
 */
final readonly class RegisterController
{
    public function __construct(private HelpSteps $steps) {}

    /** What the worker typed, and a code to the number that was looked up. */
    public function store(HelpedPatientRequest $request, AskAssistCode $codes): RedirectResponse
    {
        $state = $this->steps->state($request);
        if ($state === []) {
            return self::problem('look_up_first');
        }
        // Their own number: the code would come to themselves.
        if ($state['phone'] === AccountPages::user($request)->phone_enc) {
            return self::problem('help_own_family');
        }
        $fields = $request->fields();
        $this->send($request, $codes, $state['phone'], (string) $fields['preferred_language']);
        $this->steps->typed($request, $fields);

        return self::back();
    }

    public function sendCode(Request $request, AskAssistCode $codes): RedirectResponse
    {
        $state = $this->steps->state($request);
        if ($state === [] || $state['step'] !== HelpSteps::AGREE) {
            return self::problem('look_up_first');
        }
        $this->send($request, $codes, $state['phone'], $state['locale']);
        $this->steps->typed($request, $state['person']);

        return self::back();
    }

    /** The ticks of the patient and the code they read out. */
    public function verify(CodeRequest $code, ConsentTicksRequest $ticks, AskAssistCode $codes, RegisterHelpedPatient $register, RegisterAndHelp $help): RedirectResponse
    {
        $state = $this->steps->state($code);
        if ($state === [] || $state['step'] !== HelpSteps::AGREE) {
            return self::problem('look_up_first');
        }
        $consent = ['ticks' => $ticks->ticks(), 'versions' => $ticks->versions(), 'shown' => $ticks->shownLocale()];
        $register->assertTicked($consent);
        $check = $codes->verify(AccountPages::user($code), $state['phone'], (string) $code->validated('code'), CodePurpose::SignUp);
        if (! $check->passed || $check->codeId === null) {
            throw $check->problem();
        }
        $this->steps->agreed($code, $check->codeId, $consent);

        return $this->finish($code, $help, null);
    }

    /** Who the person is to the holder of the number. */
    public function family(Request $request, RegisterAndHelp $help): RedirectResponse
    {
        $input = $request->validate([
            'relationship' => ['required', 'string', Rule::enum(Relationship::class)],
            'declaration' => ['sometimes', 'nullable', 'boolean'],
            'versions' => ['sometimes', 'array:dependant_permission'],
            'versions.*' => ['integer', 'min:1'],
            ...ProfileRequest::shownPeople('seen_by'),
        ]);
        $version = $input['versions']['dependant_permission'] ?? null;

        return $this->finish($request, $help, [
            'relationship' => Relationship::from((string) $input['relationship']),
            'declared' => $request->boolean('declaration'),
            'version' => $version === null ? null : (int) $version,
            'seenBy' => array_values($request->array('seen_by')),
        ]);
    }

    /** @param  array{relationship: Relationship, declared: bool, version: int|null, seenBy: list<string>}|null  $family */
    private function finish(Request $request, RegisterAndHelp $help, ?array $family): RedirectResponse
    {
        $state = $this->steps->state($request);
        if ($state === [] || $state['step'] !== HelpSteps::FAMILY || $state['code_id'] === null || $state['consent'] === null) {
            return self::problem('look_up_first');
        }
        try {
            $session = $help->handle(AccountPages::user($request), $state['code_id'], $state['phone'], $state['person'], $state['consent'], $family);
        } catch (BookingProblem) {
            $this->steps->forget($request);

            return self::problem('look_up_first');
        } catch (AuthProblem $refused) {
            // The number changed since the code was sent: a new code asks for what is true now. Every other refusal is an end.
            $refused->problem === 'help_new_code' ? $this->steps->typed($request, $state['person']) : $this->steps->forget($request);

            throw $refused;
        } catch (ValidationException|AccountsProblem $refused) {
            if ($family === null) {
                // Something typed is wrong for this number: back to the texts, with the way to change it. It takes a new code.
                $this->steps->typed($request, $state['person']);
            }

            throw $refused;
        }
        if ($session !== null) {
            $this->steps->forget($request);
        }

        return self::back();
    }

    private function send(Request $request, AskAssistCode $codes, string $phone, string $locale): void
    {
        $codes->send(AccountPages::user($request), $phone, $locale, CodePurpose::SignUp);
    }

    private static function problem(string $code): RedirectResponse
    {
        return self::back()->with(AuthProblem::FLASH, ['code' => $code, 'minutes' => null, 'triesLeft' => null]);
    }

    private static function back(): RedirectResponse
    {
        return redirect(PublicUrl::to('/hw'), 303);
    }
}
