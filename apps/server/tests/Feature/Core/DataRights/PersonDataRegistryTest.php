<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureBlocker;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\ErasureStrategy;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\PersonDataSection;
use App\Core\DataRights\PersonRemovalCheck;
use App\Core\DataRights\UserDataSection;
use Illuminate\Support\Str;

/*
 * plan-WP-08 decisions 31 and 33: the Core registry of person and user data sections, the erasure blockers and the
 * removal checks, and the value objects the sections share. WP-08 registers no user section; the case that
 * ExportDataJob and EraseAccount never call one is added here when those two land (their group).
 */

final class PdrPersonSection implements PersonDataSection
{
    public function __construct(private readonly string $key = 'pdr.person') {}

    public function key(): string
    {
        return $this->key;
    }

    public function tables(): array
    {
        return ['persons'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $bundle->put($this->key, ['id' => $personId]);
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        return (new ErasureReport)->deleted('persons', 1);
    }
}

final class PdrOtherPersonSection implements PersonDataSection
{
    public function key(): string
    {
        return 'pdr.another';
    }

    public function tables(): array
    {
        return ['person_identities'];
    }

    public function export(string $personId, ExportBundle $bundle): void {}

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        return new ErasureReport;
    }
}

final class PdrDuplicateSection implements PersonDataSection
{
    public function key(): string
    {
        return 'pdr.person';
    }

    public function tables(): array
    {
        return ['persons'];
    }

    public function export(string $personId, ExportBundle $bundle): void {}

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        return new ErasureReport;
    }
}

final class PdrUserSection implements UserDataSection
{
    public function key(): string
    {
        return 'pdr.user';
    }

    public function tables(): array
    {
        return ['doctors'];
    }

    public function exportForUser(string $userId): array
    {
        return ['user_id' => $userId];
    }

    public function eraseForUser(string $userId, ErasureRun $run): void {}
}

final class PdrBlocker implements ErasureBlocker
{
    public function blocks(string $personId): ?string
    {
        return 'live_booking';
    }
}

final class PdrRemovalCheck implements PersonRemovalCheck
{
    public function liveItems(string $personId): array
    {
        return ['live_booking'];
    }
}

/**
 * The keys of the person sections this file tagged, in the registry's order. The modules tag real sections too
 * (WP-08 group D1: the M01 and M02 sections), so the cases below look only at their own.
 *
 * @return list<string>
 */
function pdrKeys(PersonDataRegistry $registry): array
{
    return array_values(array_filter(
        array_map(fn (PersonDataSection $section): string => $section->key(), $registry->sections()),
        fn (string $key): bool => str_starts_with($key, 'pdr.'),
    ));
}

it('finds the person sections by their tag, in key order, and by key', function (): void {
    app()->tag([PdrPersonSection::class, PdrOtherPersonSection::class], PersonDataRegistry::SECTIONS);
    $registry = app(PersonDataRegistry::class);

    expect(pdrKeys($registry))->toBe(['pdr.another', 'pdr.person'])
        ->and($registry->section('pdr.person'))->toBeInstanceOf(PdrPersonSection::class)
        ->and($registry->section('pdr.none'))->toBeNull();
});

it('refuses two sections with one key', function (): void {
    app()->tag([PdrPersonSection::class, PdrDuplicateSection::class], PersonDataRegistry::SECTIONS);

    expect(fn () => app(PersonDataRegistry::class)->sections())->toThrow(LogicException::class, 'pdr.person');
});

it('keeps user sections apart from person sections', function (): void {
    app()->tag([PdrPersonSection::class], PersonDataRegistry::SECTIONS);
    app()->tag([PdrUserSection::class], PersonDataRegistry::USER_SECTIONS);
    $registry = app(PersonDataRegistry::class);

    // WP-11 tags the first real user section (doctors.profile), so this looks only at its own, as pdrKeys() does.
    $users = array_map(fn (UserDataSection $s): string => $s->key(), $registry->userSections());
    expect(array_values(array_filter($users, fn (string $key): bool => str_starts_with($key, 'pdr.'))))->toBe(['pdr.user'])
        ->and(pdrKeys($registry))->toBe(['pdr.person']);
});

it('has no erasure blocker and no live item by default, and collects the ones a module tags', function (): void {
    $person = strtolower((string) Str::uuid7());

    expect(app(PersonDataRegistry::class)->blockersFor($person))->toBe([])
        ->and(app(PersonDataRegistry::class)->liveItemsFor($person))->toBe([]);

    app()->tag([PdrBlocker::class], PersonDataRegistry::BLOCKERS);
    app()->tag([PdrRemovalCheck::class], PersonDataRegistry::REMOVAL_CHECKS);

    expect(app(PersonDataRegistry::class)->blockersFor($person))->toBe(['live_booking'])
        ->and(app(PersonDataRegistry::class)->liveItemsFor($person))->toBe(['live_booking']);
});

it('carries one run through both halves of an erasure (ErasureRun, ErasureContext)', function (): void {
    $jobRun = (string) Str::uuid7();
    $person = (string) Str::uuid7();
    $run = new ErasureRun('data_rights', 'data_rights.deletion_request', 'request-id', strtoupper($jobRun), strtoupper($person));
    $ctx = new ErasureContext($run, $person, null);

    expect($run->trigger)->toBe('data_rights')
        ->and($run->ruleKey)->toBe('data_rights.deletion_request')
        ->and($run->ruleValue)->toBe('request-id')
        ->and($run->jobRunId)->toBe(strtolower($jobRun))
        ->and($run->personId)->toBe(strtolower($person))
        ->and((new ErasureRun('retention', 'retention.x', '1', $jobRun))->personId)->toBeNull()
        ->and($ctx->run)->toBe($run)
        ->and($ctx->personId)->toBe(strtolower($person))
        ->and($ctx->userId)->toBeNull();
});

it('refuses a run without a trigger or rule, or with an id that is not a uuid', function (array $args): void {
    expect(fn () => new ErasureRun(...$args))->toThrow(InvalidArgumentException::class);
})->with([
    'no trigger' => [['', 'rule', 'v', '0195f3c2-0000-7000-8000-000000000001']],
    'no rule' => [['data_rights', '', 'v', '0195f3c2-0000-7000-8000-000000000001']],
    'job run not a uuid' => [['data_rights', 'rule', 'v', 'run-1']],
    'person not a uuid' => [['data_rights', 'rule', 'v', '0195f3c2-0000-7000-8000-000000000001', 'someone']],
]);

it('reads the four erase strategies of the map', function (): void {
    $delete = ErasureStrategy::parse('delete');
    $anonymise = ErasureStrategy::parse('anonymise:details_enc,outcome_enc');
    $kept = ErasureStrategy::parse('keep_tombstoned: the row is the legal record');
    $retention = ErasureStrategy::parse('keep_until_retention:retention.audit_logs.years');

    expect([$delete->kind, $delete->columns, $delete->reason, $delete->settingKey])->toBe(['delete', [], null, null])
        ->and([$anonymise->kind, $anonymise->columns])->toBe(['anonymise', ['details_enc', 'outcome_enc']])
        ->and([$kept->kind, $kept->reason])->toBe(['keep_tombstoned', 'the row is the legal record'])
        ->and([$retention->kind, $retention->settingKey])->toBe(['keep_until_retention', 'retention.audit_logs.years']);
});

it('refuses an erase strategy it does not know or that lacks its part', function (string $erase): void {
    expect(fn () => ErasureStrategy::parse($erase))->toThrow(InvalidArgumentException::class);
})->with(['shred', 'anonymise:', 'anonymise:Bad Column', 'keep_tombstoned:', 'keep_tombstoned: ', 'keep_until_retention:', 'delete:now']);

it('collects what a section exported and what it erased', function (): void {
    $bundle = new ExportBundle;
    (new PdrPersonSection)->export('p-1', $bundle);
    $bundle->addFile('pdr.person', 'file-1', 'files/1-1.jpg');
    $report = (new ErasureReport)->deleted('person_identities', 2)->anonymised('family_groups', 1, ['name'])
        ->kept('consent_records', 3, 'retention.consent_records.years_after_close');

    expect($bundle->sections())->toBe(['pdr.person' => ['id' => 'p-1']])
        ->and($bundle->files())->toBe([['section' => 'pdr.person', 'fileId' => 'file-1', 'name' => 'files/1-1.jpg']])
        ->and(fn () => $bundle->put('pdr.person', []))->toThrow(LogicException::class)
        ->and($report->lines())->toBe([
            ['table' => 'person_identities', 'method' => 'deleted', 'rows' => 2, 'detail' => null],
            ['table' => 'family_groups', 'method' => 'anonymised', 'rows' => 1, 'detail' => 'name'],
            ['table' => 'consent_records', 'method' => 'kept', 'rows' => 3, 'detail' => 'retention.consent_records.years_after_close'],
        ]);
});

it('hands over the files of a section to delete after the commit, each id once (plan-WP-08 decision 31)', function (): void {
    $first = (new ErasureReport)->files(['f-1', 'f-2'])->files(['f-2']);
    $second = (new ErasureReport)->files(['f-3', 'f-3', 'f-1']);

    expect($first->fileIds())->toBe(['f-1', 'f-2'])
        ->and($second->fileIds())->toBe(['f-3', 'f-1'])
        ->and(array_values(array_unique([...$first->fileIds(), ...$second->fileIds()])))->toBe(['f-1', 'f-2', 'f-3'])
        ->and((new ErasureReport)->fileIds())->toBe([])
        // The lines name only how many: an id is for the job, never for the outcome a person reads.
        ->and((new ErasureReport)->deleted('files', 2)->files(['f-1', 'f-2'])->lines())->toBe([['table' => 'files', 'method' => 'deleted', 'rows' => 2, 'detail' => null]]);
});

it('refuses a blocker whose word is not one plain word, so nothing is accepted or erased', function (string $word, bool $good): void {
    app()->instance('pdr.odd_blocker', new class($word) implements ErasureBlocker
    {
        public function __construct(private readonly string $word) {}

        public function blocks(string $personId): ?string
        {
            return $this->word;
        }
    });
    app()->tag(['pdr.odd_blocker'], PersonDataRegistry::BLOCKERS);
    $ask = fn (): array => app(PersonDataRegistry::class)->blockersFor((string) Str::uuid7());

    $good ? expect($ask())->toBe([$word]) : expect($ask)->toThrow(LogicException::class, 'blocker');
})->with([
    ['open_critical_alert', true], ['a', true], [str_repeat('a', 63), true],
    ['', false], ['Open alert', false], ['1st', false], ["live_booking\n", false], ['live-booking', false], [str_repeat('a', 64), false],
]);
