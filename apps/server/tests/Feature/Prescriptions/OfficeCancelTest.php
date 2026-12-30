<?php

declare(strict_types=1);

use App\Core\Http\PublicUrl;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\RxPermissions;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\PayFixtures;
use Tests\Support\RxFixtures;

/*
 * The office cancels a prescription for a doctor who is gone (plan-WP-17 decision 26): the medical lead alone. Every doctor holds the key to
 * cancel, for the own ones; that key must not open this door. The own side of the medical lead is no reason to wait: it is marked and told.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$this->consult, $this->doctor] = RxFixtures::writing();
    $this->prescription = RxFixtures::signed($this->consult);
    $this->url = "/admin/prescriptions/{$this->prescription->id}";
    $this->why = ['reason' => 'Zqxreason, and the doctor has left us'];
    $this->lines = fn (string $action): int => DB::table('audit_logs')->where('action', $action)->count();
    $this->ownSide = fn (): mixed => json_decode((string) DB::table('audit_logs')->where('action', 'prescription.cancelled')->sole()->after, true)['own_side'] ?? 'not said';
    $this->giveKey = fn (string $role): bool => DB::table('role_permissions')->insert([
        'role_id' => DB::table('roles')->where('code', $role)->value('id'),
        'permission_id' => DB::table('permissions')->where('key', RxPermissions::CANCEL)->value('id'),
    ]);
    // Nothing of a cancel has happened, and nothing says that it has.
    $this->untouched = function (): void {
        expect(Prescription::query()->findOrFail($this->prescription->id)->status)->toBe('signed')
            ->and(PrescriptionVersion::query()->where('prescription_id', $this->prescription->id)->sole()->only(['status', 'cancel_reason', 'cancelled_by', 'cancelled_at']))
            ->toBe(['status' => 'signed', 'cancel_reason' => null, 'cancelled_by' => null, 'cancelled_at' => null])
            ->and(($this->lines)('prescription.cancelled'))->toBe(0);
    };
});

it('is closed to an office role that is not the medical lead, also when that role was given the key', function (string $role): void {
    AccessFixtures::actor([$role]);
    ($this->giveKey)($role);
    RxFixtures::post("{$this->url}/cancel", $this->why)->assertForbidden();
    ($this->untouched)();
})->with(['OPS', 'FIN']);

it('is closed to the administrator and the content editor, whom the database never lets have the key', function (string $role): void {
    AccessFixtures::actor([$role]);
    expect(fn () => DB::transaction(fn () => ($this->giveKey)($role)))->toThrow(QueryException::class, 'guard');
    RxFixtures::post("{$this->url}/cancel", $this->why)->assertForbidden();
    ($this->untouched)();
})->with(['ADM', 'CE']);

it('lets the medical lead cancel, also one who is an administrator as well', function (array $roles): void {
    $lead = AccessFixtures::actor($roles);
    RxFixtures::post("{$this->url}/cancel", $this->why)->assertOk()->assertJsonPath('status', 'cancelled');
    expect(PrescriptionVersion::query()->where('prescription_id', $this->prescription->id)->sole()->cancelled_by)->toBe($lead->id)
        ->and(($this->lines)('prescription.cancelled'))->toBe(1);
})->with([[['ML']], [['ML', 'ADM']]]);

it('may be done on the own side as well, because a dangerous paper is stopped at once, and the audit line says so', function (Closure $tie): void {
    $lead = AccessFixtures::actor(['ML']);
    $tie->call($this, $lead);
    $this->get($this->url)->assertInertia(fn (Page $page) => $page->where('actions.cancel', PublicUrl::to("{$this->url}/cancel")));
    RxFixtures::post("{$this->url}/cancel", $this->why)->assertOk();
    expect(PrescriptionVersion::query()->where('prescription_id', $this->prescription->id)->sole()->cancelled_by)->toBe($lead->id)
        ->and(($this->ownSide)())->toBeTrue();
})->with([
    'they are the patient, with another login' => [function (User $lead): void {
        DB::update('UPDATE users SET (phone_enc, phone_hash) = (SELECT me.phone_enc, me.phone_hash FROM users me WHERE me.id = ?) WHERE id = ?',
            [$lead->id, Person::query()->findOrFail($this->consult->person_id)->user_id]);
    }],
    'they care for the patient' => [function (User $lead): void {
        PayFixtures::samePhone($lead, BookingFixtures::caregiver(Person::query()->findOrFail($this->consult->person_id), ['bookings']));
    }],
    'they are married to the patient' => [function (User $lead): void {
        RxFixtures::marry($lead, Person::query()->findOrFail($this->consult->person_id));
    }],
    'they paid' => [function (User $lead): void {
        $payer = User::factory()->withPhone()->create();
        Checkout::factory()->paid()->create(['person_id' => $this->consult->person_id, 'payer_user_id' => $payer->id, 'purpose_type' => 'booking', 'purpose_id' => $this->consult->booking_id]);
        PayFixtures::samePhone($lead, $payer);
    }],
    'they are the doctor who signed' => [function (User $lead): void {
        PayFixtures::samePhone($lead, $this->doctor);
    }],
]);

it('tells the other medical leads and the admins of a cancel on the own side, with the number and no word about health', function (): void {
    $of = fn (array $roles, array $over = []): string => tap(FactorsFixtures::user($roles, kind: 'staff'), static fn (User $one) => $one->forceFill($over)->save())->id;
    $told = [$of(['ML']), $of(['ADM']), $of(['ML', 'ADM'])];
    $of(['OPS']);
    $of(['ML'], ['status' => 'locked']);
    UserRole::query()->where('user_id', $of(['ADM']))->update(['revoked_at' => $this->clock->now()]);
    $lead = AccessFixtures::actor(['ML', 'ADM']);
    RxFixtures::marry($lead, Person::query()->findOrFail($this->consult->person_id));
    RxFixtures::post("{$this->url}/cancel", $this->why)->assertOk();
    RxFixtures::post("{$this->url}/cancel", $this->why)->assertOk();

    $notices = Notification::query()->where('template_key', 'staff.prescription_cancelled_own_side')->get();
    $name = Person::query()->findOrFail($this->consult->person_id)->display_name;
    expect($notices->pluck('user_id')->all())->toEqualCanonicalizing($told)
        ->and($notices->pluck('person_id')->filter()->all())->toBe([]);
    foreach ($notices as $one) {
        expect("{$one->title} {$one->body_enc}")->toContain($this->prescription->number)->not->toContain($name, 'Zqxreason', 'Fever', 'aracetamol');
    }
});

it('tells nobody when nobody else is there, and nothing at all of a cancel for a stranger', function (bool $isOwn): void {
    if (! $isOwn) {
        FactorsFixtures::user(['ADM'], kind: 'staff');
    }
    $lead = AccessFixtures::actor(['ML']);
    if ($isOwn) {
        RxFixtures::marry($lead, Person::query()->findOrFail($this->consult->person_id));
    }
    RxFixtures::post("{$this->url}/cancel", $this->why)->assertOk();

    expect(($this->ownSide)())->toBe($isOwn)
        ->and(Notification::query()->where('template_key', 'staff.prescription_cancelled_own_side')->count())->toBe(0);
})->with(['the own side, and nobody else is there' => true, 'a stranger' => false]);
