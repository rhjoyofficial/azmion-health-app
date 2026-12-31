<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\PersonDataMap;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\UserDataSection;
use App\Core\Settings\Checks\AlarmPhones;
use App\Models\User;
use App\Modules\Foundation\Models\StaffProfile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;

/*
 * `staff.profile` (plan-WP-25 decision 8): what a staff login's own data is, and what is emptied after it left. A login that still works
 * for us is refused, and so is one whose number the alarm at night still rings.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    $this->staff = AccessFixtures::staff(['OPS'], 'Rahima Khatun');
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->section = collect(app(PersonDataRegistry::class)->userSections())->sole(fn (UserDataSection $one): bool => $one->key() === 'staff.profile');
    $this->run = new ErasureRun('retention', 'retention.operations.years', '5', (string) Str::uuid7());
});

function w25d_approval(User $target, User $by, string $status = 'cancelled'): string
{
    $id = (string) Str::uuid7();
    DB::table('staff_approvals')->insert(['id' => $id, 'action' => 'staff_phone_change', 'target_user_id' => $target->id, 'requested_by' => $by->id,
        'payload_hash' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'new_phone_enc' => Crypt::encryptString('+8801711000999'), 'reason' => 'A new phone',
        'status' => $status, 'expires_at' => now()->addHour(), 'decided_by' => $status === 'pending' ? null : $by->id, 'decided_at' => $status === 'pending' ? null : now()]);

    return $id;
}

function w25d_left(User $user): void
{
    DB::table('user_roles')->where('user_id', $user->id)->update(['revoked_at' => now(), 'revoked_by' => test()->admin->id]);
}

it('gives a staff member their profile and the changes asked for about them, and nothing of another', function (): void {
    w25d_approval($this->staff, $this->admin);
    w25d_approval($this->admin, $this->staff);

    $data = $this->section->exportForUser($this->staff->id);
    expect($data['profile']['display_name'])->toBe('Rahima Khatun')->and($data['changes'])->toHaveCount(1)
        ->and($data['changes'][0])->toMatchArray(['action' => 'staff_phone_change', 'status' => 'cancelled'])
        ->and(json_encode($data))->not->toContain('01711000999')->not->toContain($this->admin->id);
});

it('takes the name and the asked number of somebody who left, keeps the rows, and writes a line for each', function (): void {
    $approval = w25d_approval($this->staff, $this->admin);
    $other = w25d_approval($this->admin, $this->staff);
    w25d_left($this->staff);

    $this->section->eraseForUser($this->staff->id, $this->run);

    expect(StaffProfile::query()->findOrFail($this->staff->id)->only(['display_name', 'title', 'bmdc_number']))->toBe(['display_name' => 'Former member of staff', 'title' => null, 'bmdc_number' => null])
        ->and(DB::table('staff_approvals')->where('id', $approval)->value('new_phone_enc'))->toBeNull()
        ->and(DB::table('staff_approvals')->where('id', $other)->value('new_phone_enc'))->not->toBeNull()
        ->and(StaffProfile::query()->findOrFail($this->admin->id)->display_name)->toBe('Admin One')
        ->and(DB::table('deletion_logs')->orderBy('data_type')->get(['data_type', 'record_id', 'method'])->map(fn (object $line): array => (array) $line)->all())->toBe([
            ['data_type' => 'staff_approvals', 'record_id' => $approval, 'method' => 'anonymised'],
            ['data_type' => 'staff_profiles', 'record_id' => $this->staff->id, 'method' => 'anonymised'],
        ]);

    // A second time there is nothing left to do.
    $this->section->eraseForUser($this->staff->id, $this->run);
    expect(DB::table('deletion_logs')->count())->toBe(2);
});

it('closes a change that still waits, in the words of the approvals, and empties its number too', function (): void {
    $waits = w25d_approval($this->staff, $this->admin, 'pending');
    $done = w25d_approval($this->staff, $this->admin);
    $other = w25d_approval($this->admin, $this->staff, 'pending');
    w25d_left($this->staff);

    $this->section->eraseForUser($this->staff->id, $this->run);

    $row = fn (string $id): array => (array) DB::table('staff_approvals')->where('id', $id)->first(['status', 'new_phone_enc', 'decided_by']);
    $audit = AccessFixtures::audits('staff_approval.expired');
    expect($row($waits))->toBe(['status' => 'expired', 'new_phone_enc' => null, 'decided_by' => null])
        ->and($row($done)['new_phone_enc'])->toBeNull()
        ->and($row($other)['status'])->toBe('pending')->and($row($other)['new_phone_enc'])->not->toBeNull()
        ->and($audit)->toHaveCount(1)->and($audit[0]->subject_id)->toBe($waits)
        ->and(DB::table('deletion_logs')->where('data_type', 'staff_approvals')->pluck('record_id')->all())->toEqualCanonicalizing([$waits, $done]);
});

it('refuses somebody who still has a role, and changes nothing', function (): void {
    $approval = w25d_approval($this->staff, $this->admin);

    expect(fn () => $this->section->eraseForUser($this->staff->id, $this->run))->toThrow(RuntimeException::class, 'still has a role')
        ->and(StaffProfile::query()->findOrFail($this->staff->id)->display_name)->toBe('Rahima Khatun')
        ->and(DB::table('staff_approvals')->where('id', $approval)->value('new_phone_enc'))->not->toBeNull();
});

it('refuses somebody whose number the alarm at night still rings: an admin takes it off the list first', function (): void {
    w25d_left($this->staff);
    $phone = (string) $this->staff->phone_enc;
    DB::insert("INSERT INTO alarm_phones (phone_hash, phone_enc) VALUES (decode(?, 'hex'), ?)", [AlarmPhones::proofOf($phone), Crypt::encryptString($phone)]);

    expect(fn () => $this->section->eraseForUser($this->staff->id, $this->run))->toThrow(RuntimeException::class, 'alarm')
        ->and(StaffProfile::query()->findOrFail($this->staff->id)->display_name)->toBe('Rahima Khatun');
});

it('lets the database empty the number of a decided request only, and nothing else of it', function (): void {
    $decided = w25d_approval($this->staff, $this->admin);
    $open = w25d_approval($this->staff, $this->admin, 'pending');
    $update = fn (string $id, array $values) => fn () => DB::table('staff_approvals')->where('id', $id)->update($values);

    schemaRefuses($update($decided, ['reason' => 'Another']), 'never changes again');
    schemaRefuses($update($decided, ['new_phone_enc' => 'x']), 'never changes again');
    schemaRefuses($update($decided, ['new_phone_enc' => null, 'reason' => 'Another']), 'never changes again');
    schemaRefuses($update($open, ['new_phone_enc' => null]), 'is set once');
    expect($update($decided, ['new_phone_enc' => null])())->toBe(1);
});

it('leaves no row of the map that this package owns without its eraser', function (): void {
    $open = array_filter(app(PersonDataMap::class)->rows(), fn (array $row): bool => $row['owner_wp'] === 'WP-25' && ! $row['implemented']);

    expect(array_keys($open))->toBe([])->and(app(PersonDataMap::class)->claimProblems(app(PersonDataRegistry::class)))->toBe([]);
});
