<?php

declare(strict_types=1);

use App\Core\Phone\BdPhone;
use App\Models\User;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Support\Http\Requests\FileComplaintRequest;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\ComplaintReaders;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\ComplaintFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\SupportFixtures;

/*
 * Who of ours lists and who reads a complaint (plan-WP-15 decision 30, T13): each role with each kind of case, and nobody their own.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->patient = SupportFixtures::patient();
});

/** @return array{0: bool, 1: bool} [stands in the list, can be opened] */
function wp15bReads(User $staff, Complaint $complaint): array
{
    app()->forgetScopedInstances();
    $readers = app(ComplaintReaders::class);

    return [$readers->listed($staff)->whereKey($complaint->id)->exists(), $readers->readable($staff)->whereKey($complaint->id)->exists()];
}

it('shows each role what the table of decision 30 says', function (string $kind, array $table): void {
    $case = $kind === 'contact page' ? ComplaintFixtures::fromContactPage(SupportFixtures::staff(['ADM'], 'Opened It'))
        : ComplaintFixtures::filed($this->patient, in_array($kind, ['staff_conduct', 'privacy'], true) ? $kind : 'technical', $kind === 'clinical');

    foreach (['ADM', 'OPS', 'ML', 'FIN', 'APR'] as $role) {
        expect(wp15bReads(SupportFixtures::staff([$role], "One {$role}"), $case))->toBe($table[$role] ?? [false, false], "{$kind}, {$role}");
    }
})->with([
    'an ordinary one' => ['ordinary', ['ADM' => [true, true], 'OPS' => [true, true]]],
    'about a treatment' => ['clinical', ['ADM' => [true, true], 'OPS' => [true, false], 'ML' => [true, true]]],
    'about one of our people' => ['staff_conduct', ['ADM' => [true, true]]],
    'about privacy' => ['privacy', ['ADM' => [true, true]]],
    'from the contact page' => ['contact page', ['ADM' => [true, true], 'OPS' => [true, false], 'ML' => [true, true]]],
]);

it('has the same roles as the guard of the database', function (): void {
    $source = (string) DB::scalar("SELECT prosrc FROM pg_proc WHERE proname = 'complaint_statements_insert_guard'");
    expect(preg_match('/may := (CASE.*?END);/s', $source, $found))->toBe(1);
    foreach (FileComplaintRequest::TOPICS as $topic) {
        foreach ([[false, false], [true, false], [false, true], [true, true]] as [$clinical, $contact]) {
            $theirs = DB::scalar("SELECT array_to_string({$found[1]}, ',') FROM (SELECT ?::text AS category, ?::boolean AS clinical, ?::uuid AS contact_message_id) AS c",
                [$topic, $clinical ? 'true' : 'false', $contact ? '01944444-0000-7000-8000-000000000001' : null]);
            expect(implode(',', ComplaintReaders::roles($topic, $clinical, $contact)))->toBe($theirs, $topic);
        }
    }
});

it('shows a supervisor the cases of the shifts they ran, and no others', function (): void {
    [$booking] = ComplaintFixtures::visit($this->patient);
    $shift = CalendarFixtures::shift([CalendarFixtures::doctor()], '2027-01-14 10:00', '2027-01-14 14:00');
    $boss = FlowsFixtures::login(['DOC', 'SUP']);
    DB::table('doctors')->where('id', DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('role', 'supervisor')->value('doctor_id'))->update(['user_id' => $boss->id]);
    $before = ComplaintFixtures::filed($this->patient, 'no_show', visit: $booking->id);
    expect(wp15bReads($boss, $before))->toBe([false, false]);

    QueueEntry::factory()->create(['booking_id' => $booking->id, 'duty_shift_id' => $shift]);
    $private = ComplaintFixtures::filed($this->patient, 'privacy', visit: $booking->id);
    expect(wp15bReads($boss, $before))->toBe([true, true])
        ->and(wp15bReads($boss, $private))->toBe([false, false])
        ->and(wp15bReads($boss, ComplaintFixtures::filed($this->patient)))->toBe([false, false])
        // The seat alone is not enough: a doctor who is suspended runs no shift.
        ->and(Doctor::query()->where('user_id', $boss->id)->update(['status' => 'suspended', 'is_bookable' => false]))->toBe(1)
        ->and(wp15bReads($boss, $before))->toBe([false, false]);
});

it('hides a case from its party a second after it was filed, also with another login on the same number', function (): void {
    [$booking, $doctor] = ComplaintFixtures::visit($this->patient);
    $lead = SupportFixtures::staff(['ML', 'ADM'], 'Dr. Lead');
    $case = ComplaintFixtures::filed($this->patient, 'doctor_conduct', true, $booking->id);
    expect(wp15bReads($lead, $case))->toBe([true, true]);

    DB::table('users')->where('id', $lead->id)->update(['phone_hash' => DB::table('users')->where('id', $doctor->id)->value('phone_hash'), 'phone_enc' => DB::table('users')->where('id', $doctor->id)->value('phone_enc')]);
    expect(wp15bReads($lead, $case))->toBe([false, false]);
    SupportFixtures::get($lead, "/admin/complaints/{$case->id}")->assertNotFound();
    expect(SupportFixtures::page($lead, '/admin/complaints')['list']['data'])->toBe([])
        ->and(SupportFixtures::post($lead, "/admin/complaints/{$case->id}/take")->getStatusCode())->toBe(404)
        ->and(SupportFixtures::get($lead, '/admin/complaints/list?year=2027')->streamedContent())->not->toContain($case->number);
});

it('gives the list to operations without an address for what they may not open', function (): void {
    $office = SupportFixtures::staff();
    $clinical = ComplaintFixtures::filed($this->patient, 'prescription', true);
    $ordinary = ComplaintFixtures::filed($this->patient);
    $rows = array_column(SupportFixtures::page($office, '/admin/complaints')['list']['data'], 'url', 'number');

    expect($rows)->toBe([$clinical->number => null, $ordinary->number => "/admin/complaints/{$ordinary->id}"]);
    SupportFixtures::get($office, "/admin/complaints/{$clinical->id}")->assertNotFound();
    expect(json_encode(SupportFixtures::page($office, '/admin/complaints')))->not->toContain('laughed')->not->toContain('Rahima');
});

it('has no door for anybody else', function (): void {
    $case = ComplaintFixtures::filed($this->patient);
    foreach ([['FIN'], ['CE']] as $roles) {
        $other = AccessFixtures::staff($roles, 'Somebody Else');
        SupportFixtures::get($other, '/admin/complaints')->assertForbidden();
        SupportFixtures::get($other, "/admin/complaints/{$case->id}")->assertForbidden();
    }
    SupportFixtures::get(FlowsFixtures::login(['DOC']), '/console/shift-complaints')->assertForbidden();
    SupportFixtures::get($this->patient, '/admin/complaints')->assertForbidden();
});

it('writes down each opening, and each look at the number', function (): void {
    $office = SupportFixtures::staff();
    $case = ComplaintFixtures::filed($this->patient);
    $page = SupportFixtures::page($office, "/admin/complaints/{$case->id}")['complaint'];
    expect($page['words'])->toBe(ComplaintFixtures::WORDS)->and($page['phone'])->toBe(BdPhone::mask((string) $this->patient->phone_enc))
        ->and(DB::table('access_logs')->where('person_id', $case->person_id)->where('user_id', $office->id)->count())->toBe(1);

    SupportFixtures::post($office, "/admin/complaints/{$case->id}/number")->assertOk()->assertJson(['phone' => $this->patient->phone_enc]);
    expect(DB::table('audit_logs')->where('action', 'support.number_shown')->count())->toBe(1);
});

it('gives the regulator a list without a name', function (): void {
    $office = SupportFixtures::staff(['ADM'], 'Ada Admin');
    $case = ComplaintFixtures::answered($office, ComplaintFixtures::filed($this->patient));
    $this->clock->advance('1 day');
    $file = SupportFixtures::get($office, '/admin/complaints/list?year=2027')->assertOk()->streamedContent();

    expect($file)->toBe("number,topic,received,first_answer,answered,days,reopened\n{$case->number},technical,2027-01-15,2027-01-15,2027-01-15,0,0\n");
});
