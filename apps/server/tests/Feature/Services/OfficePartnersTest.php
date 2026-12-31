<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Models\PartnerUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\ServiceFixtures as Svc;
use Tests\Support\ServicePagesContract;

uses(RefreshDatabase::class);

/*
 * The partners in the hands of the office (AD-47, AD-48; plan-WP-22 decisions 13 and 20): who looks after them, the price list, the logins,
 * the end, and our share, which two people decide.
 */

beforeEach(function (): void {
    $this->clock = Svc::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->lab = Svc::lab(['name' => 'Green Lab', 'upazila_id' => $this->person->upazila_id, 'areas_served' => [$this->person->upazila_id]]);
    $this->office = OfficeFixtures::office(['OPS'], 'Omar Office');
    Back::signIn($this->office);
});

afterEach(function (): void {
    Pay::commitChecks();
});

/** @return array<string, mixed> */
function off22_page(string $path = ''): array
{
    [$component, $props] = PeopleFixtures::page('/admin/partners'.$path);
    expect(ServicePagesContract::mismatches($component, $props))->toBe([]);

    return $props;
}

/** @param array<string, mixed> $data */
function off22_write(string $path, array $data = [], string $method = 'POST'): TestResponse
{
    app()->forgetScopedInstances();
    $id = test()->lab->id;

    $headers = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'referer' => url("/admin/partners/{$id}")];

    return $method === 'PUT' ? test()->flushHeaders()->put("/admin/partners/{$id}{$path}", $data, $headers) : test()->flushHeaders()->post("/admin/partners/{$id}{$path}", $data, $headers);
}

/** @return array{reason: string, version: string} a reason, and the version of the partner as it is now */
function off22_now(string $reason): array
{
    return ['reason' => $reason, 'version' => ETag::forModel(test()->lab)];
}

/** @param array<string, mixed> $values */
function off22_login(array $values = []): TestResponse
{
    return off22_write('/logins', ['phone' => '01711222333', 'phoneAgain' => '+880 1711-222333', 'displayName' => 'Lina Lab', 'reason' => 'They answer the orders.', ...$values]);
}

it('is a 403 for everybody who does not look after the partners, on every route', function (string $role): void {
    $staff = $role === 'PU' ? Svc::partnerLogin($this->lab) : OfficeFixtures::office([$role], 'Other Office');
    Back::signIn($staff);
    foreach (['', "/{$this->lab->id}"] as $path) {
        app()->forgetScopedInstances();
        PeopleFixtures::visit('/admin/partners'.$path)->assertForbidden();
    }
    foreach (['/pause', '/resume', '/end', '/prices', '/logins', '/share', "/logins/{$this->user->id}/remove"] as $path) {
        off22_write($path, ['reason' => 'No reason at all.'])->assertForbidden();
    }
    off22_write('', ['name' => 'Mine now'], 'PUT')->assertForbidden();
    expect($this->lab->refresh()->only(['name', 'status']))->toBe(['name' => 'Green Lab', 'status' => 'active']);
})->with(['FIN', 'APR', 'PU']);

it('is not there for a patient, and a partner that does not exist is a 404', function (): void {
    app()->forgetScopedInstances();
    PeopleFixtures::visit('/admin/partners/'.Str::uuid7())->assertNotFound();
    PeopleFixtures::web($this->user);
    expect(PeopleFixtures::visit('/admin/partners')->status())->toBeIn([302, 403, 404]);
});

it('lists the partners with what is open, and names no patient', function (): void {
    Svc::sent($this->user, $this->person->id, $this->lab);
    Svc::partnerLogin($this->lab);
    Svc::lab(['name' => 'Blue Lab', 'status' => 'paused']);
    Back::signIn($this->office);
    $page = off22_page();

    expect(array_map(static fn (array $row): array => [$row['name'], $row['status'], $row['openOrders'], $row['logins']], $page['partners']['data']))
        ->toBe([['Blue Lab', 'paused', 0, 0], ['Green Lab', 'active', 1, 1]])
        ->and((string) json_encode($page))->not->toContain('Rahima');
    expect(array_column(off22_page('?filter[q]=gree')['partners']['data'], 'name'))->toBe(['Green Lab'])
        ->and(array_column(off22_page('?filter[status]=paused')['partners']['data'], 'name'))->toBe(['Blue Lab']);
});

it('writes a new partner down, which takes no order before its place is known', function (): void {
    $answer = OfficeFixtures::post('/admin/partners', ['kind' => 'lab', 'name' => ' New Lab '], '/admin/partners');
    $made = Partner::query()->where('name', 'New Lab')->sole();

    $answer->assertRedirect("/admin/partners/{$made->id}");
    expect($made->only(['kind', 'status', 'commission_bp', 'areas_served', 'is_sample']))->toBe(['kind' => 'lab', 'status' => 'active', 'commission_bp' => null, 'areas_served' => [], 'is_sample' => false]);
    OfficeFixtures::post('/admin/partners', ['kind' => 'insurer', 'name' => 'Not yet'], '/admin/partners')->assertSessionHasErrors('kind');
});

it('saves what it says about a partner once, and refuses a save from an older page and a place that is none', function (): void {
    $version = off22_page("/{$this->lab->id}")['partner']['version'];
    $data = ['name' => 'Green Lab Two', 'upazila_id' => $this->person->upazila_id, 'areas_served' => [$this->person->upazila_id], 'phone' => '02-9876543', 'address' => 'Road 5', 'version' => $version];
    off22_write('', $data, 'PUT')->assertStatus(303)->assertSessionHasNoErrors();
    expect($this->lab->refresh()->only(['name', 'phone', 'address']))->toBe(['name' => 'Green Lab Two', 'phone' => '02-9876543', 'address' => 'Road 5']);

    off22_write('', [...$data, 'name' => 'From an old page'], 'PUT');
    expect($this->lab->refresh()->name)->toBe('Green Lab Two');
    $fresh = off22_page("/{$this->lab->id}")['partner']['version'];
    off22_write('', [...$data, 'version' => $fresh, 'areas_served' => [(string) Str::uuid7()]], 'PUT')->assertSessionHasErrors('areas_served');
    off22_write('', [...$data, 'version' => $fresh, 'commission_bp' => 0], 'PUT')->assertSessionHasNoErrors();
    expect($this->lab->refresh()->commission_bp)->toBeNull();
});

it('keeps the price list: a code once, a new price for the next order, a line that is taken off', function (): void {
    off22_write('/prices', ['code' => 'cbc-1', 'name_en' => 'Blood count', 'name_bn' => 'রক্ত পরীক্ষা', 'price_taka' => 400])->assertSessionHasNoErrors();
    $line = PartnerService::query()->where('partner_id', $this->lab->id)->sole();
    expect($line->only(['code', 'kind', 'price_taka', 'is_active']))->toBe(['code' => 'CBC-1', 'kind' => 'lab_test', 'price_taka' => 400, 'is_active' => true]);
    off22_write('/prices', ['code' => 'CBC-1', 'name_en' => 'Again', 'name_bn' => 'আবার', 'price_taka' => 1])->assertSessionHasErrors('code');
    foreach ([0, -5, '4.5'] as $taka) {
        off22_write('/prices', ['code' => 'X-1', 'name_en' => 'Bad', 'name_bn' => 'খারাপ', 'price_taka' => $taka])->assertSessionHasErrors('price_taka');
    }

    $page = off22_page("/{$this->lab->id}");
    $change = ['name_en' => 'Blood count', 'name_bn' => 'রক্ত পরীক্ষা', 'price_taka' => 450, 'is_active' => false, 'version' => $page['partner']['version']];
    off22_write("/prices/{$line->id}", $change, 'PUT')->assertSessionHasNoErrors();
    off22_write("/prices/{$line->id}", [...$change, 'price_taka' => 1], 'PUT');
    expect($line->refresh()->only(['price_taka', 'is_active']))->toBe(['price_taka' => 450, 'is_active' => false]);

    $foreign = PartnerService::factory()->create(['price_taka' => 300]);
    off22_write("/prices/{$foreign->id}", [...$change, 'version' => off22_page("/{$this->lab->id}")['partner']['version']], 'PUT')->assertNotFound();
    expect($foreign->refresh()->price_taka)->toBe(300)
        ->and(DB::table('audit_logs')->where('action', 'partner_service.changed')->count())->toBe(1);
});

it('opens a login for one partner: the kind, the role of exactly this partner, the second step on, and no number in the log', function (): void {
    off22_login()->assertStatus(303)->assertSessionHasNoErrors();
    $row = PartnerUser::query()->where('partner_id', $this->lab->id)->sole();
    $login = User::query()->findOrFail($row->user_id);
    $role = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $login->id)->sole(['code', 'scope_type', 'scope_id']);

    expect([$login->account_kind, $login->two_factor_required, (array) $role])->toBe(['partner', true, ['code' => 'PU', 'scope_type' => 'partner', 'scope_id' => $this->lab->id]])
        ->and((string) DB::table('audit_logs')->selectRaw("string_agg(audit_logs::text, ' ') AS words")->value('words'))->not->toContain('1711222333')->not->toContain('Lina');
    $shown = off22_page("/{$this->lab->id}")['logins'];
    expect(array_column($shown, 'name'))->toBe(['Lina Lab'])->and((string) json_encode($shown))->not->toContain('1711222333');

    // One login works at one place, and nobody of ours is a partner as well.
    $this->lab = Svc::lab();
    off22_login()->assertSessionHasErrors('phone');
    off22_login(['phoneAgain' => '01711222334'])->assertSessionHasErrors('phoneAgain');
    off22_login(['phone' => $this->office->phone_enc, 'phoneAgain' => $this->office->phone_enc])->assertSessionHasErrors('phone');
    expect(PartnerUser::query()->where('partner_id', $this->lab->id)->count())->toBe(0);
});

it('takes a login off: its sessions and its role end at once, and it can work elsewhere later', function (): void {
    off22_login()->assertSessionHasNoErrors();
    $login = User::query()->findOrFail(PartnerUser::query()->value('user_id'));
    OfficeFixtures::signIn($login);
    Back::signIn($this->office);
    off22_write("/logins/{$login->id}/remove", ['reason' => 'They left the lab.'])->assertSessionHasNoErrors();

    expect(PartnerUser::query()->value('revoked_at'))->not->toBeNull()
        ->and(DB::table('user_roles')->where('user_id', $login->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $login->id)->whereNull('revoked_at')->count())->toBe(0);
    off22_write("/logins/{$login->id}/remove", ['reason' => 'Once more.'])->assertNotFound();
    $this->lab = Svc::lab();
    off22_login()->assertSessionHasNoErrors();
    expect(PartnerUser::query()->where('partner_id', $this->lab->id)->value('user_id'))->toBe($login->id);
});

it('pauses and goes on, ends only without open orders, and takes the logins along', function (): void {
    $desk = Svc::partnerLogin($this->lab);
    $order = Svc::sent($this->user, $this->person->id, $this->lab);
    Back::signIn($this->office);
    off22_write('/pause', off22_now('Holidays.'))->assertSessionHasNoErrors();
    expect($this->lab->refresh()->status)->toBe('paused');
    off22_write('/resume', off22_now('They are back.'))->assertSessionHasNoErrors();
    off22_write('/end', off22_now('They close.'))->assertSessionHasErrors('form');
    expect($this->lab->refresh()->status)->toBe('active');

    $order->update(['status' => 'rejected', 'refund_bp' => 10000, 'refund_reason' => 'partner_declined', 'refund_decided_at' => Svc::now()]);
    off22_write('/end', [])->assertSessionHasErrors('reason');
    off22_write('/end', off22_now('They close.'))->assertSessionHasNoErrors();
    expect($this->lab->refresh()->status)->toBe('ended')
        ->and(PartnerUser::query()->where('user_id', $desk->id)->whereNull('revoked_at')->count())->toBe(0);
    off22_write('/resume', off22_now('Again.'))->assertSessionHasErrors('form');
    off22_login()->assertSessionHasErrors('form');
    expect(array_filter(off22_page("/{$this->lab->id}")['actions']))->toBe([]);
});

it('lets only one of two people act on the same page of a partner', function (string $path, string $status, string $left): void {
    $this->lab->update(['status' => $status]);
    $page = off22_page("/{$this->lab->id}")['partner']['version'];
    // The other one was quicker. A plain write counts too: the trigger moves the version, whoever writes.
    DB::table('partners')->where('id', $this->lab->id)->update(['phone' => '02-1112223']);

    off22_write($path, ['reason' => 'From an old page.', 'version' => $page])->assertStatus(409)->assertSessionHasErrors('stale_write');
    off22_write($path, ['reason' => 'From no page at all.'])->assertStatus(409);
    expect($this->lab->refresh()->status)->toBe($status);
    off22_write($path, ['reason' => 'From the page as it is.', 'version' => off22_page("/{$this->lab->id}")['partner']['version']])->assertSessionHasNoErrors();
    expect($this->lab->refresh()->status)->toBe($left);

    // Now that page is old for the facts as well.
    off22_write('', ['name' => 'From an old page', 'upazila_id' => null, 'areas_served' => [], 'phone' => null, 'address' => null, 'version' => $page], 'PUT');
    expect($this->lab->refresh()->name)->not->toBe('From an old page');
})->with([
    'a pause' => ['/pause', 'active', 'paused'],
    'the way back' => ['/resume', 'paused', 'active'],
    'the end' => ['/end', 'active', 'ended'],
]);

it('takes a second tap on the same button as done', function (): void {
    $page = off22_page("/{$this->lab->id}")['partner']['version'];
    foreach (['Holidays.', 'Holidays.'] as $why) {
        off22_write('/pause', ['reason' => $why, 'version' => $page])->assertStatus(303)->assertSessionHasNoErrors();
    }
    expect(DB::table('audit_logs')->where('action', 'partner.paused')->count())->toBe(1);
});

it('asks for the PIN again for a login, the end and the share', function (): void {
    Back::signIn($this->office, stepUp: false);
    off22_login()->assertSessionHas('auth_problem.code', 'step_up_required');
    foreach (['/end' => ['reason' => 'They close.'], '/share' => ['share' => '5', 'note' => 'Agreed with them today.'], "/logins/{$this->user->id}/remove" => ['reason' => 'They left.']] as $path => $data) {
        off22_write($path, $data)->assertSessionHas('auth_problem.code', 'step_up_required');
    }
    expect([PartnerUser::query()->count(), MoneyApproval::query()->count(), $this->lab->refresh()->status])->toBe([0, 0, 'active']);
});

it('changes our share only with a second person, and never for somebody who works there', function (): void {
    off22_write('/share', ['share' => '12.5', 'note' => 'Agreed with them today.'])->assertSessionHasNoErrors();
    $asked = MoneyApproval::query()->sole();
    expect([$asked->kind, $asked->subject_id, $asked->payload['bp'], $this->lab->refresh()->commission_bp])->toBe(['partner_share', $this->lab->id, 1250, null]);
    $own = off22_page("/{$this->lab->id}")['share']['waiting'];
    expect([$own['shareBp'], $own['whyNot'], $own['approveUrl']])->toBe([1250, 'asked_yourself', null]);
    Back::write("/admin/money/approvals/{$asked->id}/approve")->assertSessionHasErrors('form');
    expect($this->lab->refresh()->commission_bp)->toBeNull();

    $second = OfficeFixtures::office(['OPS'], 'Sara Second');
    Back::signIn($second);
    $url = off22_page("/{$this->lab->id}")['share']['waiting']['approveUrl'];
    Back::write($url)->assertSessionHasNoErrors();
    expect($this->lab->refresh()->commission_bp)->toBe(1250);
    off22_write('/share', ['share' => '12.50', 'note' => 'The same share again.'])->assertSessionHasErrors('share');
    off22_write('/share', ['share' => '', 'note' => 'Back to the one for all.'])->assertSessionHasNoErrors();
    expect(MoneyApproval::query()->where('status', 'pending')->sole()->payload['bp'])->toBeNull();
});

it('does not let anybody ask or agree who works or worked at this partner under the same number', function (): void {
    $desk = Svc::partnerLogin($this->lab);
    DB::table('users')->where('id', $desk->id)->update(['phone_hash' => DB::raw("(SELECT phone_hash FROM users WHERE id = '{$this->office->id}')")]);
    DB::transaction(function () use ($desk): void {
        PartnerUser::query()->where('user_id', $desk->id)->update(['revoked_at' => now()]);
    });
    Back::signIn($this->office->refresh());
    off22_write('/share', ['share' => '1', 'note' => 'Good for my other half.'])->assertSessionHasErrors('form');

    expect(off22_page("/{$this->lab->id}")['share']['isOwnSide'])->toBeTrue()->and(MoneyApproval::query()->count())->toBe(0);
});

it('refuses a share that is none', function (string $share): void {
    off22_write('/share', ['share' => $share, 'note' => 'Agreed with them today.'])->assertSessionHasErrors('share');
})->with(['101', '-1', '5.555', '1e1', 'ten']);
