<?php

declare(strict_types=1);

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NotifyChannel;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Jobs\LookAgainAtStoppedDeletionsJob;
use App\Modules\Accounts\Jobs\PruneExportsJob;
use App\Modules\Accounts\Jobs\RunDueDeletionsJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DeletionChecks;
use App\Modules\Foundation\Actions\RaiseFraudSignal;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * The deletion with the person-data map as it REALLY is, never everythingIsBuilt() (review W8F2, H1): every other test of
 * the group says that all work packages are built, so none of them sees whom the map of today refuses. And the lines the
 * group needs in files it does not own: the schedule, the texts, the guard of closed requests.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/** What the accept says today about a new deletion request of this person: [refusal, blockers], or null. */
function realMapAccept(Person $person, User $user): ?array
{
    app()->forgetScopedInstances();
    $request = DeletionFixtures::asked($person, $user);
    $stop = DB::transaction(fn () => app(DeletionChecks::class)->atAccept($request, test()->admin));
    $request->forceFill(['status' => 'cancelled'])->save();

    return $stop === null ? null : [$stop->refusal, $stop->blockers];
}

/** A copy of the data that was made, was not fetched any more, and whose file the hourly job deleted after its days. */
function realMapPrunedExport(User $user, Person $person): string
{
    [, $export] = RightsFixtures::export($user, $person);
    test()->clock->advance((app(SettingsService::class)->int('retention.exports.days') + 1).' days');
    app()->call([new PruneExportsJob, 'handle']);

    return (string) $export->refresh()->file_id;
}

it('lets a person go who once took a copy of their data, when the file is deleted', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $file = realMapPrunedExport($user, $person);

    expect(DB::table('files')->where('id', $file)->where('owner_person_id', $person->id)->whereNotNull('deleted_at')->exists())->toBeTrue()
        ->and(realMapAccept($person, $user))->toBeNull();
});

it('lets a person go whose copy is past its hour but not deleted yet: the erasure takes that file itself', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    ErasureFixtures::exportJob($person, $user, 'expired', ErasureFixtures::file($person));

    expect(realMapAccept($person, $user))->toBeNull();
});

it('still refuses while a file lies elsewhere that no built part deletes', function (string $bucket): void {
    [$user, $person] = PeopleFixtures::patient();
    $file = ErasureFixtures::file($person, $bucket);
    expect(realMapAccept($person, $user))->toBe(['erasure_blocked', ['unhandled_files']]);

    // A file that is deleted has left nothing but its row.
    DB::table('files')->where('id', $file)->update(['deleted_at' => now()]);
    expect(realMapAccept($person, $user))->toBeNull();
})->with(['recordings', 'clinical-docs', 'staging']);

it('lets a person go whose papers lie in the vault, and takes them along', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $file = ErasureFixtures::file($person, 'vault');
    expect(realMapAccept($person, $user))->toBeNull();

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect(DB::table('files')->where('id', $file)->value('deleted_at'))->not->toBeNull();
});

it('refuses for a live file although a copy was taken and deleted too', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    realMapPrunedExport($user, $person);
    ErasureFixtures::file($person, 'clinical-docs');

    expect(realMapAccept($person, $user))->toBe(['erasure_blocked', ['unhandled_files']]);
});

it('goes the whole way on the real map: copy taken, limit passed once, erased, and the outcome names the signal it kept', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    realMapPrunedExport($user, $person);
    app(RaiseFraudSignal::class)->handle('other', 'users', $user->id, 50, ['kind' => 'nid_tries'], 4);
    expect(realMapAccept($person, $user))->toBeNull();

    $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $person));

    expect($request->status)->toBe('done')
        ->and($person->refresh()->erased_at)->not->toBeNull()
        ->and(DB::table('fraud_signals')->where('subject_id', $user->id)->count())->toBe(1)
        ->and(ErasureFixtures::outcome($request)['fraud_signals'][0])->toStartWith('1 kept (')->toContain('retention.fraud_signals.years');
});

it('stops at the end on the real map for a file that came after the accept', function (): void {
    [, $person] = PeopleFixtures::patient();
    $request = ErasureFixtures::due($this->clock, $person);
    ErasureFixtures::file($person, 'clinical-docs');

    ErasureFixtures::run($request);

    expect($request->refresh()->stopped_by)->toBe('unhandled_files')
        ->and($person->refresh()->erased_at)->toBeNull();
});

// ---- the lines in files of others ----

/** The hours of one day in Dhaka at which this line is due. @return list<int> */
function realMapHours(Event $line): array
{
    $hours = [];
    foreach (range(0, 23) as $hour) {
        test()->travelTo(CarbonImmutable::parse(sprintf('2027-01-05 %02d:00:07', $hour), 'Asia/Dhaka'));
        if ($line->isDue(app()) && $line->filtersPass(app())) {
            $hours[] = $hour;
        }
    }

    return $hours;
}

it('looks at the stopped requests once a day at 10:00 Dhaka, before the run of that hour', function (): void {
    $events = app(Schedule::class)->events();
    $names = array_map(fn (Event $event): string => (string) $event->description, $events);
    $look = array_search(LookAgainAtStoppedDeletionsJob::class, $names, true);
    $run = array_search(RunDueDeletionsJob::class, $names, true);

    expect($look)->toBeInt()->and($look)->toBeLessThan($run)
        ->and(realMapHours($events[$look]))->toBe([10])
        ->and($events[$look]->withoutOverlapping)->toBeTrue();
});

it('forgets a failed job after 30 days, whose payload may hold a number or a text', function (): void {
    $lines = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => str_contains((string) $event->command, 'queue:prune-failed')));

    expect($lines)->toHaveCount(1)
        ->and($lines[0]->command)->toContain('--hours=720')
        ->and(realMapHours($lines[0]))->toHaveCount(1);
});

it('has the last text and the alert to staff published in both languages, the text one message long', function (string $locale, int $room): void {
    $text = NotificationTemplate::query()->publishedFor('accounts.account_deleted', NotifyChannel::Sms, $locale)->first();
    $alert = NotificationTemplate::query()->publishedFor('accounts.erased_files_left', NotifyChannel::InApp, $locale)->first();

    expect(mb_strlen(str_replace('{{brand}}', $locale === 'bn' ? 'দরদী' : 'Dorodi', (string) $text?->body)))->toBeBetween(1, $room)
        ->and((string) $alert?->body)->not->toBe('');
})->with([['bn', 70], ['en', 160]]);

it('lets an erasure empty the answer of a closed request, and nobody write another one', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $request = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $user->id, 'type' => 'correction', 'status' => 'in_progress']);
    $request->forceFill(['status' => 'done', 'outcome_enc' => 'The name is Rahima Begum now'])->save();
    $write = fn (?string $value) => fn () => DB::transaction(fn () => DB::table('data_rights_requests')->where('id', $request->id)->update(['outcome_enc' => $value]));

    expect($write('later'))->toThrow(QueryException::class, 'data_rights_requests_transition_guard');
    $write(null)();
    expect($request->refresh()->outcome_enc)->toBeNull()
        ->and($write('again'))->toThrow(QueryException::class, 'data_rights_requests_transition_guard');
});
