<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Notify\Models\Notification;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Admin\Actions\Incidents\MoveIncident;
use App\Modules\Admin\Actions\Incidents\ReportIncident;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Support\IncidentKind;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\Foundation\Models\EmergencyAccess;
use App\Modules\Support\Actions\Notices\NoticeAddresses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ComplaintFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SupportFixtures;

uses(RefreshDatabase::class);

/* A severe incident is told at once (plan-WP-24 decision 16): to the admins and the medical lead, in the app and by SMS, without what happened. */

const ALARM24 = 'The patient fainted after the wrong medicine.';

beforeEach(function (): void {
    SupportFixtures::boot();
    $this->lead = AccessFixtures::staff(['ML'], 'Lina Lead');
    $this->admin = AccessFixtures::staff(['ADM'], 'Nadia Office');
    $this->office = AccessFixtures::staff(['OPS'], 'Omar Office');
    $this->report = function (string $severity, ?User $by = null): Incident {
        app()->forgetScopedInstances();
        SupportFixtures::in($by ?? $this->office);
        $incident = app(ReportIncident::class)->handle($by ?? $this->office, IncidentKind::Medication, IncidentSeverity::from($severity), ALARM24, null);
        ComplaintFixtures::settle();

        return $incident;
    };
    $this->told = fn (): array => DB::table('notifications')->where('template_key', 'staff.incident_waits')->orderBy('user_id')->pluck('user_id')->all();
    $this->texts = fn (): array => array_map(fn (string $sealed): string => (string) decrypt($sealed, false), DB::table('message_logs')->where('template_key', 'staff.incident_waits')->where('channel', 'sms')->pluck('body_enc')->all());
});

it('tells the admins and the medical lead of a severe one and of a death, in the app and by SMS, without what happened', function (string $severity): void {
    $incident = ($this->report)($severity);
    $rows = DB::table('notifications')->where('template_key', 'staff.incident_waits')->get();

    expect(($this->told)())->toEqualCanonicalizing([$this->lead->id, $this->admin->id])->and(($this->texts)())->toHaveCount(2)
        ->and(implode(' ', ($this->texts)()).print_r($rows->all(), true))->not->toContain('faint')->not->toContain($incident->number)->not->toContain('severe')->not->toContain('died');
})->with(['severe', 'death']);

it('tells nobody of a lesser one, unless the setting says so', function (): void {
    ($this->report)('moderate');
    expect(($this->told)())->toBe([]);
    app(SettingsService::class)->asSystem()->set('incidents.tell_at_once', ['moderate', 'severe', 'death'], SettingScope::global(), 'we want to know');
    ($this->report)('moderate');
    expect(($this->told)())->toHaveCount(2);
});

it('tells them when it turns out that bad later, and only the first time', function (): void {
    $raise = function (Incident $incident, string $to): void {
        app()->forgetScopedInstances();
        SupportFixtures::in($this->lead);
        app(MoveIncident::class)->raise($this->lead, $incident->id, ETag::of('incidents', $incident->id), IncidentSeverity::from($to), 'The patient died on Thursday.');
        ComplaintFixtures::settle();
    };
    $incident = ($this->report)('low');
    $raise($incident, 'moderate');
    expect(($this->told)())->toBe([]);
    $raise($incident, 'severe');
    expect(($this->told)())->toEqualCanonicalizing([$this->lead->id, $this->admin->id])->and(($this->texts)())->toHaveCount(2)
        ->and(implode(' ', ($this->texts)()))->not->toContain('died');
    // Whoever joined since is not told of the second time either.
    AccessFixtures::staff(['ADM'], 'Nila New');
    $raise($incident, 'death');
    expect(($this->told)())->toHaveCount(2);
});

it('rings once for a double press, and stands on the desk and in the list with the new value', function (): void {
    $incident = ($this->report)('low');
    $other = ($this->report)('low');
    $url = "/admin/incidents/{$incident->id}/raise";
    $list = fn (string $filter): array => array_column(SupportFixtures::page($this->admin, "/admin/incidents?filter[{$filter}")['incidents']['data'], 'number');
    $data = ['version' => ETag::of('incidents', $incident->id), 'severity' => 'severe', 'note' => 'The patient came to a hospital.'];
    expect($list('waits]=1'))->toBe([]);
    SupportFixtures::post($this->lead, $url, $data)->assertSessionHasNoErrors();
    SupportFixtures::post($this->lead, $url, $data);
    SupportFixtures::post($this->lead, $url, [...$data, 'version' => ETag::of('incidents', $incident->id)])->assertSessionHasErrors('form');
    ComplaintFixtures::settle();

    expect(($this->told)())->toHaveCount(2)->and(DB::table('incident_events')->where('incident_id', $incident->id)->count())->toBe(2)
        ->and($list('waits]=1'))->toBe([$incident->number])->and($list('severity]=severe'))->toBe([$incident->number])->and($list('severity]=low'))->toBe([$other->number]);
});

it('leads to the incident', function (): void {
    $incident = ($this->report)('severe');
    $notice = Notification::query()->where('template_key', 'staff.incident_waits')->where('user_id', $this->lead->id)->sole();

    expect(app(NoticeAddresses::class)->of('admin', [$notice]))->toBe([$notice->id => "/admin/incidents/{$incident->id}"]);
});

it('tells no one whom it is about, and everybody when nobody else is left', function (): void {
    // The lead has a login as a patient on the same phone.
    [$login, $patient] = PeopleFixtures::patient();
    $this->lead->forceFill($login->only(['phone_enc', 'phone_hash']))->save();
    SupportFixtures::in($this->office);
    $about = fn () => app(ReportIncident::class)->ofEmergencyAccess($this->office, IncidentSeverity::Severe, ALARM24, $patient->id, EmergencyAccess::factory()->create(['person_id' => $patient->id])->id);
    $about();
    expect(($this->told)())->toBe([$this->admin->id]);

    $this->admin->forceFill(['status' => 'suspended'])->save();
    app()->forgetScopedInstances();
    $about();
    expect(array_count_values(($this->told)()))->toEqual([$this->admin->id => 1, $this->lead->id => 1]);
});
