<?php

declare(strict_types=1);

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\SeenPeople;
use App\Modules\Support\Actions\Notices\ListNotices;
use App\Modules\Support\Actions\Notices\MarkNoticesRead;
use App\Modules\Vault\Support\NoticedShares;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FlowsFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\NoticeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

uses(RefreshDatabase::class);

/* Every statement of the notice centre goes by an index, with 5,000 notices of one login (the bell: NoticeBellTest). */

beforeEach(function (): void {
    FlowsFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    NoticeFixtures::many($this->user, 5000);
});

/** The plan of the one statement that does this work. */
function wp15b_plan(Closure $work): string
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    $work();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($queries)->toHaveCount(1);

    return IndexPlan::of($queries[0]['query'], $queries[0]['bindings']);
}

it('reads a page of notices by the index of the login', function (array $query): void {
    if ($query !== []) {
        $first = app(ListNotices::class)->handle($this->user, ListQuery::from(Request::create('/app/notices')));
        $query = ['cursor' => $first->meta['next_cursor']];
    }
    $plan = wp15b_plan(fn () => app(ListNotices::class)->handle($this->user, ListQuery::from(Request::create('/app/notices', 'GET', $query))));

    expect($plan)->toMatch('/Index Scan using notifications_[a-z0-9_]+/')->not->toContain('Seq Scan on notifications');
})->with(['the first' => [[]], 'the next' => [['cursor' => true]]]);

it('marks as read by an index', function (string $which): void {
    $plan = wp15b_plan(fn () => $which === 'all'
        ? app(MarkNoticesRead::class)->all($this->user)
        : app(MarkNoticesRead::class)->these($this->user, array_map(fn (): string => (string) Str::uuid7(), range(1, 100))));

    expect($plan)->toContain('Index')->not->toContain('Seq Scan on notifications');
})->with(['some', 'all']);

it('looks by an index for what was hidden, and for the papers that are shared with a doctor', function (): void {
    [$doctor, $doctorId] = VaultFixtures::doctor();
    $item = VaultFixtures::item($this->person, ['uploaded_by' => $this->user->id]);
    VaultFixtures::shareWithDoctor($item, $doctorId);
    [$reader] = PeopleFixtures::patient('Salma Khatun');

    foreach ([
        fn () => app(SeenPeople::class)->hiddenIds($reader, [$this->person->id], HiddenItemType::Consult),
        fn () => app(NoticedShares::class)->received($doctor, [$this->person->id]),
    ] as $work) {
        app()->forgetScopedInstances();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $work();
        $last = last(DB::getQueryLog());
        DB::disableQueryLog();

        expect(IndexPlan::of($last['query'], $last['bindings']))->toContain('Index')->not->toContain('Seq Scan');
    }
});

it('looks for the family of the login by an index', function (): void {
    $plan = wp15b_plan(fn () => app(SeenPeople::class)->inFamily($this->user, [$this->person->id, (string) Str::uuid7()]));

    expect($plan)->not->toContain('Seq Scan');
});
