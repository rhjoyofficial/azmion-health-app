<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\SignInGates;
use App\Models\User;
use App\Modules\Accounts\Actions\Profile\ComputeCompleteness;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Support\AuthProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * The login of a new patient with the role PAT and the person it belongs to: the part that a sign-up on one's own phone (RegisterPatient) and
 * one beside a health worker (RegisterHelpedPatient) share. The number is one that a code has proved. The caller holds the transaction and turns
 * the refusal of the unique index into `number_taken`.
 */
final readonly class MakePatientLogin
{
    public function __construct(
        private SignInGates $gates,
        private BirthDate $birthDate,
        private ComputeCompleteness $completeness,
        private GrantRole $grantRole,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, string|null>  $fields  column of `persons` => value; birth_date is Y-m-d
     * @param  array<string, mixed>  $login  more columns of `users`
     * @param  array<string, mixed>  $said  more of the audit row: where, and by whom it was typed
     * @return array{User, Person}
     *
     * @throws AuthProblem|ValidationException number_taken; too young for an account
     */
    public function handle(string $phone, string $phoneHash, array $fields, array $login = [], array $said = [], ?string $personId = null): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a login and its person are made together');
        }
        $this->birthDate->assertOwnAccountAge(CarbonImmutable::parse((string) $fields['birth_date'], 'UTC'));
        if (! $this->gates->mayRegister($phoneHash)) {
            throw new AuthProblem('number_taken', 409);
        }

        $user = new User;
        $user->forceFill([
            'id' => $user->newUniqueId(),
            'account_kind' => 'patient',
            'phone_enc' => $phone,
            'phone_hash' => $phoneHash,
            'locale' => $fields['preferred_language'],
            'two_factor_required' => false,
            'status' => 'active',
            'consent_check_due' => false,
            ...$login,
        ])->save();
        $this->audit->audit('account.registered', $user, after: ['account_kind' => 'patient', ...$said]);
        $this->grantRole->handle($user, 'PAT');

        $person = new Person;
        $person->forceFill([...$fields, 'id' => $personId ?? (string) Str::uuid7(), 'user_id' => $user->id, 'created_by' => $user->id]);
        $person->forceFill(['completeness_pct' => $this->completeness->handle($person)['pct']])->save();
        $this->audit->audit('person.created', $person, after: ['own_profile' => true]);

        return [$user, $person];
    }
}
