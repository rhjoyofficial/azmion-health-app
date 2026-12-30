<?php

declare(strict_types=1);

use App\Core\Phone\BdPhone;
use App\Core\Settings\Checks\AlarmPhones;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Support\Support\StaffAlarm;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\SupportFixtures;

/*
 * The page of the phones that are woken (plan-WP-15 decision 34, threat T16): a number counts only after its code was typed.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Ada Admin');
    AccessFixtures::signIn($this->admin);
});

/** @param  array<string, mixed>  $data */
function wp15bPhones(string $method, string $tail = '', array $data = []): mixed
{
    app()->forgetScopedInstances();

    return test()->{$method}("/admin/support/alarm-phones{$tail}", $data, ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'referer' => url('/admin/support/alarm-phones')]);
}

/** @return list<array<string, string>> */
function wp15bStored(): array
{
    return app(SettingsService::class)->fresh(AlarmPhones::KEY);
}

it('adds a phone after its code, and shows it masked', function (): void {
    wp15bPhones('post', data: ['name' => 'On call', 'phone' => '01711000001'])->assertSessionHasNoErrors();
    expect(wp15bStored())->toBe([]);
    wp15bPhones('post', '/confirm', ['code' => '000000'])->assertSessionHasErrors('code');
    expect(wp15bStored())->toBe([]);

    $code = FlowsFixtures::code('+8801711000001');
    wp15bPhones('post', '/confirm', ['code' => $code])->assertSessionHasNoErrors();
    expect(wp15bStored())->toBe([['name' => 'On call', 'phone' => '*******001', 'proof' => AlarmPhones::proofOf('+8801711000001')]])
        ->and(app(StaffAlarm::class)->phones())->toBe(['+8801711000001']);

    $page = json_decode((string) json_encode(OfficeFixtures::visit('/admin/support/alarm-phones')->assertOk()->viewData('page')), true)['props'];
    expect($page['phones'][0]['name'])->toBe('On call')
        ->and(json_encode($page['phones']))->not->toContain('1711000001')
        // The number stands neither in the history of the setting nor in the audit log.
        ->and(DB::table('audit_logs')->get()->map(fn (object $line): string => implode(' ', array_filter((array) $line, is_scalar(...))))->implode(' '))->not->toContain('1711000001');
    // Its code is used up.
    wp15bPhones('post', '/confirm', ['code' => $code]);
    expect(wp15bStored())->toHaveCount(1);
});

it('refuses the same phone twice, a sixth one, and what is no phone', function (): void {
    SupportFixtures::wakes(4);
    wp15bPhones('post', data: ['name' => 'Again', 'phone' => SupportFixtures::WAKES[0]])->assertSessionHasErrors('phone');
    wp15bPhones('post', data: ['name' => 'Again', 'phone' => '12345'])->assertSessionHasErrors('phone');
    wp15bPhones('post', data: ['name' => '', 'phone' => SupportFixtures::WAKES[4]])->assertSessionHasErrors('name');
    SupportFixtures::wakes(5);
    wp15bPhones('post', data: ['name' => 'Sixth', 'phone' => '01711000006'])->assertSessionHasErrors('phone');
});

it('takes the phone off that the page showed, and nobody else', function (): void {
    SupportFixtures::wakes(2);
    $phones = json_decode((string) json_encode(OfficeFixtures::visit('/admin/support/alarm-phones')->viewData('page')), true)['props']['phones'];
    wp15bPhones('delete', '/1', ['phone' => $phones[0]['phone'].'x'])->assertSessionHasErrors('form');
    wp15bPhones('delete', '/0', ['phone' => $phones[0]['phone']])->assertSessionHasNoErrors();

    expect(array_column(wp15bStored(), 'phone'))->toBe([BdPhone::mask(SupportFixtures::WAKES[1])])
        // The number itself goes with it.
        ->and(app(StaffAlarm::class)->phones())->toBe([SupportFixtures::WAKES[1]])
        ->and(DB::table('alarm_phones')->count())->toBe(1);
});

it('says when a phone belongs to one of ours who has left', function (): void {
    SupportFixtures::wakes(1);
    $left = FlowsFixtures::login(['OPS'], phone: SupportFixtures::WAKES[0]);
    User::query()->whereKey($left->id)->update(['account_kind' => 'staff', 'status' => 'locked']);
    AccessFixtures::signIn($this->admin);

    $page = json_decode((string) json_encode(OfficeFixtures::visit('/admin/support/alarm-phones')->viewData('page')), true)['props'];
    expect($page['phones'][0]['isLoginClosed'])->toBeTrue();
});

it('is for admins with a fresh second step only', function (): void {
    foreach ([['OPS'], ['ML'], ['CE']] as $roles) {
        SupportFixtures::get(AccessFixtures::staff($roles), '/admin/support/alarm-phones')->assertForbidden();
    }
    AccessFixtures::signIn($this->admin, stepUp: false);
    wp15bPhones('post', data: ['name' => 'On call', 'phone' => '01711000001']);
    expect(DB::table('otp_codes')->where('purpose', 'alarm_phone')->count())->toBe(0);
});

/** Everything that stands in these tables and in what was logged, as one text. @param  list<string>  $logged */
function wp15bEverywhere(array $logged): string
{
    $rows = [];
    foreach (['settings', 'setting_changes', 'audit_logs', 'alarm_phones', 'message_logs', 'notifications'] as $table) {
        $rows[$table] = (string) DB::scalar("SELECT coalesce(string_agg(t::text, ' '), '') FROM {$table} t");
    }

    return implode(' ', [...$rows, ...$logged]);
}

it('leaves no whole number in the setting, its history, the audit log or a log, and the page of the history shows the mask', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$logged): void {
        $logged[] = $line->message.' '.json_encode($line->context);
    });
    foreach (['01711000001' => 'On call', '01711000002' => 'Second'] as $phone => $name) {
        wp15bPhones('post', data: ['name' => $name, 'phone' => $phone])->assertSessionHasNoErrors();
        wp15bPhones('post', '/confirm', ['code' => FlowsFixtures::code('+88'.$phone)])->assertSessionHasNoErrors();
    }
    wp15bPhones('delete', '/0', ['phone' => '*******001'])->assertSessionHasNoErrors();

    $changes = DB::table('setting_changes')->where('key', AlarmPhones::KEY)->orderBy('version')->get();
    expect($changes)->toHaveCount(3)
        ->and(array_column(json_decode((string) $changes[2]->old_value, true), 'phone'))->toBe(['*******001', '*******002'])
        ->and(array_column(json_decode((string) $changes[2]->new_value, true), 'phone'))->toBe(['*******002'])
        ->and(json_decode((string) $changes[2]->new_value, true)[0]['proof'])->toBe(AlarmPhones::proofOf('+8801711000002'))
        ->and(wp15bEverywhere($logged))->not->toContain('1711000001')->not->toContain('1711000002');

    $page = json_encode(OfficeFixtures::visit('/admin/settings/support.alarm_phones/history')->assertOk()->viewData('page'));
    expect($page)->toContain('*******002')->not->toContain('1711000002');
});

it('brings no phone back from the history, and keeps one that a change still to come names', function (): void {
    SupportFixtures::wakes(0);
    foreach ([0, 1] as $n) {
        wp15bPhones('post', data: ['name' => 'On call', 'phone' => SupportFixtures::WAKES[$n]]);
        wp15bPhones('post', '/confirm', ['code' => FlowsFixtures::code(SupportFixtures::WAKES[$n])])->assertSessionHasNoErrors();
    }
    $both = wp15bStored();
    $settings = app(SettingsService::class);

    // Taken off from next week on: until then it is woken, so its number stays.
    $settings->set(AlarmPhones::KEY, [$both[1]], SettingScope::global(), 'Leaves next week', $this->clock->now()->addWeek());
    expect(DB::table('alarm_phones')->count())->toBe(2)->and(app(StaffAlarm::class)->phones())->toBe([SupportFixtures::WAKES[0], SupportFixtures::WAKES[1]]);

    $settings->set(AlarmPhones::KEY, [], SettingScope::global(), 'All off');
    $this->clock->advance('8 days');
    $settings->set(AlarmPhones::KEY, [], SettingScope::global(), 'All off for good');
    expect(DB::table('alarm_phones')->count())->toBe(0)
        ->and(fn () => $settings->set(AlarmPhones::KEY, $both, SettingScope::global(), 'Back again'))->toThrow(InvalidSettingValue::class, 'a code proves it');
});
