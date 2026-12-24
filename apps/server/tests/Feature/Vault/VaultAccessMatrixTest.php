<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultRight;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\DeletionFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/*
 * plan-WP-18 decision 4: who may do what in a person's vault, cell by cell. The cells about values and alerts, and the
 * column of the duty doctor, come with 18b.
 */

const VAM_ALL_RIGHTS = ['Read', 'Original', 'Upload', 'Change', 'Share'];

/** The rights each kind of visitor has; a kind that is not named has none. */
const VAM_RIGHTS = [
    'own' => ['Read', 'Original', 'Upload', 'Change', 'Share'],
    'family manager' => ['Read', 'Original', 'Upload', 'Change', 'Share'],
    'caregiver with vault_all' => ['Read', 'Upload'],
    'adult with a family share' => ['Read'],
];

const VAM_BASES = [
    'own' => 'own', 'family manager' => 'family_manager', 'caregiver with vault_all' => 'caregiver', 'adult with a family share' => 'shared',
];

const VAM_ROLES = ['own' => 'PAT', 'family manager' => 'FAD', 'caregiver with vault_all' => 'CG', 'adult with a family share' => 'FAD'];

/** @return array<string, array{0: string, 1: string, 2: bool}> every cell of the table */
function vamCells(): array
{
    $cells = [];
    foreach (VaultFixtures::VISITORS as $kind) {
        foreach (VAM_ALL_RIGHTS as $right) {
            $cells["{$kind}: {$right}"] = [$kind, $right, in_array($right, VAM_RIGHTS[$kind] ?? [], true)];
        }
    }

    return $cells;
}

function vamAccess(): VaultAccess
{
    app()->forgetScopedInstances();

    return app(VaultAccess::class);
}

beforeEach(function (): void {
    $this->clock = VaultFixtures::boot();
});

it('gives each visitor exactly the rights of the table, on the vault and on an item', function (string $kind, string $name, bool $allowed): void {
    $right = VaultRight::{$name};
    [$viewer, $person] = VaultFixtures::visitor($kind);
    $item = VaultFixtures::item($person);
    $basis = $allowed ? VAM_BASES[$kind] : null;

    expect(vamAccess()->basis($viewer, $person->id, $right)?->value)->toBe($basis)
        ->and(vamAccess()->itemBasis($viewer, $item, $right)?->value)->toBe($basis);

    if (! $allowed) {
        expect(fn () => vamAccess()->authorize($viewer, $person->id, $right))->toThrow(NotFoundHttpException::class)
            ->and(fn () => vamAccess()->authorizeItem($viewer, $item, $right))->toThrow(NotFoundHttpException::class);

        return;
    }

    $access = vamAccess();
    expect($access->authorizeItem($viewer, $item, $right)->value)->toBe($basis)
        ->and(app(AuditContext::class)->actorRole())->toBe(VAM_ROLES[$kind])
        ->and(app(AuditContext::class)->actingForPersonId())->toBe(in_array($basis, ['family_manager', 'caregiver'], true) ? $person->id : null);
})->with(vamCells());

it('knows no right that is missing in the table', function (): void {
    expect(array_column(VaultRight::cases(), 'name'))->toBe(VAM_ALL_RIGHTS);
});

it('gives nobody any right on a person who is switched off, and all of it back when the request ends (CR-28)', function (string $kind): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    $item = VaultFixtures::item($person);
    $request = DeletionFixtures::off($person);
    $rights = fn (): array => array_values(array_filter(
        array_map(fn (VaultRight $right): ?string => vamAccess()->itemBasis($viewer, $item, $right) === null ? null : $right->name, VaultRight::cases()),
    ));

    expect($rights())->toBe([]);

    DB::transaction(function () use ($request, $person): void {
        DB::table('users')->where('id', $person->user_id)->update(['closed_at' => null, 'status' => 'active']);
        $request->forceFill(['status' => 'cancelled'])->save();
    });
    expect($rights())->toBe(VAM_RIGHTS[$kind]);
})->with(array_keys(VAM_RIGHTS));

it('never shows a hidden item to anybody but the own side', function (string $kind, bool $seesHidden, bool $seesHiddenFromAnother): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    [$fromAll, $fromThem, $fromAnother] = [VaultFixtures::item($person), VaultFixtures::item($person), VaultFixtures::item($person)];
    VaultFixtures::hide($fromAll);
    VaultFixtures::hide($fromThem, $viewer);
    VaultFixtures::hide($fromAnother, PeopleFixtures::patient('Jamal Uddin')[0]);
    $sees = fn (VaultItem $item): bool => vamAccess()->itemBasis($viewer, $item, VaultRight::Read) !== null;

    expect($sees($fromAll))->toBe($seesHidden)
        ->and($sees($fromThem))->toBe($seesHidden)
        ->and($sees($fromAnother))->toBe($seesHiddenFromAnother);
})->with([
    'own' => ['own', true, true],
    'family manager' => ['family manager', true, true],
    'caregiver' => ['caregiver with vault_all', false, true],
    'adult with a share' => ['adult with a family share', false, true],
]);

it('answers a deleted item with 404, to the own side too', function (): void {
    [$viewer, $person] = VaultFixtures::visitor('own');
    $item = VaultFixtures::item($person, ['status' => 'deleted', 'deleted_at' => CarbonImmutable::now()]);

    expect(vamAccess()->itemBasis($viewer, $item, VaultRight::Read))->toBeNull()
        ->and(fn () => vamAccess()->authorizeItem($viewer, $item, VaultRight::Read))->toThrow(NotFoundHttpException::class);
});

describe('a doctor with a share', function (): void {
    beforeEach(function (): void {
        [$this->owner, $this->person] = PeopleFixtures::patient();
        [$this->doctor, $this->doctorId] = VaultFixtures::doctor();
        $this->item = VaultFixtures::item($this->person);
        $this->sees = function (VaultItem $item): bool {
            app()->forgetScopedInstances();

            return Gate::forUser($this->doctor->refresh())->allows('viewAsDoctor', $item);
        };
    });

    it('sees the shared item and no other one, and gets nothing on the patient side', function (): void {
        $other = VaultFixtures::item($this->person);
        VaultFixtures::shareWithDoctor($this->item, $this->doctorId);

        expect(($this->sees)($this->item))->toBeTrue()
            ->and(($this->sees)($other))->toBeFalse();
        foreach (VaultRight::cases() as $right) {
            expect(vamAccess()->itemBasis($this->doctor, $this->item, $right))->toBeNull();
        }
    });

    it('answers every no as not found', function (): void {
        expect(Gate::forUser($this->doctor)->inspect('viewAsDoctor', $this->item)->status())->toBe(404);
    });

    it('sees nothing once the reason is gone', function (Closure $end): void {
        $grant = VaultFixtures::shareWithDoctor($this->item, $this->doctorId, CarbonImmutable::now()->addDay());
        expect(($this->sees)($this->item))->toBeTrue();

        $end->call($this, $grant);

        expect(($this->sees)($this->item->refresh()))->toBeFalse();
    })->with([
        'the window has passed' => [fn () => $this->clock->advance('24 hours')],
        'the share was stopped' => [fn (string $grant) => DB::table('access_grants')->where('id', $grant)->update(['revoked_at' => CarbonImmutable::now()])],
        'the item is hidden from everyone' => [fn () => VaultFixtures::hide($this->item)],
        'the item is hidden from this doctor' => [fn () => VaultFixtures::hide($this->item, $this->doctor)],
        'the item is deleted' => [fn () => $this->item->update(['status' => 'deleted', 'deleted_at' => CarbonImmutable::now()])],
        'the doctor is suspended' => [fn () => DB::table('doctors')->where('id', $this->doctorId)->update(['status' => 'suspended', 'is_bookable' => false])],
        'the person is switched off' => [fn () => DeletionFixtures::off($this->person)],
        'the person is removed' => [fn () => DB::table('persons')->where('id', $this->person->id)->update(['deleted_at' => CarbonImmutable::now()])],
    ]);

    it('is one doctor: a share with another one opens nothing', function (): void {
        VaultFixtures::shareWithDoctor($this->item, VaultFixtures::doctor()[1]);

        expect(($this->sees)($this->item))->toBeFalse();
    });
});

it('opens nothing to staff through the doctor door, whatever key they hold', function (string $role): void {
    [, $person] = PeopleFixtures::patient();
    $user = FactorsFixtures::user([$role]);

    expect(Gate::forUser($user)->allows('viewAsDoctor', VaultFixtures::item($person)))->toBeFalse();
})->with(['SUP', 'ML', 'HW', 'OPS', 'FIN', 'ADM', 'DUT']);
