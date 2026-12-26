<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Accounts\Actions\Access\HideItem;
use App\Modules\Accounts\Events\ItemHidden;
use App\Modules\Accounts\Support\Families;
use App\Modules\Vault\Actions\Shares\ShareGuard;
use App\Modules\Vault\Listeners\EndSharesOfHiddenItem;
use App\Modules\Vault\Support\LiveShareCount;
use App\Modules\Vault\Support\VaultProblem;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Support\ActingFor;
use Tests\Support\ContentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;

/*
 * Sharing papers with a doctor (plan-WP-18 decisions 39 to 43, CR-29): who may, what is refused, who is told, and what ends a
 * share. No PIN stands in the way, so everything here is about being seen and being undone.
 */

beforeEach(function (): void {
    $this->clock = ShareFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    $this->item = VaultFixtures::item($this->person, ['title' => 'Blood test of March']);
    [$this->doctor, $this->doctorId] = VaultFixtures::doctor();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

it('shares the chosen papers with one doctor, without a PIN, and the doctor sees exactly those', function (): void {
    $second = VaultFixtures::item($this->person, ['title' => 'X-ray']);
    $other = VaultFixtures::item($this->person, ['title' => 'Not shared']);

    ShareFixtures::share($this->user, $this->person, [$this->item->id, strtoupper($second->id), $second->id], $this->doctorId)
        ->assertStatus(303)->assertRedirect(ShareFixtures::url($this->person));

    $live = ShareFixtures::live($this->person);
    expect(collect($live)->pluck('itemId')->sort()->values()->all())->toBe(collect([$this->item->id, $second->id])->sort()->values()->all())
        ->and($live[0]->doctorId)->toBe($this->doctorId)
        ->and($live[0]->sharedByUserId)->toBe($this->user->id)
        ->and($live[0]->endsAt->equalTo(CarbonImmutable::now()->addHours(24)))->toBeTrue()
        ->and($live[1]->startedAt->equalTo($live[0]->startedAt))->toBeTrue()
        ->and(array_column(ShareFixtures::consoleProps($this->doctor, "/console/shared-records/{$this->person->id}")['items']['data'], 'title'))->toEqualCanonicalizing(['Blood test of March', 'X-ray'])
        ->and(DB::table('audit_logs')->where('action', 'access_grant.granted')->count())->toBe(2);
    ShareFixtures::console($this->doctor, "/console/shared-records/{$this->person->id}/items/{$other->id}")->assertNotFound();
});

it('lets the own side share and nobody else, on the website and in the app', function (string $kind, bool $may): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    $item = VaultFixtures::item($person);
    $web = ShareFixtures::share($viewer, $person, [$item->id], $this->doctorId);
    $app = ShareFixtures::app($viewer, 'POST', "/profiles/{$person->id}/shares", ['item_ids' => [$item->id], 'doctor_id' => $this->doctorId, 'hours' => 72]);

    if ($may) {
        $web->assertStatus(303);
        $app->assertCreated();
        expect(ShareFixtures::live($person))->toHaveCount(1);

        return;
    }
    expect([403, 404])->toContain($web->getStatusCode())
        ->and([403, 404])->toContain($app->getStatusCode())
        ->and(ShareFixtures::live($person))->toBe([]);
})->with([
    ['own', true], ['family manager', true], ['caregiver with vault_all', false], ['caregiver with other scopes', false],
    ['adult with a family share', false], ['doctor', false], ['stranger', false],
]);

it('writes for whom a family manager shares, extends and stops', function (): void {
    [$manager, $child] = VaultFixtures::visitor('family manager');
    $item = VaultFixtures::item($child);

    ShareFixtures::share($manager, $child, [$item->id], $this->doctorId)->assertStatus(303);
    ActingFor::assertAuditedActingFor($child->id, 'access_grant.granted');
    $this->clock->advance('1 minute');
    ShareFixtures::send($manager, 'delete', ShareFixtures::url($child, '/'.ShareFixtures::live($child)[0]->id))->assertStatus(303);
    ActingFor::assertAuditedActingFor($child->id, 'access_grant.revoked');
});

it('refuses a paper that is not there for this person, all in the same words, and shares nothing', function (Closure $wrong): void {
    $bad = $wrong->call($this);

    $answer = ShareFixtures::share($this->user, $this->person, [$this->item->id, $bad], $this->doctorId)->assertStatus(303);

    expect(array_keys(PeopleFixtures::errors($answer)))->toBe(['item_ids'])
        ->and(PeopleFixtures::errors($answer)['item_ids'])->not->toContain('Blood')
        ->and(ShareFixtures::live($this->person))->toBe([])
        ->and(ShareFixtures::noticed('vault.share.started'))->toBe([]);
    ShareFixtures::app($this->user, 'POST', '/me/shares', ['item_ids' => [$bad], 'doctor_id' => $this->doctorId, 'hours' => 24])
        ->assertStatus(422)->assertJsonPath('code', 'item_gone');
})->with([
    'unknown' => [fn (): string => (string) Str::uuid7()],
    'of somebody else' => [fn (): string => VaultFixtures::item(PeopleFixtures::patient('Kamal Hossain')[1])->id],
    'deleted' => [fn (): string => VaultFixtures::item($this->person, ['status' => 'deleted', 'deleted_at' => CarbonImmutable::now()])->id],
]);

it('refuses a paper that is hidden from everyone, and takes one that is hidden from one adult', function (): void {
    [$caregiver, $person] = VaultFixtures::visitor('caregiver with vault_all');
    $owner = $person->user()->firstOrFail();
    $hidden = VaultFixtures::item($person);
    $fromOne = VaultFixtures::item($person);
    VaultFixtures::hide($hidden);
    VaultFixtures::hide($fromOne, $caregiver);

    ShareFixtures::app($owner, 'POST', '/me/shares', ['item_ids' => [$hidden->id], 'doctor_id' => $this->doctorId, 'hours' => 24])
        ->assertStatus(409)->assertJsonPath('code', 'hidden_item');
    ShareFixtures::app($owner, 'POST', '/me/shares', ['item_ids' => [$fromOne->id], 'doctor_id' => $this->doctorId, 'hours' => 24])->assertCreated();

    expect(array_map(fn ($share) => $share->itemId, ShareFixtures::live($person)))->toBe([$fromOne->id]);
});

it('takes only a doctor of the directory', function (Closure $which, string $code): void {
    ShareFixtures::app($this->user, 'POST', '/me/shares', ['item_ids' => [$this->item->id], 'doctor_id' => $which->call($this), 'hours' => 24])
        ->assertStatus(422)->assertJsonPath('code', $code)->assertJsonStructure(['errors' => ['doctor_id']]);

    expect(ShareFixtures::live($this->person))->toBe([]);
})->with([
    'unknown' => [fn (): string => (string) Str::uuid(), 'doctor_not_found'],
    'suspended' => [fn (): string => VaultFixtures::doctor('suspended')[1], 'doctor_not_found'],
    'left' => [fn (): string => VaultFixtures::doctor('left')[1], 'doctor_not_found'],
    'whose login is locked' => [function (): string {
        $this->doctor->forceFill(['status' => 'locked'])->save();

        return $this->doctorId;
    }, 'doctor_not_found'],
]);

it('does not let a doctor choose their own doctor row', function (): void {
    // The database gives a doctor's login no health record of its own, so no form can come this far today.
    expect(fn () => app(ShareGuard::class)->doctor($this->doctor, $this->doctorId))->toThrow(VaultProblem::class, 'doctor_is_you')
        ->and(app(ShareGuard::class)->doctor($this->user, $this->doctorId)->id)->toBe($this->doctorId);
});

it('takes at most the number of papers of the setting, and at least one', function (): void {
    $ids = [];
    for ($i = 0; $i < 21; $i++) {
        $ids[] = VaultFixtures::item($this->person)->id;
    }

    ShareFixtures::app($this->user, 'POST', '/me/shares', ['item_ids' => $ids, 'doctor_id' => $this->doctorId, 'hours' => 24])
        ->assertStatus(422)->assertJsonPath('code', 'too_many_items')->assertJsonPath('max', 20);
    ShareFixtures::app($this->user, 'POST', '/me/shares', ['item_ids' => [], 'doctor_id' => $this->doctorId, 'hours' => 24])->assertStatus(422);
    ShareFixtures::app($this->user, 'POST', '/me/shares', ['item_ids' => array_slice($ids, 0, 20), 'doctor_id' => $this->doctorId, 'hours' => 24])->assertCreated();

    expect(ShareFixtures::live($this->person))->toHaveCount(20);
});

it('shares nothing during the cool-off after a PIN reset, which ends by itself, and still lets a share be stopped', function (): void {
    ShareFixtures::share($this->user, $this->person, [$this->item->id], $this->doctorId)->assertStatus(303);
    $grant = ShareFixtures::live($this->person)[0]->id;
    ShareFixtures::pinReset($this->user, '1 hour');
    $again = ['item_ids' => [VaultFixtures::item($this->person)->id], 'doctor_id' => $this->doctorId, 'hours' => 24];

    ShareFixtures::app($this->user, 'POST', '/me/shares', $again)->assertStatus(409)->assertJsonPath('code', 'cooloff_active')->assertJsonPath('m', 23 * 60);
    ShareFixtures::app($this->user, 'POST', "/profiles/{$this->person->id}/shares/{$grant}/extend", ['hours' => 72])->assertStatus(409)->assertJsonPath('code', 'cooloff_active');
    ShareFixtures::app($this->user, 'DELETE', "/profiles/{$this->person->id}/shares/{$grant}")->assertNoContent();

    ShareFixtures::pinReset($this->user, '30 days');
    ShareFixtures::app($this->user, 'POST', '/me/shares', $again)->assertCreated();
});

it('tells the doctor and every login that answers for the person, without a name or a title', function (): void {
    [, $child] = VaultFixtures::visitor('family manager');
    $second = ActingFor::asFamilyManager($child);
    $managers = app(Families::class)->managersOfId($child->id);

    ShareFixtures::share($second, $child, [VaultFixtures::item($child, ['title' => 'HIV test'])->id], $this->doctorId)->assertStatus(303);

    $texts = Notification::query()->where('template_key', 'like', 'vault.share.%')->get()->map(fn ($row): string => (string) json_encode($row->toArray()))->implode(' ');
    expect(ShareFixtures::noticed('vault.share.received'))->toBe([$this->doctor->id])
        ->and($managers)->toHaveCount(2)
        ->and(ShareFixtures::noticed('vault.share.started'))->toEqualCanonicalizing(array_map(fn ($user): string => $user->id, $managers))
        ->and($texts)->not->toContain('HIV')->not->toContain($child->display_name);
});

it('leaves the line and the ended entry when somebody shares and stops within a minute', function (): void {
    ShareFixtures::share($this->user, $this->person, [$this->item->id], $this->doctorId)->assertStatus(303);
    $this->clock->advance('40 seconds');
    ShareFixtures::send($this->user, 'delete', ShareFixtures::url($this->person, '/'.ShareFixtures::live($this->person)[0]->id))
        ->assertStatus(303)->assertRedirect(ShareFixtures::url($this->person));

    $line = LiveShareCount::for($this->person->id);
    expect($line->doctorsNow)->toBe(0)
        ->and($line->lastSharedAt)->not->toBeNull()
        ->and(array_map(fn ($share) => $share->itemId, ShareFixtures::ended($this->person)))->toBe([$this->item->id]);
});

it('ends a stopped share on the next request, also for a picture that is already open', function (string $surface): void {
    $item = ShareFixtures::pictured($this->person, $this->user);
    ShareFixtures::share($this->user, $this->person, [$item->id], $this->doctorId)->assertStatus(303);
    $open = fn (string $url) => $surface === 'console' ? ShareFixtures::console($this->doctor, $url) : ShareFixtures::doctorApp($this->doctor, $url);
    $page = $surface === 'console' ? "/console/shared-records/{$this->person->id}/items/{$item->id}" : "/{$this->person->id}/items/{$item->id}";
    $picture = $surface === 'console' ? ShareFixtures::consoleProps($this->doctor, $page)['pages'][0]['url'] : $open($page)->assertOk()->json('pages.0.url');
    expect($open($picture)->assertOk()->streamedContent())->toBe('the picture');

    ShareFixtures::send($this->user, 'delete', ShareFixtures::url($this->person, '/'.ShareFixtures::live($this->person)[0]->id))->assertStatus(303);

    $open($picture)->assertNotFound();
    $open($page)->assertNotFound();
})->with(['console', 'doctor app']);

it('tells the open page of the doctor how long the share still lasts, also with fresh links', function (): void {
    ShareFixtures::share($this->user, $this->person, [$this->item->id], $this->doctorId, ['hours' => 24])->assertStatus(303);
    $page = "/console/shared-records/{$this->person->id}/items/{$this->item->id}";
    expect(ShareFixtures::consoleProps($this->doctor, $page)['secondsLeft'])->toBe(24 * 3600);

    $this->clock->advance('PT23H59M');
    expect(ShareFixtures::consoleProps($this->doctor, $page)['secondsLeft'])->toBe(60);
    $links = $this->get($page, SettingsFixtures::inertia() + ['X-Inertia-Partial-Component' => 'console/shared-records/item', 'X-Inertia-Partial-Data' => 'pages'])->assertOk()->json('props');
    expect($links)->toHaveKeys(['pages', 'secondsLeft'])->and($links['secondsLeft'])->toBe(60);

    $this->clock->advance('PT60S');
    ShareFixtures::console($this->doctor, $page)->assertNotFound();
});

it('stops every paper of one doctor at once, and no other share', function (): void {
    [, $otherDoctor] = VaultFixtures::doctor();
    $second = VaultFixtures::item($this->person);
    ShareFixtures::share($this->user, $this->person, [$this->item->id], $this->doctorId)->assertStatus(303);
    ShareFixtures::share($this->user, $this->person, [$second->id], $this->doctorId, ['hours' => 72])->assertStatus(303);
    ShareFixtures::share($this->user, $this->person, [$second->id], $otherDoctor)->assertStatus(303);
    $this->clock->advance('1 minute');

    ShareFixtures::send($this->user, 'delete', ShareFixtures::url($this->person, "/doctors/{$this->doctorId}"))->assertStatus(303);

    $ended = ShareFixtures::ended($this->person);
    expect(array_map(fn ($share) => $share->doctorId, ShareFixtures::live($this->person)))->toBe([$otherDoctor])
        ->and($ended)->toHaveCount(2)
        ->and($ended[0]->endedAt)->toEqual($ended[1]->endedAt);
});

it('stops only a share of this person, and a second tap on Stop does no harm', function (): void {
    [$stranger, $elsewhere] = PeopleFixtures::patient('Kamal Hossain');
    $theirs = VaultFixtures::shareWithDoctor(VaultFixtures::item($elsewhere, ['uploaded_by' => $stranger->id]), $this->doctorId);
    ShareFixtures::send($this->user, 'delete', ShareFixtures::url($this->person, "/{$theirs}"))->assertNotFound();
    ShareFixtures::send($this->user, 'delete', ShareFixtures::url($elsewhere, "/{$theirs}"))->assertNotFound();
    ShareFixtures::send($this->user, 'delete', ShareFixtures::url($this->person, "/doctors/{$this->doctorId}"))->assertNotFound();
    expect(ShareFixtures::live($elsewhere))->toHaveCount(1);

    $mine = VaultFixtures::shareWithDoctor($this->item, $this->doctorId);
    $this->clock->advance('1 minute');
    ShareFixtures::send($this->user, 'delete', ShareFixtures::url($this->person, "/{$mine}"))->assertStatus(303);
    ShareFixtures::send($this->user, 'delete', ShareFixtures::url($this->person, "/{$mine}"))->assertStatus(303);
    ShareFixtures::send($this->user, 'delete', ShareFixtures::url($this->person, "/doctors/{$this->doctorId}"))->assertStatus(303);

    expect(DB::table('audit_logs')->where('action', 'access_grant.revoked')->count())->toBe(1);
});

it('leaves a share that already lasts longer, and makes a shorter one longer, as one share from its first day', function (): void {
    $begun = CarbonImmutable::now();
    ShareFixtures::share($this->user, $this->person, [$this->item->id], $this->doctorId, ['hours' => 72])->assertStatus(303);
    $this->clock->advance('1 hour');
    ShareFixtures::share($this->user, $this->person, [$this->item->id], $this->doctorId, ['hours' => 24])->assertStatus(303);
    expect(ShareFixtures::live($this->person)[0]->endsAt->equalTo($begun->addHours(72)))->toBeTrue()
        // Nothing was given, so nobody is told a second time.
        ->and(ShareFixtures::noticed('vault.share.received'))->toHaveCount(1);

    ShareFixtures::share($this->user, $this->person, [$this->item->id], $this->doctorId, ['hours' => 168])->assertStatus(303);

    $live = ShareFixtures::live($this->person);
    expect($live)->toHaveCount(1)
        ->and($live[0]->endsAt->equalTo($begun->addHours(169)))->toBeTrue()
        ->and($live[0]->startedAt->equalTo($begun))->toBeTrue()
        ->and(ShareFixtures::ended($this->person))->toBe([])
        ->and(ShareFixtures::noticed('vault.share.received'))->toHaveCount(2);
});

it('shares once for one key of the app, however often it is sent', function (): void {
    $key = (string) Str::uuid7();
    $body = ['item_ids' => [$this->item->id], 'doctor_id' => $this->doctorId, 'hours' => 24];

    $first = ShareFixtures::app($this->user, 'POST', '/me/shares', $body, $key)->assertCreated()->json('data');
    $again = ShareFixtures::app($this->user, 'POST', '/me/shares', $body, $key)->assertCreated()->json('data');

    // The kept answer comes back with its fields in another order.
    expect($again)->toEqual($first)->and(ShareFixtures::noticed('vault.share.started'))->toHaveCount(1);
});

it('keeps nothing of a refused form in the session', function (): void {
    $refused = ShareFixtures::share($this->user, $this->person, [$this->item->id], 'no-id', ['ends_at' => '2027-13-45'])->assertStatus(303);

    expect(session('_old_input'))->toBeEmpty()
        ->and(array_keys(PeopleFixtures::errors($refused)))->toEqualCanonicalizing(['doctor_id', 'ends_at']);
});

/*
 * A hide ends the shares of the paper (decisions 20 and 43). The listener runs inside the transaction of the hide: the paper is
 * hidden and its shares are over, or neither.
 */

it('ends every share of a paper with the hide, in the page of the doctor and in an open picture', function (): void {
    $item = ShareFixtures::pictured($this->person, $this->user);
    [, $otherDoctor] = VaultFixtures::doctor();
    ShareFixtures::share($this->user, $this->person, [$item->id, $this->item->id], $this->doctorId)->assertStatus(303);
    ShareFixtures::share($this->user, $this->person, [$item->id], $otherDoctor)->assertStatus(303);
    $page = "/console/shared-records/{$this->person->id}/items/{$item->id}";
    $picture = ShareFixtures::consoleProps($this->doctor, $page)['pages'][0]['url'];
    $this->clock->advance('1 minute');

    $hidden = ShareFixtures::send($this->user, 'post', "/app/people/{$this->person->id}/hidden-items", ['item_type' => 'vault_item', 'item_id' => $item->id]);
    $hidden->assertStatus(303);

    ShareFixtures::console($this->doctor, $picture)->assertNotFound();
    ShareFixtures::console($this->doctor, $page)->assertNotFound();
    expect(array_map(fn ($share) => $share->itemId, ShareFixtures::live($this->person)))->toBe([$this->item->id])
        ->and(DB::table('audit_logs')->where('action', 'access_grant.revoked')->pluck('reason')->all())->toBe(['item_hidden', 'item_hidden']);

    // "Show again" does not bring the share back.
    DB::table('privacy_rules')->delete();
    ShareFixtures::console($this->doctor, $page)->assertNotFound();
});

it('keeps the shares when a paper is hidden from one adult only, or something else is hidden', function (): void {
    [$caregiver, $person] = VaultFixtures::visitor('caregiver with vault_all');
    $owner = $person->user()->firstOrFail();
    $item = VaultFixtures::item($person);
    VaultFixtures::shareWithDoctor($item, $this->doctorId);

    app(HideItem::class)->handle($owner, $person->id, 'vault_item', $item->id, $caregiver->id);
    app(HideItem::class)->handle($owner, $person->id, 'consult', $item->id);

    expect(ShareFixtures::live($person))->toHaveCount(1);
});

it('hides nothing when the shares cannot be ended, and ends nothing when the hide is taken back', function (): void {
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId);
    $hide = fn () => app(HideItem::class)->handle($this->user, $this->person->id, 'vault_item', $this->item->id);

    // The write of the listener fails: the rule of the hide goes with it.
    DB::unprepared("CREATE OR REPLACE FUNCTION dst_refuse() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'no stop today'; END \$\$;
        CREATE TRIGGER dst_refuse BEFORE UPDATE ON access_grants FOR EACH ROW EXECUTE FUNCTION dst_refuse()");
    expect($hide)->toThrow(QueryException::class, 'no stop today')
        ->and(DB::table('privacy_rules')->count())->toBe(0);
    DB::unprepared('DROP TRIGGER dst_refuse ON access_grants; DROP FUNCTION dst_refuse()');

    // The transaction around the hide is undone after the listener has run: the share lives again.
    try {
        DB::transaction(function () use ($hide): void {
            $hide();
            expect(ShareFixtures::live($this->person))->toBe([]);
            throw new RuntimeException('undone');
        });
    } catch (RuntimeException) {
    }
    expect(DB::table('privacy_rules')->count())->toBe(0)->and(ShareFixtures::live($this->person))->toHaveCount(1);
});

it('hears of a hide exactly once, at once and never in a queue or after the commit', function (): void {
    $found = array_filter(Event::getRawListeners()[ItemHidden::class] ?? [], fn (mixed $listener): bool => is_string($listener) && str_starts_with($listener, EndSharesOfHiddenItem::class));

    expect($found)->toHaveCount(1)
        ->and(is_subclass_of(EndSharesOfHiddenItem::class, ShouldQueue::class))->toBeFalse()
        ->and(is_subclass_of(EndSharesOfHiddenItem::class, ShouldHandleEventsAfterCommit::class))->toBeFalse();
});

it('hears of a hide exactly once also with cached routes and cached events, as in production', function (): void {
    $folder = sys_get_temp_dir().'/dorodi-wiring-'.Str::random(8);
    File::ensureDirectoryExists($folder);
    $env = ['APP_ROUTES_CACHE' => "{$folder}/routes.php", 'APP_EVENTS_CACHE' => "{$folder}/events.php"];
    $artisan = fn (string ...$words): string => Process::path(base_path())->env($env)->timeout(120)->run([PHP_BINARY, 'artisan', ...$words])->throw()->output();
    try {
        $artisan('route:cache');
        $artisan('event:cache');
        $listed = $artisan('event:list', '--event=ItemHidden', '--json');

        expect(is_file($env['APP_ROUTES_CACHE']) && is_file($env['APP_EVENTS_CACHE']))->toBeTrue()
            ->and(substr_count($listed, 'EndSharesOfHiddenItem'))->toBe(1);
    } finally {
        File::deleteDirectory($folder);
    }
});
