<?php

declare(strict_types=1);

use App\Core\Settings\Checks\AlarmPhones;
use App\Core\Settings\SettingsService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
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
    expect(wp15bStored())->toBe([['name' => 'On call', 'phone' => '+8801711000001', 'proof' => AlarmPhones::proofOf('+8801711000001')]]);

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

    expect(array_column(wp15bStored(), 'phone'))->toBe([SupportFixtures::WAKES[1]]);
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
