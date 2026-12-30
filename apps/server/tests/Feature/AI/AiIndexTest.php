<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Consent\SetAiListening;
use App\Modules\AI\Actions\StopForPerson;
use App\Modules\AI\Jobs\AiWatchman;
use App\Modules\AI\Jobs\DueBriefsJob;
use App\Modules\AI\Models\AiJob;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\VisitAiFixtures;

uses(RefreshDatabase::class);

/*
 * What the AI module asks its tables, and whom it looks for in the bookings and consults, reads an index and never a whole table. The
 * questions are the ones it really sends, caught on the way to the database.
 */

const AI_INDEX_TABLES = ['ai_jobs', 'ai_drafts', 'ai_draft_items', 'ai_draft_diffs', 'ai_usage_days', 'transcript_segments', 'bookings', 'consults'];

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    VisitAiFixtures::service();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = RosterFixtures::doctor(['DUT']);
    $this->booking = VisitAiFixtures::visit($this->user, $this->person->id, $this->doctor->id);
    $this->clock->advance('135 minutes');
    app()->forgetScopedInstances();
    /** @return list<string> the questions that read a whole table */
    $this->whole = function (Closure $do): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        DB::disableQueryLog();
        $tables = implode('|', AI_INDEX_TABLES);
        $asked = array_filter(DB::getQueryLog(), static fn (array $one): bool => preg_match("/^\\(?select .* from \"({$tables})\"/is", $one['query']) === 1);
        expect($asked)->not->toBe([]);

        return array_values(array_filter(array_map(static fn (array $one): string => $one['query']."\n".IndexPlan::of($one['query'], $one['bindings']), $asked),
            static fn (string $plan): bool => preg_match("/Seq Scan on ({$tables})/", $plan) === 1));
    };
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('from the form to the brief, and on the page of the doctor', function (): void {
    expect(($this->whole)(function (): void {
        VisitAiFixtures::speaks($this->booking);
        VisitAiFixtures::writes($this->booking);
    }))->toBe([])->and(VisitAiFixtures::brief($this->booking))->not->toBeNull();

    OfficeFixtures::signIn(RosterFixtures::login($this->doctor), Surface::Console);
    expect(($this->whole)(fn () => OfficeFixtures::visit("/console/bookings/{$this->booking->id}")->assertOk()))->toBe([]);
});

it('for the jobs of every minute', function (): void {
    expect(($this->whole)(fn () => app()->call([new DueBriefsJob, 'handle'])))->toBe([]);
    AiJob::factory()->create(['status' => 'queued', 'updated_at' => $this->clock->now()->subMinutes(5)]);
    Queue::fake();
    expect(($this->whole)(fn () => app()->call([new AiWatchman, 'handle'])))->toBe([]);
});

it('for the no of a person', function (): void {
    VisitAiFixtures::writes($this->booking);
    Event::fake();
    app(SetAiListening::class)->handle($this->user, $this->person->id, false);
    app()->forgetScopedInstances();
    expect(($this->whole)(fn () => app(StopForPerson::class)->handle($this->person->id)))->toBe([]);
});

it('for the page of the office', function (): void {
    OfficeFixtures::signIn(OfficeFixtures::office(['ADM']));
    expect(($this->whole)(fn () => OfficeFixtures::visit('/admin/ai')->assertOk()))->toBe([]);
});
