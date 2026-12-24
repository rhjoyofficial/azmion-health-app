<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\PersonDataSection;
use App\Core\Files\Models\StoredFile;
use App\Modules\Accounts\Jobs\ExportDataJob;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 30 (group D1): an export never leaves something out in silence. A section that adds an unknown file,
 * or gives data in a shape ExportFile does not write, makes the export fail the normal way: no file, status failed,
 * operations told, the request still open. Since WP-18 a stored file may go in: ExportFilesTest says which, and an unknown one still fails.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
    Queue::fake([ExportDataJob::class]);
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
});

/** Registers a section that puts $put into the bundle. @param Closure(ExportBundle): void $put */
function xrfSection(Closure $put): void
{
    app()->instance('xrf.section', new class($put) implements PersonDataSection
    {
        public function __construct(private readonly Closure $put) {}

        public function key(): string
        {
            return 'xrf.section';
        }

        public function tables(): array
        {
            return ['person_allergies'];
        }

        public function export(string $personId, ExportBundle $bundle): void
        {
            ($this->put)($bundle);
        }

        public function erase(string $personId, ErasureContext $ctx): ErasureReport
        {
            return new ErasureReport;
        }
    });
    app()->tag(['xrf.section'], PersonDataRegistry::SECTIONS);
}

it('fails the export when a section gives what the file does not write, and never calls it ready', function (Closure $put, string $says): void {
    xrfSection($put);
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    [$user, $person] = PeopleFixtures::patient();
    [$request, $job] = RightsFixtures::export($user, $person);
    $run = new ExportDataJob($job->id);
    $problem = null;

    try {
        app()->call([$run, 'handle']);
    } catch (RuntimeException $caught) {
        $problem = $caught;
    }
    $run->failed($problem);

    expect($problem?->getMessage())->toContain('xrf.section')
        ->and($problem?->getMessage())->toContain($says)
        ->and($problem?->getMessage())->not->toContain('Private words')
        ->and(StoredFile::query()->count())->toBe(0)
        ->and($job->refresh()->status)->toBe('failed')
        ->and($job->file_id)->toBeNull()
        ->and($request->refresh()->status)->toBe('received')
        ->and(AccessFixtures::notices($ops, 'accounts.export_failed'))->toBe(1)
        ->and(AccessFixtures::notices($user, 'accounts.export_ready'))->toBe(0);
})->with([
    'an unknown stored file' => [fn (ExportBundle $bundle) => $bundle->addFile('xrf.section', '01900000-0000-7000-8000-000000000001', 'files/1-1.jpg'), 'files'],
    'an unknown key' => [fn (ExportBundle $bundle) => $bundle->put('xrf.section', ['resources' => [], 'lines' => [], 'files' => [], 'documents' => ['Private words']]), 'documents'],
    'resources that are no list' => [fn (ExportBundle $bundle) => $bundle->put('xrf.section', ['resources' => 'Private words']), 'resources'],
    'a resource that is no array' => [fn (ExportBundle $bundle) => $bundle->put('xrf.section', ['resources' => ['Private words']]), 'resources'],
    'a line without a label' => [fn (ExportBundle $bundle) => $bundle->put('xrf.section', ['lines' => [['parts' => ['Private words']]]]), 'lines'],
    'a line with a part that is no text' => [fn (ExportBundle $bundle) => $bundle->put('xrf.section', ['lines' => [['label' => 'name', 'parts' => [['Private words']]]]]), 'lines'],
    'a text file with a name the export uses itself' => [fn (ExportBundle $bundle) => $bundle->put('xrf.section', ['files' => ['data.json' => 'Private words']]), 'files'],
    'a text file without a name' => [fn (ExportBundle $bundle) => $bundle->put('xrf.section', ['files' => ['Private words']]), 'files'],
]);

it('writes a section that gives only some of the three parts', function (): void {
    xrfSection(fn (ExportBundle $bundle) => $bundle->put('xrf.section', ['files' => ['notes/one.txt' => 'A text of a later section']]));
    [$user, $person] = PeopleFixtures::patient();
    [, $job] = RightsFixtures::export($user, $person);

    app()->call([new ExportDataJob($job->id), 'handle']);

    expect($job->refresh()->status)->toBe('ready')
        ->and(RightsFixtures::zip((string) $job->file_id)['notes/one.txt'])->toBe('A text of a later section');
});
