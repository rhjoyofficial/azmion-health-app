<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Family;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\Profile\ComputeCompleteness;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Accounts\Support\BirthDateTries;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\FamilySight;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Relationship;
use App\Modules\Accounts\Support\RelationshipAges;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adds a dependant of any age to a family (plan-WP-08 decision 13, FR-ACC-03): the person without a login, the member
 * row, the sign-up consent the adult ticks for them, and at or over the own-account age the declaration that they agreed.
 * That tick also says they agreed to the other adults of the family, whose names stood beside it (FamilySight). With no group named, the actor's first group is made in the same transaction (decision 11). All or nothing.
 */
final class AddDependant
{
    public const string DECLARATION = 'dependant_permission';

    public function __construct(
        private readonly Families $families,
        private readonly CreateFamilyGroup $createGroup,
        private readonly PersonAccess $access,
        private readonly BirthDate $birthDate,
        private readonly ComputeCompleteness $completeness,
        private readonly ConsentRows $consent,
        private readonly RecordConsent $record,
        private readonly FamilySight $sight,
        private readonly RelationshipAges $ages,
        private readonly BirthDateTries $tries,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string|null  $groupId  null: the actor holds no group yet
     * @param  array<string, string|null>  $fields  column => value of the profile fields, checked by the Form Request; birth_date is Y-m-d
     * @param  array<array-key, mixed>  $ticks
     * @param  array<array-key, mixed>  $versions
     * @param  string|null  $shownLocale  the language of the texts the form showed; null: the one of the request
     * @param  string|null  $codeId  the code that the actor read out to a health worker, the proof of what they said (plan-WP-24 decision 27)
     * @param  list<string>  $seenBy  the rows of the other adults whose names the form showed
     * @return array{person: Person, groupId: string}
     */
    public function handle(User $actor, ?string $groupId, array $fields, Relationship $relationship, array $ticks, array $versions, bool $declared, ?string $shownLocale = null, ?string $codeId = null, array $seenBy = []): array
    {
        $birth = CarbonImmutable::parse((string) $fields['birth_date'], 'UTC');
        $this->birthDate->assertPossible($birth);
        $needsDeclaration = $this->birthDate->hasOwnAccountAge($birth);
        if ($groupId !== null) {
            $this->families->manager($actor, $groupId);
        }

        // One id for every attempt: a request acts for one person only, so a retry must not make another one (review L2).
        $personId = (string) Str::uuid7();

        return DB::transaction(function () use ($actor, $groupId, $birth, $personId, $fields, $relationship, $ticks, $versions, $declared, $needsDeclaration, $shownLocale, $codeId, $seenBy): array {
            $texts = $this->consent->held($shownLocale, ...ConsentStatus::SIGN_UP_KEYS, ...($needsDeclaration ? [self::DECLARATION] : []));
            $documents = $texts->except(self::DECLARATION);
            $this->consent->assertTicked($documents, $ticks, $versions);
            $declaration = $texts->get(self::DECLARATION);
            if ($declaration !== null) {
                if (! $declared) {
                    throw new AccountsProblem('declaration_required', 422, 'declaration');
                }
                ConsentRows::assertVersion($declaration, $versions);
            }

            $groupId ??= $this->createGroup->handle($actor)->id;
            $this->families->lock($groupId);
            // Read again under the lock: the actor may have been removed while this request waited for it.
            $this->families->manager($actor, $groupId);

            $holder = (string) FamilyMember::query()->where('family_group_id', $groupId)->where('member_role', 'holder')->whereNull('left_at')->value('person_id');
            // Who is not the holder learns something from a refusal. A health worker has one date for each code of the holder.
            $isCounted = $codeId === null && Person::query()->whereKey($holder)->value('user_id') !== $actor->id;
            if ($isCounted) {
                $this->tries->assertOpen($actor->id, $holder);
            }
            // With a code a health worker sends the form for the holder, and it is the worker who reads the answer.
            if (! in_array($relationship, $this->ages->allowed($birth, $holder, $codeId === null ? $actor->id : null), true)) {
                if ($isCounted) {
                    $this->tries->count($actor->id, $holder, $birth->format('Y-m-d'));
                }
                throw new AccountsProblem('relationship_age', 422, 'relationship');
            }

            $named = $declaration === null ? null : FamilySight::assertShown($this->sight->others($actor, $groupId), $seenBy, 'declaration');

            $now = $this->clock->now();
            $person = new Person;
            $person->forceFill([...$fields, 'id' => $personId, 'user_id' => null, 'created_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now]);
            $person->forceFill(['completeness_pct' => $this->completeness->handle($person)['pct']])->save();
            $member = $this->families->mapped(fn (): FamilyMember => FamilyMember::query()->create([
                'family_group_id' => $groupId, 'person_id' => $person->id, 'member_role' => 'dependant', 'relationship' => $relationship->value,
                'can_manage_dependants' => false, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]));

            // From here the actor manages the person: every row below says who was acted for.
            $this->access->authorize($actor, $person->id, Scope::Manage);
            $this->audit->audit('person.created', $person, after: ['own_profile' => false]);
            $this->audit->audit('family_member.added', $member, after: ['member_role' => 'dependant', 'relationship' => $relationship->value]);
            $method = $codeId === null ? 'in_app_tick' : 'patient_otp';
            foreach ($documents as $key => $doc) {
                $this->record->handle($person->id, $doc, ($ticks[$key] ?? null) === true ? 'given' : 'withdrawn', $method, 'dependant', $actor, proofRef: $codeId);
            }
            if ($declaration !== null) {
                $this->record->handle($person->id, $declaration, 'given', $method, 'dependant', $actor, proofRef: $codeId, seenBy: $named);
            }
            $this->families->syncRoles($groupId);

            return ['person' => $person, 'groupId' => $groupId];
        }, 2);
    }
}
