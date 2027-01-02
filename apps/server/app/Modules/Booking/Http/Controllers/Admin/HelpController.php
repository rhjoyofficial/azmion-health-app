<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Admin;

use App\Core\Crypto\BlindIndex;
use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\HelpedPeople;
use App\Modules\Accounts\Support\HelpedPerson;
use App\Modules\Accounts\Support\HelpedTexts;
use App\Modules\Booking\Actions\Assist\AskAssistCode;
use App\Modules\Booking\Actions\Assist\EndAssistSession;
use App\Modules\Booking\Actions\Assist\LookUpPatient;
use App\Modules\Booking\Actions\Assist\OpenAssistSession;
use App\Modules\Booking\Http\Requests\LookUpRequest;
use App\Modules\Booking\Http\Support\HelpSteps;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\EndedHelp;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Requests\CodeRequest;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page of a health worker (plan-WP-24 decisions 20 to 22 and 27, AD-64, AD-66): one number, "found" or "not found", the code the patient reads out, for
 * whom it is, and the sessions that are open or over. Every step reads the number from the login's own session (HelpSteps), never from the form.
 */
final readonly class HelpController
{
    private const string PAGE = '/hw';

    public function __construct(private HelpSteps $steps) {}

    public function index(Request $request, HelpedPeople $helped, HelpedTexts $texts, EndedHelp $ended, SettingsService $settings, Clock $clock): Response
    {
        $worker = AccountPages::user($request);
        $state = $this->steps->state($request);
        $step = $state['step'] ?? HelpSteps::LOOK;
        $mayRegister = $worker->can(BookingPermissions::HELP_REGISTER);
        $open = AssistSession::query()->where('health_worker_user_id', $worker->id)->where('status', 'open')->where('expires_at', '>', $clock->now()->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get();
        $names = $helped->names(array_values($open->map(fn (AssistSession $one): string => $one->person_id)->all()));

        $holder = $step === HelpSteps::FAMILY && $state !== [] && $state['consent'] !== null ? self::choices($helped, $worker, $state['phone'])[0] ?? null : null;

        return AuthPages::render('admin/hw/index', [
            'step' => $step,
            'lookup' => $state === [] ? null : ['match' => $state['match'], 'initials' => $state['initials']],
            'people' => $step === HelpSteps::PICK && $state !== []
                ? array_map(fn (HelpedPerson $one): array => ['id' => $one->id, 'name' => $one->name, 'isHolder' => $one->isHolder], self::choices($helped, $worker, $state['phone']))
                : [],
            'sessions' => $open->filter(fn (AssistSession $one): bool => isset($names[$one->person_id]))->values()->map(fn (AssistSession $one): array => [
                'id' => $one->id, 'name' => $names[$one->person_id], 'endsAt' => $one->expires_at->toIso8601ZuluString(), 'url' => self::PAGE."/sessions/{$one->id}", 'endUrl' => self::PAGE."/sessions/{$one->id}/end",
            ])->all(),
            'ended' => $ended->of($worker, $request->query('page'), self::PAGE),
            // The lists of the form are long, so they come only with a number that was looked up.
            'form' => $state === [] || ! $mayRegister ? null : [
                ...AccountPages::areaChoices(), 'languages' => AccountPages::languages($request), 'ownAccountAge' => $settings->int('accounts.own_account_age'),
            ],
            'register' => $step === HelpSteps::AGREE && $state !== [] ? self::typed($state['person']) + ['documents' => $texts->ofSignUp($state['locale'])] : null,
            'family' => $step === HelpSteps::FAMILY && $state !== [] && $state['consent'] !== null ? self::typed($state['person']) + [
                // The code was right, so the name of the holder may be shown.
                'holder' => $holder->name ?? '',
                'relationships' => $holder === null ? [] : $texts->relationships($holder->id, (string) ($state['person']['birth_date'] ?? '')),
                'seenBy' => $holder === null ? [] : $texts->seenBy($holder->id),
                'declaration' => $texts->declaration((string) ($state['person']['birth_date'] ?? ''), $state['consent']['shown']),
            ] : null,
            'problem' => AuthPages::problem($request),
            'codeMinutes' => AuthPages::codeValidMinutes(),
            'actions' => [
                'lookUp' => self::PAGE.'/lookup', 'sendCode' => self::PAGE.'/sessions', 'checkCode' => self::PAGE.'/sessions/verify',
                'pick' => self::PAGE.'/sessions/person', 'startOver' => self::PAGE.'/start-over',
                'register' => self::PAGE.'/patients', 'sendRegisterCode' => self::PAGE.'/patients/code', 'agree' => self::PAGE.'/patients/verify', 'family' => self::PAGE.'/patients/family',
            ],
        ]);
    }

    public function lookUp(LookUpRequest $request, LookUpPatient $lookUp): RedirectResponse
    {
        $this->steps->forget($request);
        $this->steps->lookedUp($request, $request->phone(), $lookUp->handle(AccountPages::user($request), $request->phone()));

        return self::back();
    }

    public function startOver(Request $request): RedirectResponse
    {
        $this->steps->forget($request);

        return self::back();
    }

    public function sendCode(Request $request, AskAssistCode $codes): RedirectResponse
    {
        $state = $this->steps->state($request);
        if ($state === [] || ! $state['match']) {
            return self::lookUpFirst();
        }
        $codes->send(AccountPages::user($request), $state['phone'], $state['locale']);
        $this->steps->codeSent($request);

        return self::back();
    }

    public function checkCode(CodeRequest $request, HelpedPeople $helped, AskAssistCode $codes, OpenAssistSession $open): RedirectResponse
    {
        $state = $this->steps->state($request);
        if ($state === [] || $state['step'] !== HelpSteps::CODE) {
            return self::lookUpFirst();
        }
        $worker = AccountPages::user($request);
        $check = $codes->verify($worker, $state['phone'], (string) $request->validated('code'));
        if (! $check->passed || $check->codeId === null) {
            throw $check->problem();
        }
        $people = self::choices($helped, $worker, $state['phone']);
        if (count($people) === 1) {
            return $this->open($request, $open, $check->codeId, $people[0]->id);
        }
        $this->steps->proved($request, $check->codeId);

        return self::back();
    }

    public function pick(Request $request, OpenAssistSession $open): RedirectResponse
    {
        $input = $request->validate(['person' => ['required', 'uuid']]);
        $state = $this->steps->state($request);

        return $state === [] || $state['step'] !== HelpSteps::PICK || $state['code_id'] === null
            ? self::lookUpFirst()
            : $this->open($request, $open, $state['code_id'], strtolower((string) $input['person']));
    }

    public function end(Request $request, string $session, EndAssistSession $end): RedirectResponse
    {
        $end->byWorker(AccountPages::user($request), strtolower($session));
        // The phone goes to the next patient: the back key must show nothing of this one.
        Inertia::clearHistory();

        return self::back();
    }

    private function open(Request $request, OpenAssistSession $open, string $codeId, string $personId): RedirectResponse
    {
        try {
            $open->handle(AccountPages::user($request), $codeId, $personId);
        } catch (BookingProblem) {
            $this->steps->forget($request);

            return self::lookUpFirst();
        }
        $this->steps->forget($request);

        return self::back();
    }

    /** @return list<HelpedPerson> */
    private static function choices(HelpedPeople $helped, User $worker, string $phone): array
    {
        return $helped->choices($worker, BlindIndex::of(BlindIndex::PHONE, $phone));
    }

    /**
     * What the worker typed, for the patient to look at before they agree.
     *
     * @param  array<string, string|null>  $person
     * @return array{person: array{name: string, birthDate: string, sex: string, upazilaId: string|null, preferredLanguage: string}}
     */
    private static function typed(array $person): array
    {
        return ['person' => [
            'name' => (string) ($person['display_name'] ?? ''), 'birthDate' => (string) ($person['birth_date'] ?? ''), 'sex' => (string) ($person['sex'] ?? ''),
            'upazilaId' => $person['upazila_id'] ?? null, 'preferredLanguage' => (string) ($person['preferred_language'] ?? 'bn'),
        ]];
    }

    private static function lookUpFirst(): RedirectResponse
    {
        return self::back()->with(AuthProblem::FLASH, ['code' => 'look_up_first', 'minutes' => null, 'triesLeft' => null]);
    }

    private static function back(): RedirectResponse
    {
        return redirect(PublicUrl::to(self::PAGE), 303);
    }
}
