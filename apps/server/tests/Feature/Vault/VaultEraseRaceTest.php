<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Http\ETag;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Actions\DataRights\RunDeletion;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Vault\Actions\Items\DeleteVaultItem;
use App\Modules\Vault\Actions\Shares\ShareEnd;
use App\Modules\Vault\Actions\Shares\ShareItemsWithDoctor;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\PersonRow;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\DeletionFixtures;
use Tests\Support\VaultPapers;
use Tests\Support\VaultRace;

/*
 * plan-WP-18 decisions 28 and 52: somebody deletes, shares or adds a paper at the second in which the person is erased. Both
 * hold the row of the person, so the second one looks again: nothing is shared of an erased person, and what was added just
 * before is erased with the rest.
 *
 * After the accept the account is switched off, so a share is refused before it waits for anything; a delete waits, and meets
 * the real RunDeletion. In the other cases the account is still open when the second side is let in: that is the worst case,
 * and there the sections run by themselves.
 */

beforeEach(function (): void {
    $this->race = new VaultRace;
    $this->clock = app(Clock::class);
    [$this->user, $this->person] = $this->race->patient();
    $this->race->committed(function (): void {
        (new NotificationTemplateSeeder)->run();
        $this->paper = VaultPapers::paper($this->person, 2, ['title' => 'HIV test', 'uploaded_by' => $this->user->id]);
        $this->doctorId = Doctor::factory()->create()->id;
    });
    DeletionFixtures::everythingIsBuilt();
    Queue::fake();
    $version = $this->race->committed(fn (): string => ETag::forModel($this->paper));
    $this->moves = [
        'delete' => fn () => app(DeleteVaultItem::class)->handle($this->user, $this->person->id, $this->paper->id, $version),
        'share' => fn () => app(ShareItemsWithDoctor::class)->handle($this->user, $this->person->id, [$this->paper->id], $this->doctorId, ShareEnd::inHours(24)),
    ];
    /** What is committed: the live shares, and each paper as [status, title]. */
    $this->state = fn (): array => $this->race->committed(function (): array {
        app()->forgetScopedInstances();

        return [
            count(app(DoctorShares::class)->live($this->person->id)),
            VaultItem::query()->where('person_id', $this->person->id)->get()->map(fn (VaultItem $item): array => [$item->status, $item->title])->unique()->values()->all(),
        ];
    });
});

afterEach(fn () => $this->race->cleanUp());

/** The deletion of the person, due now. */
function verRaceDue(VaultRace $race): DataRightsRequest
{
    $clock = test()->clock;
    assert($clock instanceof TestClock);
    $request = $race->committed(fn (): DataRightsRequest => DeletionFixtures::off(test()->person));
    $clock->advance('53 days');
    $race->committed(fn () => $request->forceFill(['last_notice_at' => $clock->now(), 'last_notice_to' => [$request->requested_by]])->save());
    $clock->advance('8 days');

    return $request;
}

/** The sections that end the shares and empty the vault, as RunDeletion runs them. */
function verRaceSections(string $personId, string $userId): void
{
    $ctx = new ErasureContext(new ErasureRun('data_rights', 'data_rights.deletion_request', 'race', (string) Str::uuid7()), $personId, $userId);
    foreach (['accounts.caregivers', 'vault.items'] as $section) {
        app(PersonDataRegistry::class)->section($section)?->erase($personId, $ctx);
    }
}

it('refuses who comes after the erasure, and nothing of the person is shared', function (string $move, string $isolation): void {
    $request = verRaceDue($this->race);

    $answers = $this->race->overlap($isolation, fn () => app(RunDeletion::class)->handle($request->id), $this->moves[$move]);

    expect($answers)->toBe(['ok', 'not_found'])
        ->and(($this->state)())->toBe([0, [['deleted', 'Deleted item']]])
        ->and($this->race->value('SELECT status FROM data_rights_requests WHERE id = ?', [$request->id]))->toBe('done')
        ->and((int) $this->race->value('SELECT count(*) FROM access_grants WHERE person_id = ?', [$this->person->id]))->toBe(0);
})->with(['delete'])->with(VaultRace::LEVELS);

it('refuses who was let in while the account was still open, and waited', function (string $move, string $isolation): void {
    $answers = $this->race->overlap($isolation, function (): void {
        app(PersonRow::class)->lock($this->person->id);
        DeletionFixtures::off($this->person);
        verRaceSections($this->person->id, $this->user->id);
    }, $this->moves[$move]);

    expect($answers)->toBe(['ok', 'not_found'])
        ->and(($this->state)())->toBe([0, [['deleted', 'Deleted item']]])
        ->and((int) $this->race->value('SELECT count(*) FROM access_grants WHERE person_id = ?', [$this->person->id]))->toBe(0);
})->with(['delete', 'share'])->with(VaultRace::LEVELS);

it('erases what was written a moment before', function (string $move, string $isolation): void {
    $first = $this->moves[$move] ?? function (): void {
        app(PersonRow::class)->lock($this->person->id);
        VaultPapers::paper($this->person, 1, ['title' => 'Added just now', 'uploaded_by' => $this->user->id]);
    };
    $erase = fn () => DB::transaction(function (): void {
        app(PersonRow::class)->lock($this->person->id);
        verRaceSections($this->person->id, $this->user->id);
    }, 2);

    $answers = $this->race->overlap($isolation, $first, $erase);

    expect($answers)->toBe(['ok', 'ok'])
        ->and(($this->state)())->toBe([0, [['deleted', 'Deleted item']]])
        ->and((int) $this->race->value('SELECT count(*) FROM timeline_entries WHERE person_id = ?', [$this->person->id]))->toBe(0);
})->with(['delete', 'share', 'a new paper'])->with(VaultRace::LEVELS);
