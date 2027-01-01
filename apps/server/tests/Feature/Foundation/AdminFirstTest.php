<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Ids\SystemActor;
use App\Models\User;
use App\Modules\Foundation\Support\TwoStepRoles;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;

/*
 * admin:first (plan-WP-25): the first admin of an empty system. Only while nobody holds or ever held the admin role. It makes the
 * account as an invite does, with one hour to set a PIN. Without --do it only shows what it would do.
 */

const ADMIN_FIRST_PHONE = '+8801712345678';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/**
 * @param  array<string, string|bool>  $with
 * @return array{0: int, 1: string} the exit code and what it printed
 */
function adminFirstRun(array $with = []): array
{
    $code = Artisan::call('admin:first', $with + [
        'phone' => '01712-345678', 'name' => '  Rahima Akter ', '--reason' => 'The first start of the system', '--do' => true,
    ]);

    return [$code, Artisan::output()];
}

/** @return list<int> the tables the command may write to */
function adminFirstCounts(): array
{
    return array_map(fn (string $table): int => DB::table($table)->count(),
        ['users', 'staff_profiles', 'user_two_factor', 'user_roles', 'audit_logs', 'message_logs', 'notifications', 'auth_events']);
}

it('makes the account as an invite does, with the admin role, one hour and an audit row', function (): void {
    [$code, $out] = adminFirstRun(['--mail' => ' Rahima@Example.com ']);

    $user = User::query()->where('account_kind', 'staff')->whereKeyNot(SystemActor::ID)->sole();
    $profile = DB::table('staff_profiles')->where('user_id', $user->id)->sole();
    $step = DB::table('user_two_factor')->where('user_id', $user->id)->sole();
    $audits = AccessFixtures::audits('account.first_admin_made');
    expect($code)->toBe(0, $out)
        ->and($out)->toContain('Done.')
        ->and($user->status)->toBe('active')
        ->and($user->phone_enc)->toBe(ADMIN_FIRST_PHONE)
        ->and($user->phone_hash)->toBe(BlindIndex::of(BlindIndex::PHONE, ADMIN_FIRST_PHONE))
        ->and($user->email)->toBe('rahima@example.com')
        ->and($user->two_factor_required)->toBeTrue()
        ->and($user->pin_hash)->toBeNull()
        ->and($profile->display_name)->toBe('Rahima Akter')
        ->and($step->method)->toBe('pin')
        ->and($step->enabled)->toBeTrue()
        ->and(CarbonImmutable::parse($step->enrol_until)->equalTo(CarbonImmutable::now()->addHour()))->toBeTrue()
        ->and(app(TwoStepRoles::class)->activeCodes($user->id))->toBe(['ADM'])
        ->and($audits)->toHaveCount(1)
        ->and($audits[0]->subject_id)->toBe($user->id)
        ->and($audits[0]->reason)->toContain('The first start of the system');
});

it('sends the text of an invite to the number', function (): void {
    adminFirstRun();

    $texts = AccessFixtures::texts(ADMIN_FIRST_PHONE, 'staff.invite');
    expect($texts)->toHaveCount(1)
        ->and($texts[0])->toContain(url('/admin/sign-in'))
        ->and($texts[0])->not->toMatch('/\b\d{6}\b/');
});

it('changes nothing without --do and says what it would do', function (): void {
    $before = adminFirstCounts();
    [$code, $out] = adminFirstRun(['--do' => false]);

    expect($code)->toBe(0)
        ->and($out)->toContain('Nothing was changed')->toContain('678')->toContain('Rahima Akter')
        ->and(adminFirstCounts())->toBe($before);
});

it('prints, logs and audits no full number', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $one) use (&$logged): void {
        $logged[] = $one->message.json_encode($one->context);
    });
    $out = adminFirstRun(['--do' => false])[1].adminFirstRun()[1].adminFirstRun()[1].adminFirstRun(['phone' => '017123456780'])[1];
    $audits = DB::table('audit_logs')->selectRaw("coalesce(before::text, '') || coalesce(after::text, '') || coalesce(reason, '') AS line")->pluck('line')->implode("\n");

    expect($out)->toContain('678')
        ->and($out.implode("\n", $logged).$audits)->not->toContain('1712345678')->not->toContain('1712-345678');
});

it('refuses while an account holds the admin role, whatever its state', function (string $state): void {
    $admin = FlowsFixtures::login(['ADM']);
    match ($state) {
        'active' => null,
        'locked' => $admin->forceFill(['status' => 'locked'])->save(),
        'closed' => $admin->forceFill(['status' => 'closed', 'closed_at' => CarbonImmutable::now()])->save(),
        'role taken away' => DB::table('user_roles')->where('user_id', $admin->id)->update(['revoked_at' => CarbonImmutable::now()]),
    };
    $before = adminFirstCounts();
    [$code, $out] = adminFirstRun();

    expect($code)->toBe(1)
        ->and($out)->toContain('NOT DONE')->toContain('admin:back')
        ->and(adminFirstCounts())->toBe($before);
})->with(['active', 'locked', 'closed', 'role taken away']);

it('refuses what an invite refuses, and a reason that is too short or holds a number', function (array $with, string $word): void {
    $before = adminFirstCounts();
    [$code, $out] = adminFirstRun($with);

    expect($code)->toBe(1)
        ->and($out)->toContain('NOT DONE')->toContain($word)
        ->and(adminFirstCounts())->toBe($before);
})->with([
    'no mobile number' => [['phone' => '0123'], 'mobile number'],
    'a short name' => [['name' => ' R '], '2 to 80'],
    'a long name' => [['name' => str_repeat('a', 81)], '2 to 80'],
    'no mail address' => [['--mail' => 'rahima'], 'mail address'],
    'no reason' => [['--reason' => null], 'ten letters'],
    'a short reason' => [['--reason' => ' too short '], 'ten letters'],
    'a long reason' => [['--reason' => str_repeat('a', 501)], '500'],
    'a number in the reason' => [['--reason' => 'called back on 01712-345 678'], 'phone number'],
]);

it('refuses a number that already holds a staff account', function (): void {
    FlowsFixtures::login(['OPS'], phone: ADMIN_FIRST_PHONE);
    $before = adminFirstCounts();
    [$code, $out] = adminFirstRun();

    expect($code)->toBe(1)
        ->and($out)->toContain('NOT DONE')->toContain('staff account')
        ->and(adminFirstCounts())->toBe($before);
});

it('refuses a mail address that another staff account has', function (): void {
    FlowsFixtures::login(['OPS'])->forceFill(['email' => 'rahima@example.com'])->save();
    $before = adminFirstCounts();
    [$code, $out] = adminFirstRun(['--mail' => 'Rahima@example.com']);

    expect($code)->toBe(1)
        ->and($out)->toContain('NOT DONE')->toContain('mail address')
        ->and(adminFirstCounts())->toBe($before);
});

it('leads to a signed-in admin with a PIN of their own', function (): void {
    adminFirstRun();
    $user = User::query()->where('account_kind', 'staff')->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, ADMIN_FIRST_PHONE)))->sole();
    $this->clock->advance('10 minutes');

    FlowsFixtures::webSignIn($user, 'admin', pin: null)->assertRedirect('/admin/sign-in/gates/set-pin');
    $this->post('/admin/sign-in/gates/set-pin', ['pin' => '927361', 'pin_confirmation' => '927361'])->assertRedirect('/admin');

    $this->assertAuthenticatedAs($user);
    expect($user->refresh()->pin_hash)->not->toBeNull()
        ->and(DB::table('user_two_factor')->where('user_id', $user->id)->value('enrol_until'))->toBeNull();
    $this->get('/admin/staff')->assertOk();
});

it('opens the hour again for the same number when it ran out before the first sign-in', function (): void {
    adminFirstRun();
    $user = User::query()->where('account_kind', 'staff')->whereKeyNot(SystemActor::ID)->sole();
    $this->clock->advance('61 minutes');
    $before = adminFirstCounts();

    expect(adminFirstRun(['--do' => false])[1])->toContain('Nothing was changed')
        ->and(adminFirstCounts())->toBe($before);
    [$code, $out] = adminFirstRun();

    expect($code)->toBe(0, $out)
        ->and(User::query()->where('account_kind', 'staff')->whereKeyNot(SystemActor::ID)->count())->toBe(1)
        ->and(CarbonImmutable::parse((string) DB::table('user_two_factor')->where('user_id', $user->id)->value('enrol_until'))->equalTo(CarbonImmutable::now()->addHour()))->toBeTrue()
        ->and(AccessFixtures::audits('staff.invite_reopened'))->toHaveCount(1)
        ->and(AccessFixtures::texts(ADMIN_FIRST_PHONE, 'staff.invite'))->toHaveCount(2);

    $this->clock->advance('10 minutes');
    FlowsFixtures::webSignIn($user, 'admin', pin: null)->assertRedirect('/admin/sign-in/gates/set-pin');
});

it('does not open the hour again', function (Closure $change): void {
    adminFirstRun();
    $user = User::query()->where('account_kind', 'staff')->whereKeyNot(SystemActor::ID)->sole();
    $this->clock->advance('61 minutes');
    $with = $change($user, $this->clock) ?? [];
    $before = adminFirstCounts();
    [$code, $out] = adminFirstRun($with);

    expect($code)->toBe(1)
        ->and($out)->toContain('NOT DONE')
        ->and(adminFirstCounts())->toBe($before);
})->with([
    'for another number' => [fn (): array => ['phone' => '01812345678']],
    'while the hour still runs' => [function (User $user): void {
        DB::table('user_two_factor')->where('user_id', $user->id)->update(['enrol_until' => CarbonImmutable::now()->addMinute()]);
    }],
    'once a PIN was set' => [function (User $user): void {
        $user->forceFill(['pin_changed_at' => CarbonImmutable::now()])->save();
    }],
    'once the person was signed in' => [function (User $user): void {
        AccessFixtures::signIn($user);
    }],
    'when another account held the role too' => [function (): void {
        $other = FlowsFixtures::login(['ADM']);
        DB::table('user_roles')->where('user_id', $other->id)->update(['revoked_at' => CarbonImmutable::now()]);
    }],
    'when the role was taken away' => [function (User $user): void {
        DB::table('user_roles')->where('user_id', $user->id)->update(['revoked_at' => CarbonImmutable::now()]);
    }],
    'when the account is locked' => [function (User $user): void {
        $user->forceFill(['status' => 'locked'])->save();
    }],
]);

it('is for the console alone, for admin:back too: no route, no schedule, no other code names them', function (): void {
    $planned = array_filter(app(Schedule::class)->events(), fn ($event): bool => str_contains((string) $event->command, 'admin:'));
    $named = [];
    foreach ([app_path(), base_path('routes'), base_path('bootstrap')] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/\badmin:(first|back)\b|\bAdmin(First|Back)\b/', (string) file_get_contents($file->getPathname())) === 1) {
                $named[] = $file->getFilename();
            }
        }
    }
    sort($named);

    expect($planned)->toBe([])
        ->and($named)->toBe(['AdminBack.php', 'AdminFirst.php', 'FoundationServiceProvider.php'])
        ->and(Artisan::all())->toHaveKeys(['admin:first', 'admin:back']);
});
