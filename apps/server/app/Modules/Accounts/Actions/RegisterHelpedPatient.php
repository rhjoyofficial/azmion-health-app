<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Core\Audit\AuditContext;
use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Accounts\Actions\Family\AddDependant;
use App\Modules\Accounts\Actions\Family\CreateFamilyGroup;
use App\Modules\Accounts\Actions\Support\MakePatientLogin;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\FamilyLists;
use App\Modules\Accounts\Support\FamilyNames;
use App\Modules\Accounts\Support\HelpedPeople;
use App\Modules\Accounts\Support\HelpedPerson;
use App\Modules\Accounts\Support\Relationship;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\UsedCode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The patient beside a health worker (plan-WP-24 decision 27, RT-43). A number without an account becomes the login of the patient; on a number
 * that has one, the person joins the family of its holder. The code that the owner of the phone read out is the proof of every consent.
 *
 * The worker sets no PIN and knows none. The login has the mark that a new PIN is due, so the first sign-in on the patient's own phone leads to
 * the page that sends a code to that phone and asks for a PIN; until then nothing opens it.
 */
final readonly class RegisterHelpedPatient
{
    public function __construct(
        private HelpedPeople $helped,
        private MakePatientLogin $make,
        private RecordConsentTicks $ticks,
        private ConsentRows $texts,
        private AddDependant $dependant,
        private CreateFamilyGroup $createGroup,
        private FamilyLists $families,
        private AuditContext $context,
    ) {}

    /**
     * Before the code is looked at, so that a forgotten tick costs no code.
     *
     * @param  array{ticks: array<string, bool>, versions: array<string, int>, shown: string}  $consent
     *
     * @throws AccountsProblem consent_tick_required (422), consent_text_changed (409)
     */
    public function assertTicked(array $consent): void
    {
        $this->texts->assertTicked($this->texts->held($consent['shown'], ...ConsentStatus::SIGN_UP_KEYS), $consent['ticks'], $consent['versions']);
    }

    /**
     * Whose family the person joins. Null: the number has no account. Ask it only after the code was right.
     *
     * @throws AuthProblem help_own_family: the number of the worker or of somebody near them
     */
    public function familyOf(User $worker, string $phoneHash): ?HelpedPerson
    {
        return $this->holder($phoneHash) === null ? null : $this->helped->choices($worker, $phoneHash)[0] ?? throw new AuthProblem('help_own_family', 409);
    }

    /**
     * Inside the transaction of the caller, which holds the code.
     *
     * @param  array<string, string|null>  $fields  column of `persons` => value
     * @param  array{ticks: array<string, bool>, versions: array<string, int>, shown: string}  $consent
     * @param  array{relationship: Relationship, declared: bool, version: int|null, seenBy: list<string>}|null  $family  what the holder said about the person; null: not asked yet
     * @return string|null the person; null: the number has an account, and its holder must say who the person is to them
     *
     * @throws AuthProblem|AccountsProblem help_new_code: the number got an account since the code was sent, or lost it
     */
    public function handle(User $worker, UsedCode $code, string $phone, array $fields, array $consent, ?array $family): ?string
    {
        $hasAccount = $this->familyOf($worker, $code->phoneHash) !== null;
        // The yes was to what the text of the code said. The number changed since then: a new code must ask again.
        if ($code->asksFor !== ($hasAccount ? 'family' : 'register')) {
            throw new AuthProblem('help_new_code', 409);
        }
        if (! $hasAccount) {
            return $this->ownLogin($code, $phone, $fields, $consent);
        }
        $holder = $this->holder($code->phoneHash);
        if ($family === null || $holder === null) {
            return null;
        }
        $versions = $consent['versions'] + ($family['version'] === null ? [] : [AddDependant::DECLARATION => $family['version']]);
        $group = $this->families->heldGroup($holder)
            ?? $this->createGroup->handle($holder, FamilyNames::madeUp($this->helped->choices($worker, $code->phoneHash)[0]->name, $consent['shown']));

        return $this->dependant->handle($holder, $group->id, $fields, $family['relationship'], $consent['ticks'], $versions, $family['declared'], $consent['shown'], $code->id, $family['seenBy'])['person']->id;
    }

    /**
     * @param  array<string, string|null>  $fields
     * @param  array{ticks: array<string, bool>, versions: array<string, int>, shown: string}  $consent
     */
    private function ownLogin(UsedCode $code, string $phone, array $fields, array $consent): string
    {
        $personId = (string) Str::uuid7();
        $this->context->setActingForPersonId($personId);
        try {
            // A savepoint: another request may have made the login a moment ago.
            return DB::transaction(function () use ($code, $phone, $fields, $consent, $personId): string {
                [$login] = $this->make->handle($phone, $code->phoneHash, $fields, ['pin_reset_required' => true], ['surface' => 'admin'], $personId);
                $this->ticks->handle($login, $personId, $consent['ticks'], $consent['versions'], $consent['shown'], 'signup', $this->context->deviceSessionId(), $code->id);

                return $personId;
            });
        } catch (UniqueConstraintViolationException) {
            throw new AuthProblem('help_new_code', 409);
        }
    }

    private function holder(string $phoneHash): ?User
    {
        return User::query()->where('phone_hash', Bytea::literal($phoneHash))->where('account_kind', 'patient')->where('status', 'active')->first();
    }
}
