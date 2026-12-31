<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Admin;

use App\Core\Crypto\BlindIndex;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\HelpedPeople;
use App\Modules\Booking\Actions\Assist\AskAssistCode;
use App\Modules\Booking\Actions\Assist\EndAssistSession;
use App\Modules\Booking\Actions\Assist\LookUpPatient;
use App\Modules\Booking\Actions\Assist\OpenAssistSession;
use App\Modules\Booking\Http\Requests\LookUpRequest;
use App\Modules\Booking\Http\Support\HelpSteps;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Requests\CodeRequest;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * The page of a health worker (plan-WP-24 decisions 20 to 22, AD-64): one number, "found" or "not found", the code the patient reads out, for
 * whom it is, and the sessions that are open. Every step reads the number from the login's own session (HelpSteps), never from the form.
 */
final readonly class HelpController
{
    private const string PAGE = '/hw';

    public function __construct(private HelpSteps $steps) {}

    public function index(Request $request, HelpedPeople $helped, Clock $clock): Response
    {
        $worker = AccountPages::user($request);
        $state = $this->steps->state($request);
        $step = $state['step'] ?? HelpSteps::LOOK;
        $open = AssistSession::query()->where('health_worker_user_id', $worker->id)->where('status', 'open')->where('expires_at', '>', $clock->now()->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get();
        $names = Person::query()->open()->whereIn('id', $open->pluck('person_id'))->pluck('display_name', 'id');

        return AuthPages::render('admin/hw/index', [
            'step' => $step,
            'lookup' => $state === [] ? null : ['match' => $state['match'], 'initials' => $state['initials']],
            'people' => $step === HelpSteps::PICK && $state !== []
                ? array_map(fn (Person $one): array => ['id' => $one->id, 'name' => (string) $one->display_name, 'isHolder' => $one->getAttribute('user_id') !== null], self::choices($helped, $worker, $state['phone']))
                : [],
            'sessions' => $open->filter(fn (AssistSession $one): bool => $names->has($one->person_id))->values()->map(fn (AssistSession $one): array => [
                'id' => $one->id, 'name' => (string) $names[$one->person_id], 'endsAt' => $one->expires_at->toIso8601ZuluString(), 'endUrl' => self::PAGE."/sessions/{$one->id}/end",
            ])->all(),
            'problem' => AuthPages::problem($request),
            'codeMinutes' => AuthPages::codeValidMinutes(),
            'actions' => [
                'lookUp' => self::PAGE.'/lookup', 'sendCode' => self::PAGE.'/sessions', 'checkCode' => self::PAGE.'/sessions/verify',
                'pick' => self::PAGE.'/sessions/person', 'startOver' => self::PAGE.'/start-over',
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

    /** @return list<Person> */
    private static function choices(HelpedPeople $helped, User $worker, string $phone): array
    {
        return $helped->choices($worker, BlindIndex::of(BlindIndex::PHONE, $phone));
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
