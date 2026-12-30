<?php

declare(strict_types=1);

use App\Modules\AI\Actions\AskAi;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Jobs\AiWatchman;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\AiVendor;
use App\Modules\AI\Support\BudgetNotice;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AiServiceFake;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;

uses(RefreshDatabase::class);

/* The page "AI" of the office (AD-31, plan-WP-20): who sees what, the counts, the test, and the notice when the money is spent. */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    $this->ai = AiServiceFake::boot();
    $this->page = function (string $role, string $query = ''): array {
        OfficeFixtures::signIn(OfficeFixtures::office([$role]));

        return aiOfficeProps($query);
    };
    $this->count = fn (string $day, string $capability, int $jobs, int $failed, int $micros) => DB::table('ai_usage_days')->insert([
        'day' => $day, 'capability' => $capability, 'vendor_id' => AiVendor::query()->where('key', 'fake')->sole()->id, 'jobs' => $jobs, 'failed' => $failed, 'cost_usd_micros' => $micros,
    ]);
});

/** What the page was given, and nothing the whole site shares. @return array<string, mixed> */
function aiOfficeProps(string $query = ''): array
{
    $page = json_decode((string) json_encode(OfficeFixtures::visit("/admin/ai{$query}")->assertOk()->viewData('page')), true);

    return Arr::only($page['props'], ['month', 'previousUrl', 'nextUrl', 'usage', 'state', 'switches', 'testUrl']);
}

it('shows the admin everything', function (): void {
    ($this->count)('2027-01-02', 'doctor.brief', 10, 1, 1_000_000);
    ($this->count)('2027-01-15', 'doctor.brief', 5, 0, 1);
    ($this->count)('2026-12-31', 'doctor.brief', 99, 0, 9_000_000);
    app()->call([new AiWatchman, 'handle']);

    $page = ($this->page)('ADM');
    // 122.50 taka for a dollar, rounded up.
    expect($page['usage'])->toBe([['capability' => 'doctor.brief', 'jobs' => 15, 'failed' => 1, 'costTaka' => 123]])
        ->and([$page['month'], $page['previousUrl'], $page['nextUrl'], $page['testUrl']])->toBe(['2027-01', '/admin/ai?month=2026-12', null, '/admin/ai/test'])
        ->and($page['state'])->toMatchArray(['isThere' => true, 'isPractice' => true, 'mayAnswer' => true, 'stopped' => [], 'lastTest' => null])
        ->and($page['state']['today'][0])->toBe(['capability' => 'doctor.brief', 'spentTaka' => 1, 'budgetTaka' => 245, 'isReached' => false])
        ->and(array_column($page['switches'], 'url', 'key'))->toHaveKey('ai.vendor_mode', '/admin/settings/ai.vendor_mode');

    $before = ($this->page)('ADM', '?month=2026-12');
    expect($before['usage'][0]['jobs'])->toBe(99)->and($before['nextUrl'])->toBe('/admin/ai?month=2027-01');
});

it('shows the medical lead only the clinical switches as theirs, and no test', function (): void {
    $page = ($this->page)('ML');
    $urls = array_column($page['switches'], 'url', 'key');

    expect($urls['doctor.brief'])->toBe('/admin/settings/doctor.brief')->and($urls['ai.vendor_mode'])->toBeNull()
        ->and($urls['ai.daily_budget_usd_micros'])->toBeNull()->and($page['testUrl'])->toBeNull();
});

it('shows finance the cost and nothing else', function (): void {
    ($this->count)('2027-01-02', 'doctor.brief', 10, 1, 1_000_000);

    expect(($this->page)('FIN'))->toMatchArray(['state' => null, 'switches' => null, 'testUrl' => null])->and(($this->page)('FIN')['usage'][0]['costTaka'])->toBe(123);
});

it('is closed to everybody else', function (string $role): void {
    OfficeFixtures::signIn(OfficeFixtures::office([$role]));

    $this->get('/admin/ai')->assertForbidden();
    OfficeFixtures::post('/admin/ai/test', [], '/admin/ai')->assertForbidden();
    expect($this->ai->calls)->toBe([]);
})->with(['OPS', 'CE']);

it('lets nobody but the admin send a test', function (string $role): void {
    OfficeFixtures::signIn(OfficeFixtures::office([$role]));

    OfficeFixtures::post('/admin/ai/test', [], '/admin/ai')->assertForbidden();
    expect(AiJob::query()->count())->toBe(0);
})->with(['ML', 'FIN']);

it('sends a sentence of ours, about nobody, writes it down, and shows how it went', function (): void {
    OfficeFixtures::signIn($admin = OfficeFixtures::office(['ADM']));
    OfficeFixtures::post('/admin/ai/test', ['sentence' => 'My name is Rahima'], '/admin/ai')->assertStatus(303)->assertRedirect('/admin/ai');

    $job = AiJob::query()->sole();
    expect([$job->kind, $job->status, $job->capability, $job->consult_id])->toBe(['evaluation', 'succeeded', 'evaluation', null])
        ->and($this->ai->calls[0]['body'])->not->toContain('Rahima')
        ->and(DB::table('audit_logs')->where('action', 'ai.tried')->where('actor_user_id', $admin->id)->count())->toBe(1)
        ->and(aiOfficeProps()['state']['lastTest']['status'])->toBe('succeeded');

    for ($i = 0; $i < 5; $i++) {
        OfficeFixtures::post('/admin/ai/test', [], '/admin/ai')->assertStatus(303);
    }
    OfficeFixtures::post('/admin/ai/test', [], '/admin/ai')->assertStatus(429);
});

it('says that the service is there while it answers the workers, and never asks it itself: the web server has no way to it', function (): void {
    $isThere = fn (): bool => ($this->page)('ADM')['state']['isThere'];
    expect($isThere())->toBeFalse()->and($this->ai->calls)->toBe([]);

    app()->call([new AiWatchman, 'handle']);
    expect($isThere())->toBeTrue()->and($this->ai->said())->toBe(['GET /v1/jobs']);

    $this->ai->silent = ['GET'];
    $this->clock->advance('3 minutes');
    app()->call([new AiWatchman, 'handle']);
    expect($isThere())->toBeTrue();
    $this->clock->advance('1 second');
    expect($isThere())->toBeFalse();
});

it('does not believe a stranger who answers in its place', function (Closure $answer): void {
    $this->ai->instead = [$answer];
    app()->call([new AiWatchman, 'handle']);

    expect(($this->page)('ADM')['state']['isThere'])->toBeFalse();
})->with([
    'not signed' => [fn (): PromiseInterface => Http::response(['error' => 'unknown_job'], 404)],
    'another secret' => [fn (Request $request): PromiseInterface => AiServiceFake::signed($request, basename($request->url()), 404, ['error' => 'unknown_job'], 'another secret of 32 characters!')],
    'everything is fine' => [fn (): PromiseInterface => Http::response('OK')],
]);

it('tells the office once a day when the money is spent, and calls nobody', function (): void {
    $lead = OfficeFixtures::office(['ML']);
    $other = OfficeFixtures::office(['OPS']);
    ($this->count)('2027-01-15', 'evaluation', 1, 0, 2_000_000);
    $vendor = AiVendor::query()->where('key', 'fake')->sole();
    $ask = fn (): ?string => app(AskAi::class)->handle(AiKind::Evaluation, 'evaluation', $vendor->id)?->error;

    expect($ask())->toBe('budget_reached')->and($ask())->toBe('budget_reached')->and($this->ai->calls)->toBe([]);
    $told = fn (string $userId): int => DB::table('notifications')->where('user_id', $userId)->where('template_key', BudgetNotice::KEY)->count();
    expect($told($lead->id))->toBe(1)->and($told($other->id))->toBe(0);
});
